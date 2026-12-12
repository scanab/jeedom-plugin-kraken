# Kraken pour Jeedom

Consultez les soldes de votre portefeuille Kraken, estimez sa valeur et suivez la répartition de vos actifs ou les cours publics dans Jeedom. Le plugin fonctionne en lecture seule : il ne passe aucun ordre et ne déplace aucun fonds.

## Documentation

- [Guide utilisateur](docs/fr_FR/index.md) : installation, clé API, configuration des équipements, widget et panneau Kraken.
- [Journal des versions](docs/fr_FR/changelog.md).

À chaque chargement d’une liste de devises ou d’actifs, le plugin récupère les [noms publiés par Kraken](https://status.kraken.com/api/v2/components.json), sans catalogue local. Les libellés servent uniquement à l’affichage : les choix disponibles proviennent toujours des marchés Kraken.

## Test local

Lancez `php -d auto_prepend_file=/chemin/vers/jeedom/vendor/autoload.php tests/krakenApiTest.php` avec les extensions cURL, OpenSSL, pcntl et sockets. L’autoloader charge le moteur cron de Jeedom ; le transport est simulé, sans connexion à Kraken.

Les courbes du panneau sont testées sans dépendance supplémentaire avec `node --test tests/krakenPanelTest.js`.

Le calcul fiscal est testé sans connexion à Kraken avec `php tests/krakenTaxReportTest.php`.

Le contenu du graphique en anneau est défini dans [allocationPie.html](core/template/dashboard/allocationPie.html), commun aux tuiles Jeedom sur ordinateur et sur mobile.
