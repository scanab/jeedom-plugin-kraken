<?php
if (!function_exists('isConnect') || !isConnect('admin')) {
    http_response_code(403);
    exit;
}

$manifest = file_get_contents(__DIR__ . '/info.json');
$metadata = $manifest === false ? null : json_decode($manifest, true);
$version = $metadata['pluginVersion'] ?? null;
if (!is_string($version) || trim($version) === '') {
    echo '<div class="alert alert-danger">{{Impossible de lire la version du plugin Kraken dans info.json.}}</div>';
    return;
}

$update = update::byTypeAndLogicalId('plugin', 'kraken');
if (is_object($update) && $update->getConfiguration('version', 'stable') === 'beta') {
    $version .= ' (beta)';
}
?>
<div class="form-horizontal">
    <div class="form-group">
        <span class="col-sm-4 col-xs-6 control-label">{{Version du plugin}}</span>
        <div class="col-sm-4 col-xs-6">
            <p class="form-control-static"><?= htmlspecialchars($version, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>
</div>
