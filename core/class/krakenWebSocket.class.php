<?php

namespace Jeedom\Kraken;

use JsonException;
use RuntimeException;
use stdClass;

final class WebSocketBalances
{
    private const HOST = 'ws-auth.kraken.com';
    private const REQUEST_TIMEOUT = 10;
    private const MAX_HANDSHAKE_BYTES = 16384;
    private const MAX_MESSAGE_BYTES = 1048576;

    public static function get(string $token): array
    {
        if ($token === '') {
            throw new RuntimeException(__('Kraken n’a fourni aucun jeton WebSocket.', __FILE__));
        }
        if (!extension_loaded('openssl')) {
            throw new RuntimeException(__('L’extension PHP OpenSSL est requise pour le WebSocket sécurisé de Kraken.', __FILE__));
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => self::HOST,
                'SNI_enabled' => true,
            ],
        ]);
        $socket = @stream_socket_client(
            'tls://' . self::HOST . ':443',
            $errorCode,
            $error,
            self::REQUEST_TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new RuntimeException(__('Connexion au WebSocket sécurisé de Kraken impossible (erreur réseau :', __FILE__) . ' ' . $errorCode . ').');
        }

        try {
            self::upgrade($socket);
            return self::subscribe($socket, $token);
        } finally {
            fclose($socket);
        }
    }

    public static function subscribe($socket, string $token): array
    {
        if (!is_resource($socket) || $token === '') {
            throw new RuntimeException(__('Connexion ou jeton WebSocket Kraken invalide.', __FILE__));
        }
        $request = json_encode([
            'method' => 'subscribe',
            'params' => [
                'channel' => 'balances',
                'snapshot' => true,
                'token' => $token,
            ],
        ], JSON_THROW_ON_ERROR);
        self::writeFrame($socket, 1, $request);

        $deadline = microtime(true) + self::REQUEST_TIMEOUT;
        while (true) {
            $message = self::decodeMessage(self::readTextMessage($socket, $deadline));
            if (isset($message->success) && $message->success === false) {
                throw new RuntimeException(__('Kraken a refusé la souscription au WebSocket des soldes.', __FILE__));
            }
            if (isset($message->errorMessage)) {
                throw new RuntimeException(__('Kraken a refusé le WebSocket des soldes.', __FILE__));
            }
            if (($message->type ?? null) === 'snapshot' && ($message->channel ?? null) === 'balances') {
                return self::parseSnapshot($message);
            }
        }
    }

    public static function parseSnapshot($message): array
    {
        if (is_string($message)) {
            $message = self::decodeMessage($message);
        }
        if (!$message instanceof stdClass
            || ($message->type ?? null) !== 'snapshot'
            || ($message->channel ?? null) !== 'balances'
            || !isset($message->data) || !is_array($message->data)) {
            throw new RuntimeException(__('Instantané des soldes WebSocket Kraken invalide.', __FILE__));
        }

        $balances = [];
        foreach ($message->data as $item) {
            if (!$item instanceof stdClass) {
                throw new RuntimeException(__('Un actif ou un solde de l’instantané WebSocket Kraken est invalide.', __FILE__));
            }
            $asset = $item->asset ?? null;
            $balance = $item->balance ?? null;
            if (!is_string($asset)
                || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/', $asset)
                || (!is_string($balance) && !is_int($balance) && !is_float($balance))
                || !is_numeric($balance) || !is_finite((float) $balance) || (float) $balance < 0
                || array_key_exists($asset, $balances)) {
                throw new RuntimeException(__('Un actif ou un solde de l’instantané WebSocket Kraken est invalide.', __FILE__));
            }
            $balances[$asset] = json_encode((float) $balance, JSON_THROW_ON_ERROR);
        }
        return $balances;
    }

    private static function upgrade($socket): void
    {
        $key = base64_encode(random_bytes(16));
        $request = "GET /v2 HTTP/1.1\r\n"
            . 'Host: ' . self::HOST . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . $key . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . 'Origin: https://' . self::HOST . "\r\n\r\n";
        self::writeAll($socket, $request);

        $deadline = microtime(true) + self::REQUEST_TIMEOUT;
        $headers = '';
        while (($line = self::readLine($socket, $deadline)) !== "\r\n" && $line !== "\n") {
            $headers .= $line;
            if (strlen($headers) > self::MAX_HANDSHAKE_BYTES) {
                throw new RuntimeException(__('Réponse d’ouverture du WebSocket Kraken trop volumineuse.', __FILE__));
            }
        }

        $lines = explode("\r\n", trim($headers));
        if ($lines === [] || !preg_match('/\AHTTP\/1\.[01] 101(?: Switching Protocols)?\z/', $lines[0])) {
            throw new RuntimeException(__('Kraken a refusé l’ouverture du WebSocket sécurisé.', __FILE__));
        }
        $responseHeaders = [];
        foreach (array_slice($lines, 1) as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                throw new RuntimeException(__('En-tête d’ouverture du WebSocket Kraken invalide.', __FILE__));
            }
            $name = strtolower(trim(substr($line, 0, $separator)));
            if (isset($responseHeaders[$name])) {
                throw new RuntimeException(__('En-tête d’ouverture du WebSocket Kraken dupliqué.', __FILE__));
            }
            $responseHeaders[$name] = trim(substr($line, $separator + 1));
        }
        $expectedAccept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $upgrade = strtolower($responseHeaders['upgrade'] ?? '');
        $connection = array_map('trim', explode(',', strtolower($responseHeaders['connection'] ?? '')));
        $accept = $responseHeaders['sec-websocket-accept'] ?? '';
        if ($upgrade !== 'websocket' || !in_array('upgrade', $connection, true)
            || !hash_equals($expectedAccept, $accept)) {
            throw new RuntimeException(__('Impossible de vérifier l’ouverture sécurisée du WebSocket Kraken.', __FILE__));
        }
    }

    private static function readTextMessage($socket, float $deadline): string
    {
        $fragmentOpcode = null;
        $payload = '';
        while (true) {
            $frame = self::readFrame($socket, $deadline);
            $opcode = $frame['opcode'];
            if ($opcode === 9) {
                self::writeFrame($socket, 10, $frame['payload']);
                continue;
            }
            if ($opcode === 10) {
                continue;
            }
            if ($opcode === 8) {
                throw new RuntimeException(__('Kraken a fermé le WebSocket des soldes.', __FILE__));
            }

            if ($opcode === 1 || $opcode === 2) {
                if ($fragmentOpcode !== null) {
                    throw new RuntimeException(__('Trame WebSocket Kraken reçue au milieu d’un message fragmenté.', __FILE__));
                }
                if ($opcode !== 1) {
                    throw new RuntimeException(__('Kraken a envoyé un message WebSocket non textuel.', __FILE__));
                }
                if ($frame['fin']) {
                    return $frame['payload'];
                }
                $fragmentOpcode = $opcode;
                $payload = $frame['payload'];
            } elseif ($opcode === 0 && $fragmentOpcode !== null) {
                $payload .= $frame['payload'];
                if (strlen($payload) > self::MAX_MESSAGE_BYTES) {
                    throw new RuntimeException(__('Message WebSocket Kraken trop volumineux.', __FILE__));
                }
                if ($frame['fin']) {
                    return $payload;
                }
            } else {
                throw new RuntimeException(__('Trame WebSocket Kraken invalide.', __FILE__));
            }
        }
    }

    private static function decodeMessage(string $payload): stdClass
    {
        try {
            $message = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(__('Réponse JSON du WebSocket Kraken invalide.', __FILE__), 0, $e);
        }
        if (!$message instanceof stdClass) {
            throw new RuntimeException(__('Réponse JSON du WebSocket Kraken invalide.', __FILE__));
        }
        return $message;
    }

    private static function readFrame($socket, float $deadline): array
    {
        $header = self::readExact($socket, 2, $deadline);
        $first = ord($header[0]);
        $second = ord($header[1]);
        if (($first & 0x70) !== 0 || ($second & 0x80) !== 0) {
            throw new RuntimeException(__('En-tête de trame WebSocket Kraken invalide.', __FILE__));
        }
        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0f;
        $length = $second & 0x7f;
        if ($length === 126) {
            $length = unpack('n', self::readExact($socket, 2, $deadline))[1];
        } elseif ($length === 127) {
            $extended = unpack('Nhigh/Nlow', self::readExact($socket, 8, $deadline));
            if ($extended['high'] !== 0) {
                throw new RuntimeException(__('Trame WebSocket Kraken trop volumineuse.', __FILE__));
            }
            $length = $extended['low'];
        }
        if ($length > self::MAX_MESSAGE_BYTES || ($opcode >= 8 && (!$fin || $length > 125))) {
            throw new RuntimeException(__('Trame de contrôle WebSocket Kraken invalide.', __FILE__));
        }
        return [
            'fin' => $fin,
            'opcode' => $opcode,
            'payload' => $length === 0 ? '' : self::readExact($socket, $length, $deadline),
        ];
    }

    private static function writeFrame($socket, int $opcode, string $payload): void
    {
        $length = strlen($payload);
        if ($opcode >= 8 && $length > 125) {
            throw new RuntimeException(__('Trame de contrôle WebSocket Kraken trop volumineuse.', __FILE__));
        }

        $header = chr(0x80 | $opcode);
        if ($length <= 125) {
            $header .= chr(0x80 | $length);
        } elseif ($length <= 65535) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('NN', 0, $length);
        }
        $mask = random_bytes(4);
        $maskStream = substr(str_repeat($mask, (int) ceil($length / 4)), 0, $length);
        self::writeAll($socket, $header . $mask . ($length === 0 ? '' : ($payload ^ $maskStream)));
    }

    private static function readLine($socket, float $deadline): string
    {
        self::setTimeout($socket, $deadline);
        $line = fgets($socket, 2048);
        if ($line === false) {
            throw new RuntimeException(__('Délai dépassé lors de l’ouverture du WebSocket Kraken.', __FILE__));
        }
        return $line;
    }

    private static function readExact($socket, int $length, float $deadline): string
    {
        $payload = '';
        while (strlen($payload) < $length) {
            self::setTimeout($socket, $deadline);
            $chunk = fread($socket, min(8192, $length - strlen($payload)));
            if ($chunk === false || $chunk === '') {
                $metadata = stream_get_meta_data($socket);
                $reason = !empty($metadata['timed_out'])
                    ? __('Délai dépassé lors de la lecture du WebSocket Kraken.', __FILE__)
                    : __('Connexion WebSocket Kraken interrompue.', __FILE__);
                throw new RuntimeException($reason);
            }
            $payload .= $chunk;
        }
        return $payload;
    }

    private static function setTimeout($socket, float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException(__('Délai dépassé lors de la lecture du WebSocket Kraken.', __FILE__));
        }
        $seconds = (int) floor($remaining);
        $microseconds = (int) (($remaining - $seconds) * 1000000);
        if (!stream_set_timeout($socket, $seconds, $microseconds)) {
            throw new RuntimeException(__('Impossible de définir le délai du WebSocket Kraken.', __FILE__));
        }
    }

    private static function writeAll($socket, string $payload): void
    {
        $offset = 0;
        while ($offset < strlen($payload)) {
            $written = fwrite($socket, substr($payload, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException(__('Écriture sur le WebSocket Kraken impossible.', __FILE__));
            }
            $offset += $written;
        }
    }
}
