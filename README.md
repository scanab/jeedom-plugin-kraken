# Kraken pour Jeedom

Ce plugin, basé sur le [template Jeedom](https://github.com/jeedom/plugin-template), affiche les soldes du portefeuille **Kraken Spot par défaut**. Il ne passe aucun ordre, ne déplace aucun fonds et ne calcule pas leur valeur totale en euros. Il ne lit pas les comptes Futures ni les portefeuilles Kraken Wallet en auto-garde.

## Installation et premier relevé

1. Copiez le contenu de ce projet dans le dossier `plugins/kraken` de votre installation Jeedom, puis activez **Kraken** dans **Plugins → Gestion des plugins**. Il faut Jeedom 4.4.20 ou une version ultérieure, PHP avec cURL et un accès HTTPS à `api.kraken.com`.
2. Dans Kraken Pro, créez une [clé API dédiée](https://support.kraken.com/hc/en-us/articles/360000919966-How-to-create-an-API-key) avec uniquement **Funds permissions → Query** (« Query Funds »). Ne cochez aucune permission d’ordre, de dépôt ou de retrait. Les clés qui exigent un code 2FA à chaque appel API ne sont pas prises en charge ; ne désactivez pas la 2FA de connexion à votre compte.
3. Dans Jeedom, ouvrez **Plugins → Monitoring → Kraken** et ajoutez un équipement. Renseignez sa clé et son secret API, cochez **Activer**, puis sauvegardez. Cochez **Visible** uniquement si vous voulez afficher les soldes sur le tableau de bord.
4. Dans l’onglet **Commandes**, cliquez sur **Tester** pour la commande **Actualiser**. Rechargez la page pour voir les commandes de solde nouvellement créées. L’actualisation se fait ensuite toutes les cinq minutes si la tâche `cron5` du plugin est activée.

## Lecture des soldes

- Chaque actif renvoyé par Kraken dispose d’une commande d’information numérique distincte, exprimée dans l’unité de l’actif. Les suffixes Kraken comme `.F` restent distincts de l’actif de base.
- Un actif qui n’est plus présent dans un relevé réussi passe à zéro sans perdre sa commande. En cas d’échec, les derniers soldes restent affichés : vérifiez **Dernière actualisation réussie** et le journal `kraken`.
- L’historisation est désactivée par défaut. Les soldes restent néanmoins des données sensibles : limitez les droits d’accès à l’équipement et aux journaux Jeedom.
- La clé et le secret sont chiffrés au stockage. Les champs sont volontairement vides après la sauvegarde. Pour remplacer une clé, renseignez à nouveau les deux champs. Si Kraken rejette la clé ou la signature, l’actualisation automatique est suspendue pour ces identifiants ; corrigez-les ou relancez manuellement la commande **Actualiser**.

## Test local

Lancez `php tests/krakenApiTest.php` avec l’extension cURL. Le transport est simulé, sans connexion à Kraken.
