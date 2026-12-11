# Kraken pour Jeedom

Ce plugin, basé sur le [template Jeedom](https://github.com/jeedom/plugin-template), affiche les soldes du portefeuille **Kraken Spot par défaut**. Un équipement distinct peut estimer la valeur de chaque crypto dans une devise choisie. Le plugin ne passe aucun ordre et ne déplace aucun fonds. Il ne lit pas les comptes Futures ni les portefeuilles Kraken Wallet en auto-garde.

## Installation et premier relevé

1. Copiez le contenu de ce projet dans le dossier `plugins/kraken` de votre installation Jeedom, puis activez **Kraken** dans **Plugins → Gestion des plugins**. Il faut Jeedom 4.4.20 ou une version ultérieure, PHP avec cURL et OpenSSL, et un accès HTTPS à `api.kraken.com` ainsi qu’au WebSocket sécurisé Kraken.
2. Dans Kraken Pro, créez une [clé API dédiée](https://support.kraken.com/fr/articles/how-to-create-an-api-key-on-kraken-pro) et cochez **Interroger les fonds** (**Query Funds**) dans la section **Fonds**. Pour créer un équipement de valorisation Spot + Earn, activez aussi **Interface WebSocket** (**WebSocket interface → On**). N’activez aucune permission d’ordre, de dépôt ou de retrait. Les clés qui exigent un code 2FA à chaque appel API ne sont pas prises en charge ; ne désactivez pas la 2FA de connexion à votre compte.
3. Dans Jeedom, ouvrez **Plugins → Organisation → Kraken** et ajoutez un équipement. Sélectionnez explicitement **Portefeuille Kraken**, renseignez sa clé et son secret API, cochez **Activer**, puis sauvegardez. Aucun type n’est choisi par défaut et la sauvegarde exige un choix. Les portefeuilles existants restent reconnus.
4. Les commandes de solde apparaissent dans l’onglet **Commandes** après la sauvegarde. L’actualisation se fait aussi automatiquement ou à la demande avec **Actualiser**.

## Régler l’auto-actualisation

Dans l’onglet **Équipement**, le champ **Auto-actualisation** accepte une expression cron. Le bouton **?** ouvre l’assistant de Jeedom. Laissez le champ vide ou utilisez `* * * * *` pour une actualisation toutes les minutes (par défaut). Par exemple, `*/5 * * * *` actualise toutes les cinq minutes.

Chaque portefeuille et chaque valorisation a son propre horaire. La tâche minute `cron` du plugin doit être activée dans Jeedom ; elle remplace l’ancienne tâche `cron5`. La sauvegarde et la commande **Actualiser** restent immédiates, quel que soit l’horaire choisi.

Si une autre actualisation est déjà en cours ou si l’équipement source est absent ou désactivé, le cron passe son tour sans entrée dans le journal. Les valeurs précédentes sont conservées et l’actualisation reprend à la prochaine échéance possible. À la sauvegarde, ces situations sont signalées à l’écran, pas dans le journal. Les autres erreurs d’actualisation restent journalisées.

Sur les équipements **Valorisation en devise** et **Répartition en %**, l’option **Trier par valeur décroissante à la sauvegarde** est décochée par défaut. Elle ordonne les commandes par actif de la plus grande à la plus petite valeur, puis place **Dernière actualisation réussie** en dernier. Le tri est enregistré à la sauvegarde de l’équipement, pas lors des actualisations automatiques.

## Lecture des soldes

- Chaque actif renvoyé par Kraken dispose d’une commande d’information numérique distincte, exprimée dans l’unité de l’actif. Les suffixes Kraken comme `.F` restent distincts de l’actif de base.
- Un actif qui n’est plus présent dans un relevé réussi passe à zéro sans perdre sa commande. En cas d’échec, les derniers soldes restent affichés : vérifiez **Dernière actualisation réussie** et le journal `kraken`.
- Si l’actualisation échoue à la sauvegarde, Jeedom affiche l’erreur mais conserve la configuration enregistrée. Un équipement désactivé n’est pas actualisé.
- Les nouvelles commandes numériques (soldes, valeurs, total et parts) sont historisées par défaut. Pour désactiver l’historisation, décochez **Historiser** dans l’onglet **Commandes** et sauvegardez. Les actualisations et les mises à jour du plugin ne modifient pas ce réglage sur les commandes existantes. Les soldes sont des données sensibles : limitez les droits d’accès à l’équipement et aux journaux Jeedom.
- La clé et le secret sont chiffrés au stockage. Les champs sont volontairement vides après la sauvegarde. Pour remplacer une clé, renseignez à nouveau les deux champs. Si Kraken rejette la clé ou la signature, l’actualisation automatique est suspendue pour ces identifiants ; corrigez-les ou relancez manuellement la commande **Actualiser**.

## Valoriser le portefeuille dans une devise ou une crypto

1. Ajoutez un équipement **Kraken** et sélectionnez le type **Valorisation en devise**. Choisissez un portefeuille source déjà configuré et actif, puis une **Unité de valorisation**. Aucune clé API supplémentaire n’est nécessaire ; la clé source doit autoriser **Interroger les fonds** et avoir l’**Interface WebSocket** activée.
2. Activez et sauvegardez le nouvel équipement. Le plugin relit le portefeuille source et crée les commandes numériques **Valeur BTC**, **Valeur ETH**, etc. Lorsque plusieurs valorisations du même portefeuille sont dues à la même minute, elles partagent un seul relevé WebSocket.

Les unités proposées viennent des paires Kraken qui contiennent au moins un actif détenu, qu’il s’agisse d’une devise ou d’une crypto. Par exemple, si vous détenez du BTC et que la paire BTC/USDT est disponible, vous pouvez valoriser le portefeuille en BTC ou en USDT. Un solde déjà exprimé dans l’unité choisie est compté à sa valeur nominale : 1 EUR vaut toujours 1 EUR.

La valeur affichée est une estimation au dernier cours publié par Kraken, sans frais. Une paire directe est privilégiée ; à défaut, le plugin essaie des conversions intermédiaires. Pour la valorisation, Kraken WebSocket v2 fournit le solde total normalisé de chaque actif, agrégé entre Spot et Earn : les variantes et produits Earn pris en charge par Kraken sont ainsi inclus sans liste locale d’alias. Les commandes de solde de l’équipement source continuent d’utiliser l’API REST Balance. La commande **Actifs sans cours** signale les actifs sans conversion disponible : aucune valeur n’est inventée, et leur dernière estimation est conservée si elle existe. Si la permission WebSocket manque ou si la récupération des soldes ou des cours échoue, les estimations existantes sont conservées et l’erreur est inscrite dans le journal `kraken`.

La commande numérique **Total** additionne les valeurs de tous les actifs, y compris les soldes en monnaies classiques. Elle apparaît à la première valorisation complète et indique zéro si le portefeuille est vide. Si **Actifs sans cours** n’indique pas **Aucun**, le dernier total complet reste affiché dans son unité d’origine.

La sauvegarde actualise aussi les valeurs après un changement de portefeuille source ou de devise. Pour historiser des valeurs dans plusieurs devises, créez un équipement distinct pour chacune afin de ne pas mélanger les unités dans un même historique.

## Répartition en pourcentage

Créez un équipement **Répartition en %** et choisissez une **Valorisation source** active. Une commande **Part BTC**, **Part EUR**, etc. exprime la part de chaque actif (devises et cryptos) : valeur dans l’unité source ÷ total × 100. Aucune clé supplémentaire n’est nécessaire.

La répartition relit les soldes selon son propre horaire et utilise l’unité configurée sur la valorisation source. Si un actif n’a pas de cours, les derniers pourcentages sont conservés et une erreur est signalée. Un portefeuille vide remet les parts existantes à zéro.

Dans l’onglet **Équipement**, cochez **Afficher le camembert de répartition** et sauvegardez pour remplacer uniquement la zone des commandes de la tuile Jeedom par un graphique en anneau Highcharts. Le bandeau et les commandes de tuile standard Jeedom sont conservés. La légende est triée par poids ; les pourcentages sont visibles au survol et dans la légende. Cliquez sur une part pour ouvrir son graphique d’historique si sa commande est visible et que l’option **Historiser** est cochée. Décochez l’option du camembert pour retrouver l’affichage standard ; les commandes et leur historique sont conservés. Le graphique se met à jour quand les parts changent. Les actifs dont la commande est masquée apparaissent en gris dans le graphique et sont omis de la légende.

## Panneau Kraken sur ordinateur

Dans **Plugins → Gestion des plugins → Kraken**, cochez **Afficher le panneau desktop** et sauvegardez. Rechargez Jeedom pour retrouver **Kraken** dans le menu **Accueil**. Le panneau est désactivé par défaut et ne déclenche aucun appel à Kraken.

Choisissez une valorisation active. Le panneau affiche l’historique de son total et de la valeur par actif, ainsi que l’historique des soldes de son portefeuille source. Pour afficher l’anneau et l’évolution des parts, liez un équipement **Répartition en %** actif à cette valorisation. Si plusieurs répartitions sont disponibles, choisissez celle à afficher. Il n’est pas nécessaire d’activer le camembert de la tuile.

Les historiques de valeur et de parts affichent tous les actifs en aires empilées, classées par leur dernière valeur connue : la plus importante est en bas. Cliquez sur un actif dans la légende pour masquer ou réafficher sa courbe. Les parts restent exprimées en pourcentage du portefeuille, sans renormalisation des actifs restants.

Juste après ces deux graphiques, les historiques individuels de valeur et de parts permettent de choisir un seul actif. Les listes sont triées par dernière valeur décroissante et indiquent cette valeur et son unité entre parenthèses. Les actifs sans valeur disponible sont placés en dernier. L’historique des soldes conserve également son sélecteur d’actif, avec la dernière valeur, pour ne pas additionner des unités différentes.

Les courbes utilisent les commandes visibles et historisées ainsi que la période d’affichage de l’historique configurée dans Jeedom. Les valeurs sont maintenues entre deux relevés pour aligner les historiques ; aucune valeur n’est inventée avant le premier relevé disponible. Les équipements auxquels vous n’avez pas accès ne figurent pas dans le panneau.

## Test local

Le contenu du graphique est défini dans [allocationPie.html](core/template/dashboard/allocationPie.html), commun aux tuiles Jeedom sur ordinateur et sur mobile.

Lancez `php -d auto_prepend_file=/chemin/vers/jeedom/vendor/autoload.php tests/krakenApiTest.php` avec les extensions cURL, OpenSSL, pcntl et sockets. L’autoloader charge le moteur cron de Jeedom ; le transport est simulé, sans connexion à Kraken.

Les courbes du panneau sont testées sans dépendance supplémentaire avec `node --test tests/krakenPanelTest.js`.
