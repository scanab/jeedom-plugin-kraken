# Kraken pour Jeedom

Consultez les soldes de votre portefeuille Kraken, estimez sa valeur dans une devise ou une crypto et suivez la répartition de vos actifs dans Jeedom. Le plugin fonctionne en lecture seule : il ne passe aucun ordre et ne déplace aucun fonds.

## Documentation

- [Guide utilisateur](docs/fr_FR/index.md) : installation, clé API, configuration des équipements, widget et panneau Kraken.
- Journaux des versions : [stable](docs/fr_FR/changelog.md) et [bêta](docs/fr_FR/changelog_beta.md).

## Test local

Lancez `php -d auto_prepend_file=/chemin/vers/jeedom/vendor/autoload.php tests/krakenApiTest.php` avec les extensions cURL, OpenSSL, pcntl et sockets. L’autoloader charge le moteur cron de Jeedom ; le transport est simulé, sans connexion à Kraken.

Les courbes du panneau sont testées sans dépendance supplémentaire avec `node --test tests/krakenPanelTest.js`.

Le contenu du graphique en anneau est défini dans [allocationPie.html](core/template/dashboard/allocationPie.html), commun aux tuiles Jeedom sur ordinateur et sur mobile.
