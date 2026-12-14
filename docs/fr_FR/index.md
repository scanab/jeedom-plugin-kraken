# Plugin Kraken pour Jeedom

## Introduction

Le plugin Kraken permet de suivre votre portefeuille et les cours publics dans Jeedom, en lecture seule. Il ne passe aucun ordre et ne déplace aucun fonds. Les comptes Futures et les portefeuilles Kraken Wallet en auto-garde ne sont pas pris en charge.

Choisissez le type d’équipement selon les données à suivre :

| Équipement | Source | Informations affichées |
| --- | --- | --- |
| **Portefeuille Kraken** | Clé API Kraken Pro | Solde de chaque actif dans son unité d’origine. |
| **Valorisation en devise** | Un portefeuille Kraken actif | Valeur de chaque actif et total, dans une même devise ou crypto. |
| **Répartition en %** | Une valorisation active | Part de chaque actif dans le portefeuille. |
| **Suivi des cours** | Marchés publics Kraken, sans clé API | Dernier cours des actifs choisis, dans une même devise de référence. |

Vous pouvez vous arrêter au portefeuille si vous voulez seulement consulter vos soldes. Par exemple, pour suivre votre portefeuille en euros, créez un portefeuille, puis une valorisation en **EUR**. Ajoutez une répartition si vous voulez voir le poids de chaque actif.

## Installation

- Jeedom **4.4.20** ou ultérieur et PHP avec les extensions **cURL** et **OpenSSL**.
- Accès HTTPS à `api.kraken.com` ; la valorisation et la répartition nécessitent également un accès au WebSocket sécurisé de Kraken.
- Pour une installation manuelle, copiez le contenu du dépôt dans le dossier `plugins/kraken` de votre installation Jeedom. Activez ensuite **Kraken** dans **Plugins → Gestion des plugins**.

## Configuration du plugin

Dans **Plugins → Gestion des plugins → Kraken**, la section **Configuration** affiche le numéro de version du plugin, suivi de **(beta)** si Jeedom identifie l’installation comme bêta.

Dans **Plugins → Gestion des plugins → Kraken**, cochez **Afficher le panneau desktop** et sauvegardez si vous voulez accéder au panneau. Cette option est décochée par défaut. Après avoir rechargé Jeedom, ouvrez **Accueil → Kraken**. Les graphiques nécessitent une valorisation active et ne déclenchent aucun appel à Kraken. Le bilan fiscal, lui, nécessite un portefeuille actif et charge le registre à la demande.

## Onglet Équipement

Ouvrez **Plugins → Organisation → Kraken**, puis cliquez sur **Ajouter**. Donnez un nom à l’équipement, choisissez son **Type d’équipement** et, si nécessaire, son **Objet parent**. Cochez **Activer** pour autoriser les actualisations et **Visible** si vous voulez l’afficher sur le tableau de bord. Dans la liste des équipements, le badge du logo indique le type au survol.

### Portefeuille Kraken

1. Dans Kraken Pro, [créez une clé API dédiée](https://support.kraken.com/fr/articles/how-to-create-an-api-key-on-kraken-pro). Cochez **Interroger les fonds** (**Query Funds**). Si vous comptez aussi valoriser le portefeuille, activez **Interface WebSocket**. N’accordez aucune permission d’ordre, de dépôt ou de retrait.
2. Dans Jeedom, choisissez le type **Portefeuille Kraken** et renseignez la **Clé API** et le **Secret API**.
3. Activez l’équipement et sauvegardez. Les soldes apparaissent dans l’onglet **Commandes** après le premier relevé réussi.

Les identifiants sont chiffrés au stockage. Les champs restent vides après la sauvegarde : laissez-les ainsi pour conserver la clé, ou renseignez les deux champs pour la remplacer. Les clés qui exigent un code 2FA à chaque requête API ne sont pas prises en charge ; ne désactivez pas la 2FA de connexion à votre compte.

Les soldes proviennent de l’API REST Balance. Chaque actif a sa propre commande, y compris les variantes renvoyées séparément par Kraken, comme les suffixes `.F`.

### Valorisation en devise

1. Ajoutez un équipement **Valorisation en devise** et choisissez un **Portefeuille source** actif. Il utilise la clé de ce portefeuille, avec la permission **Interface WebSocket** activée.
2. Sélectionnez une **Unité de valorisation**, par exemple **EUR** ou **BTC**. Les unités proposées dépendent des paires Kraken et des actifs détenus.
3. Activez et sauvegardez l’équipement. Vous obtenez les commandes **Valeur BTC**, **Valeur ETH**, etc., et la commande **Total** dès la première valorisation complète.

La valorisation utilise les soldes agrégés **Spot + Earn** fournis par Kraken et le dernier cours disponible, hors frais. Le plugin privilégie une paire directe, puis tente une conversion intermédiaire. Un solde déjà exprimé dans l’unité choisie est compté à sa valeur nominale.

Kraken documente [le suffixe `.S`](https://support.kraken.com/articles/360039879471-what-is-asset-s-and-asset-m-) comme un solde staké. Pour la valorisation du portefeuille et le suivi annuel indicatif, les anciens codes `ETH2.S`, `DOT28.S` et `SOL03.S` utilisent respectivement les cours d’ETH, de DOT et de SOL. Ces correspondances sont définies dans le fichier local [`core/config/legacy-staked-assets.json`](../../core/config/legacy-staked-assets.json), sous la forme `« code Kraken en majuscules » → « actif sous-jacent en majuscules »`. Le plugin ne déduit pas le sous-jacent des codes inconnus en supprimant leurs chiffres. Ce rapprochement ne change pas le calcul fiscal.

Si un cours manque, la commande **Actifs sans cours** indique l’actif concerné. Le plugin ne l’estime pas à zéro : il conserve la dernière estimation si elle existe, ainsi que le dernier total complet. Un portefeuille vide donne un total de zéro. Pour suivre plusieurs unités sans les mélanger dans un même historique, créez une valorisation distincte pour chacune.

### Répartition en %

1. Ajoutez un équipement **Répartition en %** et sélectionnez une **Valorisation source** active. Il n’y a pas de nouvelle clé API à renseigner.
2. Activez et sauvegardez. Les commandes **Part BTC**, **Part EUR**, etc. indiquent la valeur de chaque actif divisée par le total, en pourcentage.

La répartition relit les soldes à son propre rythme et reprend l’unité de la valorisation source. Si un cours manque, les dernières parts sont conservées. Si le portefeuille est vide, les parts existantes sont remises à zéro.

### Suivi des cours

1. Ajoutez un équipement **Suivi des cours** et choisissez une **Devise de référence**, par exemple **EUR**. Aucun compte Kraken ni portefeuille source n’est nécessaire.
2. Dans l’onglet **Commandes**, cliquez sur **Ajouter un cours** en haut à droite, sélectionnez un actif dans la liste et validez. Répétez l’opération pour chaque actif souhaité, puis sauvegardez. Sans sélection, seules **Actualiser** et **Dernière actualisation réussie** sont créées.
3. Activez l’équipement pour recevoir les cotations. Par exemple, **Cours BTC** indique combien vaut **1 BTC** dans la devise de référence. Les cours sont historisés par défaut et vous pouvez retirer les commandes que vous ne souhaitez plus suivre.

La liste est construite à partir des marchés Kraken. Le plugin utilise le dernier cours connu, en privilégiant une paire directe. Si une conversion intermédiaire est nécessaire, le cours est une estimation. Si un cours devient indisponible, sa dernière valeur est conservée et l’erreur est signalée. Pour ne pas mélanger les unités dans un même historique, créez un équipement distinct par devise de référence.

Les listes de devises et d’actifs récupèrent les noms en direct auprès de `status.kraken.com`, sans clé API. Elles affichent par exemple **EUR - Euro** ou **BTC - Bitcoin**. Si aucun nom n’est disponible ou que l’API de statut ne répond pas, les actifs restent sélectionnables par leur code.

### Auto-actualisation et ordre des commandes

Chaque équipement a son propre champ **Auto-actualisation**. Laissez-le vide pour actualiser toutes les minutes, ou indiquez une expression cron (par exemple `*/5 * * * *` pour toutes les cinq minutes). Le bouton **?** ouvre l’assistant de Jeedom. La tâche minute `cron` du plugin doit être active ; elle remplace l’ancienne tâche `cron5`. La sauvegarde et la commande **Actualiser** permettent aussi de lancer un relevé sans attendre le cron.

Pour les valorisations et les répartitions, l’option **Trier par valeur décroissante à la sauvegarde** est décochée par défaut. Une fois cochée, les commandes par actif sont triées de la plus grande à la plus petite valeur, à la sauvegarde et à chaque actualisation réussie. **Dernière actualisation réussie** est placée en dernier.

## Onglet Commandes

Les types d’équipement utilisent les mêmes colonnes. Le type et le Logical ID sont affichés en lecture seule. Les commandes d’information peuvent être historisées ; seuls les cours ajoutés manuellement peuvent être retirés de la liste.

| Commande | Utilisation |
| --- | --- |
| **Actualiser** | Lance un relevé à la demande. |
| **Dernière actualisation réussie** | Indique quand les données ont été actualisées avec succès pour la dernière fois. |
| **Commandes de solde** | Affichent la quantité détenue, dans l’unité de chaque actif. |
| **Valeur …**, **Total** | Affichent la valorisation par actif et le dernier total complet, dans l’unité de la valorisation. |
| **Actifs sans cours** | Indique les actifs sans conversion disponible, ou **Aucun**. |
| **Part …** | Affiche la part de chaque actif, en pourcentage. |
| **Cours …** | Affiche le cours d’une unité de l’actif choisi, dans la devise de référence. |

Les nouvelles commandes numériques sont **historisées** par défaut. Vous pouvez décocher **Historiser** pour arrêter l’enregistrement de nouvelles valeurs. Les actualisations et mises à jour du plugin ne modifient pas ce réglage sur les commandes existantes. Un actif absent d’un relevé réussi des soldes passe à zéro sans que sa commande soit supprimée.

## Widget de répartition

Sur un équipement **Répartition en %**, cochez **Afficher le camembert de répartition** dans l’onglet **Équipement**, puis sauvegardez. Le graphique en anneau remplace les commandes dans la tuile Jeedom sans changer le bandeau ni les contrôles de la tuile. La légende est triée par poids et les pourcentages s’affichent au survol.

Cliquez sur une part pour ouvrir son historique si sa commande est visible et historisée. Une commande masquée conserve sa part dans l’anneau en gris, mais n’apparaît pas dans la légende. Décochez l’option pour retrouver l’affichage standard sans perdre les commandes ni leur historique.

## Panneau Kraken

Après avoir activé le panneau, ouvrez **Accueil → Kraken** et choisissez une valorisation. Si plusieurs équipements de répartition sont liés à cette valorisation, choisissez aussi la répartition à afficher. Le panneau peut afficher son anneau même si le camembert de la tuile est désactivé.

| Graphique | Lecture |
| --- | --- |
| **Répartition actuelle** | Anneau représentant les dernières parts connues. |
| **Historique de la valeur totale** | Évolution du total dans l’unité choisie. |
| **Historique de la valeur par actif — aires empilées** | Toutes les valeurs par actif, cumulées. |
| **Évolution des parts (%) par actif — aires empilées** | Toutes les parts, cumulées. |
| **Historique de la valeur par actif** et **Évolution des parts (%) par actif** | Choisissez un actif pour lire son historique seul. |
| **Historique des soldes par actif** | Choisissez un actif pour suivre son solde sans additionner des unités différentes. |

Dans les aires empilées, l’actif le plus important selon sa dernière valeur connue est en bas. Cliquez sur un actif dans la légende pour masquer ou réafficher sa courbe. Masquer un actif ne recalcule pas les pourcentages des autres. Dans les sélecteurs individuels, les actifs sont triés par dernière valeur décroissante, avec la valeur et l’unité entre parenthèses.

Les courbes utilisent les commandes numériques visibles et historisées et la période d’affichage de l’historique configurée dans Jeedom. Les aires conservent la dernière valeur entre deux relevés, mais n’affichent rien avant le premier point connu.

### Fiscalité française

Dans **Accueil → Kraken → Fiscalité française**, sélectionnez un portefeuille puis cliquez sur **Calculer le bilan annuel**. Le calcul s’exécute dans une tâche Jeedom en arrière-plan ; le panneau suit son état par des requêtes courtes et affiche automatiquement le résultat. Au chargement et au changement de portefeuille, il consulte le suivi existant et affiche la barre animée si un bilan est en cours, sans lancer de calcul ni appeler Kraken. Il reprend automatiquement un suivi compatible avec les paramètres du formulaire ; une confirmation différente du périmètre est signalée sans cocher la case à votre place. La barre n’affiche pas de pourcentage. Il faut activer les tâches cron Jeedom et ajouter à la clé en lecture seule la permission **Interroger les écritures du registre** (**Query ledger entries**). Le relevé de marge repose sur ce registre et ne nécessite pas de lire l’historique des transactions. Le bilan n’est jamais envoyé aux impôts.

Le suivi du portefeuille présente les dépôts, retraits, achats et ventes EUR repérés dans le registre du compte Spot par défaut, par année civile depuis le premier mouvement disponible, même avant 2019. L’année en cours est provisoire. L’estimation 2086 commence en 2019 ; aucun calcul fiscal n’est effectué selon le régime antérieur. Ne confirmez le périmètre que si ce compte couvre tout le portefeuille et toutes les opérations crypto du foyer, y compris les acquisitions antérieures. L’outil ne rapproche pas d’autres comptes ni wallets.

Pour conserver un bilan au-delà du cache temporaire, créez un équipement **Bilan fiscal persistant**, sélectionnez le portefeuille source et confirmez ou non le périmètre du foyer. Le panneau affiche automatiquement le dernier rapport enregistré pour l’équipement choisi, sans appel à Kraken. Son bouton lance un recalcul explicite et met à jour cet équipement ; sans équipement sélectionné, le rapport reste temporaire. La commande **Recalculer le bilan fiscal** permet aussi de lancer le calcul depuis Jeedom.

L’équipement historise la **valeur totale du portefeuille Kraken en EUR** et la **quantité détenue par crypto**, sans les soldes en devises officielles. Les points sont écrits directement dans `historyArch`, sans lissage, à la fin des années closes, à la date d’arrêté de l’année en cours et juste avant chaque cession identifiée. Les dates sont en heure de Paris. Une valeur ou une composition inconnue ne produit pas de point ; le zéro d’une quantité signifie que l’actif est absent d’un relevé connu. À la même seconde, seul le dernier relevé est archivé, mais toutes les cessions restent dans le rapport.

La valeur et la composition ne suffisent pas à justifier l’impôt : le panneau relit le rapport complet, qui conserve aussi le prix et les frais de cession, le capital fiscal et le gain ou la perte. Un recalcul remplace les points des commandes encore historisées. Après le premier recalcul réussi, les anciennes commandes fiscales redondantes et leurs historiques sont retirés ; les autres historiques ne sont pas modifiés.

Le capital de départ au 1er janvier 2019 retient uniquement le coût des actifs encore détenus à cette date (voir le [BOFiP, § 130](https://bofip.impots.gouv.fr/bofip/11968-PGP.html/identifiant%3DBOI-RPPM-PVBMC-30-20-20190902)). Si le registre est réconcilié, une vente intégrale contre euros élimine le coût de l’actif vendu, même s’il a été acquis à plusieurs prix. Après une vente partielle, le plugin ne reconstitue le coût restant que si les unités détenues avaient le même coût unitaire. Il n’applique pas de moyenne ni de règle d’affectation des lots par défaut. Les opérations sur marge antérieures à 2019 sont présentées séparément et leur traitement fiscal reste à vérifier ; elles ne sont pas transformées en achats ou cessions Spot. Les échanges crypto-crypto avant 2019 restent hors périmètre de cette reconstitution. Lorsque le capital de départ ne peut pas être reconstitué, le motif est affiché une seule fois au-dessus de l’estimation fiscale ; l’absence de vente en EUR repérée sur Kraken ne signifie pas qu’il n’y a rien à déclarer.

La section **Dépôts et retraits crypto repérés** liste à part les écritures de dépôt et de retrait crypto, avec l’heure de Paris, l’actif, la quantité hors frais et les frais dans le même actif. Utilisez-la pour rapprocher ces mouvements avec les historiques de vos autres portefeuilles ou plateformes. Kraken seul ne permet pas de conclure à un transfert vers votre propre portefeuille, à une utilisation des fonds ou à une perte. La liste est informative et ne change pas le calcul fiscal ni ses blocages.

La valeur indicative des cryptos Kraken est calculée indépendamment du bilan fiscal, si les soldes du registre se réconcilient. Le plugin recherche d’abord le dernier cours public sur une paire Kraken en EUR, en élargissant sa fenêtre de 1 minute à 15 minutes, puis 1 heure et jusqu’à 24 heures avant la date retenue. Si aucun cours n’est trouvé, il peut utiliser le dernier point antérieur du graphique historique journalier EUR du site Kraken, à condition que ce point date de moins de 48 heures. Ce recours utilise un endpoint interne non documenté : son format ou son accès peuvent changer ; la source est signalée dans le tableau. Les suffixes Kraken `.B`, `.F`, `.M` et `.S` utilisent le cours de l’actif sous-jacent. Les symboles du registre sans cours exploitable sont listés par année. Le sous-total estimé ne couvre que les actifs pour lesquels un cours a été trouvé ; si aucun actif détenu n’a de cours, aucun montant n’est affiché. L’absence de calcul 2086 avant 2019 n’est pas une exonération : certaines cessions étaient imposables selon le [régime alors applicable](https://bofip.impots.gouv.fr/doctrine/pgp/11978-PGP), que le plugin ne calcule pas.

Un seul bilan peut être calculé à la fois pour un même portefeuille, même depuis plusieurs onglets ou utilisateurs. Les paramètres du formulaire restent désactivés pendant le suivi compatible. Une nouvelle demande avec les mêmes paramètres rejoint le calcul en cours au lieu de le redémarrer. Après un rechargement, le suivi mémorisé dans l’onglet reprend automatiquement pour le même portefeuille et la même confirmation du périmètre, y compris si le résultat est déjà prêt. En cas de perte de connexion, recliquez avec ces mêmes paramètres pour reprendre le suivi. Le bilan est conservé temporairement dans le cache Jeedom pendant une heure, accessible uniquement aux utilisateurs ayant le droit de lecture du portefeuille ; seul son identifiant de suivi est mémorisé dans l’onglet du navigateur. Le calcul dispose d’un délai de quinze minutes ; une tâche qui ne démarre pas ou s’interrompt produit une erreur explicite.

L’activation, la mise à jour et la désactivation du plugin arrêtent et suppriment ses tâches fiscales. Les calculs interrompus sont marqués en erreur immédiatement ; leurs verrous sont libérés par l’arrêt des processus. Les autres tâches Jeedom et les bilans déjà terminés ne sont pas supprimés.

Sous la barre, le panneau indique la dernière étape atteinte : attente du démarrage, pages et écritures lues, puis cours vérifiés avec l’actif et l’année traités et le nombre de cours manquants. Le compteur concerne les recherches d’évaluation, pas le nombre d’appels API ; il est actualisé par étapes. Ce suivi ne nécessite pas d’activer le niveau **Debug** et n’ajoute aucun appel à Kraken. Le journal `kraken` conserve les étapes en niveau **Debug**. Kraken ne fournit pas le nombre total de pages à l’avance ; il est affiché une fois le registre entièrement lu.

Si le bilan affiche **Opération non prise en charge**, activez le niveau **Debug** dans **Plugins → Gestion des plugins → Kraken → Logs et surveillance**, puis relancez **Calculer le bilan annuel**. Recherchez `Bilan fiscal : opération non prise en charge` dans le journal `kraken`. Ce diagnostic détaille l’opération à l’origine de l’avertissement : heure UTC pour la retrouver dans l’export Kraken, motif du rejet, nombre d’écritures et, pour les cinq premières au maximum, type, sous-type, classe, actif et signes du montant et des frais. Il ne consigne ni montants exacts, ni soldes, ni références Kraken.

Le tableau **Transactions à vérifier** affiche les groupes d’opérations non pris en charge, les incohérences de soldes et les cessions dont la valorisation est indisponible, même après le premier blocage. Il indique la date en heure de Paris, la source Kraken, le type/sens, les actifs ou la paire et le motif. Les débits et crédits du registre sont affichés séparément, hors frais et dans leur unité d’origine ; les frais sont indiqués à part. Un crédit crypto `transfer` isolé, positif et sans frais est signalé avec une origine et un capital fiscal à vérifier : il n’est pas automatiquement qualifié de distribution gratuite, d’achat ou de transfert interne. S’il est réconcilié avec le solde du registre, il n’empêche pas le suivi de la composition et de la valeur du portefeuille.

Dans le [registre Kraken](https://support.kraken.com/articles/360001169383-how-to-interpret-ledger-history-fields), le staking et le déstaking peuvent être des transferts internes entre le solde Spot et le solde staké, par exemple `spottostaking` et `stakingfromspot` pour les deux côtés d’une allocation ancienne. Un crédit `reward` est une récompense, pas la contrepartie d’un transfert. Kraken utilise le type `staking` principalement pour les récompenses, et `earn` pour plusieurs opérations, dont les allocations et les récompenses. Le plugin rapproche d’abord les transferts `spottostaking` / `stakingfromspot` par `refid` commun. À défaut, deux écritures de type `transfer` peuvent être rapprochées si elles sont l’unique paire candidate au même instant du registre (fractions de seconde comprises). Pour un débit `spottostaking` et un crédit `stakingfromspot`, le plugin accepte aussi un écart maximal de deux minutes, quel que soit l’ordre d’enregistrement, si chacun n’a qu’une contrepartie possible. Le débit et le crédit doivent toujours être exactement opposés, sans frais et concerner deux codes de la même crypto, par exemple `XXBT` et `XXBT.F` ou `XETH` et `ETH2.S`.

La section **Récompenses de staking et Earn par année** cumule les crédits crypto de type `staking` sans sous-type et les crédits `staking` ou `earn` de sous-type `reward`. Elle indique le nombre de crédits et la quantité totale hors frais, par crypto sous-jacente (par exemple `ATOM.S` regroupé sous `ATOM`) et par année civile en heure de Paris. Les transferts et les récompenses en monnaies fiat en sont exclus. Kraken utilise aussi `earn/reward` pour les récompenses Opt-In ; ce relevé ne les distingue pas des récompenses de staking. Les récompenses repérées ne figurent plus dans **Transactions à vérifier** pour leur seul type, mais une incohérence de solde reste signalée. Le tableau n’est ni une estimation en euros ni un calcul fiscal : il ne modifie pas les blocages existants et n’ajoute aucun appel à Kraken.

La section **Airdrops par année** distingue les crédits crypto `staking/airdrop` et `earn/airdrop` des récompenses de staking. Par exemple, un crédit `FLR.S` est compté sous `FLR`. Les quantités entrent dans la composition du portefeuille et dans sa valorisation si les cours sont disponibles. Le capital fiscal reste à vérifier à partir du premier airdrop reconnu : le plugin ne traite pas le crédit comme un achat, une cession ou un actif acquis à 0 €.

La section **Transferts de staking et migrations rapprochés** affiche les transferts reconnus avec leur actif, quantité et les deux codes de registre. Par exception, un débit et un crédit `transfer/migration` peuvent porter le même code d’actif, par exemple `DOT28.S` des deux côtés, si la paire est unique, de quantités opposées et sans frais. Ces deux écritures peuvent être séparées d’au plus une milliseconde dans la même seconde civile, par exemple six microsecondes pour une migration `FLR.S`. Elles sont traitées ensemble, avec contrôle de la continuité des soldes, sans modifier le capital fiscal. Les transferts ambigus, avec frais ou sans contrepartie compatible restent dans **Transactions à vérifier** et bloquent toujours le calcul fiscal.

En niveau **Debug**, recherchez `Bilan fiscal : détail transfert à vérifier` dans le journal `kraken`. Chaque transfert non résolu comporte son montant, ses frais et son solde exacts, ainsi qu’une empreinte stable de sa référence Kraken, pour permettre le diagnostic sans publier l’identifiant original. Ces lignes contiennent des données financières : partagez seulement celles nécessaires au diagnostic. Un changement de code comme `RNDR` vers `RENDER`, ou un transfert depuis Futures, n’est pas rapproché sur la seule base de sa date ou de son actif.

Seuls les achats et ventes contre euros et les échanges crypto-crypto sans soulte ni frais font partie du calcul. Les historiques incohérents, les transferts crypto non résolus, Earn, dérivés, opérations sur marge ou cours manquants empêchent le calcul fiscal à partir de l’année concernée. Les cours des autres actifs sont estimés à partir des transactions publiques Kraken sur une paire directe en EUR, au plus une minute avant la date retenue. L’écran détaille les années d’application et renvoie à la [méthode de calcul du BOFiP](https://bofip.impots.gouv.fr/bofip/11968-PGP.html/identifiant%3DBOI-RPPM-PVBMC-30-20-20190902), à l’[annexe 2086](https://www.impots.gouv.fr/formulaire/2086/declaration-des-plus-ou-moins-values-de-cessions-dactifs-numeriques) et au [formulaire 3916-bis](https://www.impots.gouv.fr/formulaire/3916/declaration-par-un-resident-dun-compte-letranger-ou-dun-contrat-de-capitalisation-o). Le plugin ne calcule pas l’impôt.

Les échanges au comptant dont le registre porte le sous-type `tradespot` sont reconnus, comme ceux au sous-type vide ou `spot`, sous réserve des autres contrôles. Un achat en euros avec frais déduits de la crypto reçue conserve le montant effectivement payé en EUR et la quantité nette reçue. Les échanges crypto-crypto rapprochés avec frais figurent dans **Opérations reconnues à vérifier fiscalement**, avec leurs montants et leurs frais en unités d’origine. Ils ne créent pas de cession EUR et le traitement fiscal des frais n’est pas supposé.

Les dépôts et retraits crypto identifiés restent dans **Dépôts et retraits crypto repérés**, sans doublon dans la liste des opérations non reconnues, sauf incohérence. Le rapprochement avec un portefeuille ou compte extérieur reste nécessaire pour valider leur effet sur le capital fiscal.

La section **Résultat des opérations sur marge** cumule séparément les montants `margin`, les frais `margin` et les frais `rollover`, par année et devise officielle du registre. Le résultat net est le P/L brut moins ces deux catégories de frais. Une écriture `rollover` n’est reconnue que si son montant hors frais est nul. Ce relevé décrit les flux réels de marge sans prétendre les rattacher à une position précise ; il s’applique aux positions longues comme courtes. Il n’alimente pas les achats, les cessions ou les plus-values Spot. Un débit EUR et un crédit crypto `settled` sans frais, avec la même référence et le même horodatage, figurent dans **Opérations reconnues à vérifier fiscalement** : ils ne sont comptés ni comme nouvel achat Spot ni comme perte de marge. La composition et la valeur du portefeuille reposent sur les soldes du registre, sans ajouter les actifs empruntés ou les positions ouvertes sur marge. Le capital fiscal reste à vérifier.

La section **Conversions et migrations rapprochées** distingue ces conversions des transferts de staking. Pour USDT (y compris `USDT.F`) vers USDC, le plugin rapproche deux écritures `transfer/delistingconversion`, sans frais, séparées d’au plus 24 heures et dont les quantités diffèrent d’au plus 1 % du débit. Pour la [migration RNDR → RENDER documentée par Kraken](https://support.kraken.com/articles/kraken-to-support-rndr-migration-to-render), il exige deux écritures `transfer/spotfromfutures` en août 2024 (UTC), sans frais, de quantités exactement opposées, avec au plus dix jours d’écart, dans les deux sens chronologiques. Chaque écriture doit avoir une seule contrepartie possible ; aucune référence commune n’est exigée. Ce traitement ne couvre que les opérations à partir de 2019. Les deux quantités et codes restent affichés séparément.

Ces conversions sont traitées comme des échanges crypto-crypto sans soulte ni frais : elles ne créent pas de cession EUR ni de nouveau capital d’acquisition. Les soldes restent ceux du registre. Si une cession EUR intervient entre les deux écritures, le calcul fiscal est bloqué plutôt que de supposer une valeur du portefeuille pendant la conversion. Une conversion encore en cours à la fin de l’année empêche aussi d’afficher une valeur de portefeuille incomplète. Les conversions ambiguës, avec frais ou hors limites restent signalées et journalisées.

## Dépannage

- **Aucune valorisation dans le panneau** : créez et activez une valorisation, puis vérifiez que votre compte Jeedom dispose du droit de lecture. Sans valorisation accessible, le panneau affiche un message à la place des graphiques.
- **Pas d’anneau ni d’historique des parts** : activez un équipement **Répartition en %** lié à la valorisation sélectionnée. L’anneau nécessite au moins une part positive.
- **Historique vide** : vérifiez que la commande est visible et historisée et que la période choisie contient des relevés.
- **Soldes ou valeurs qui ne changent plus** : vérifiez **Dernière actualisation réussie**, testez **Actualiser** et consultez le journal `kraken`. Les derniers résultats sont conservés si un relevé échoue. Si Kraken rejette la clé ou la signature, corrigez les identifiants ou relancez manuellement **Actualiser** pour reprendre les relevés.
- **Actualisation différée** : si une actualisation est déjà en cours ou si un équipement source est absent ou désactivé, le cron passe son tour sans répéter d’erreur dans le journal. Rétablissez la source ou attendez la prochaine échéance.
- **Bilan fiscal non démarré avec une tâche active** : les premières versions du calcul en arrière-plan pouvaient bloquer la tâche sur un verrou hérité au lancement. Après mise à jour, le nettoyage du plugin arrête ces anciennes tâches ; relancez ensuite le bilan.

Les soldes et les historiques sont des données sensibles. Limitez les droits de lecture des équipements et des journaux Jeedom.

## Journal des versions

[Consulter le journal des versions](changelog.md).
