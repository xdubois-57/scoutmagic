---
id: migration-finances
title: Reprendre les catégories et commentaires des mouvements de l'ancien site
summary: L'export Excel de la page Finances de l'ancien site remet sur chaque mouvement déjà importé sa catégorie et son commentaire.
category: Configuration
role_min: superadmin
discovery: off
question: Comment reprendre les catégories et commentaires de nos mouvements ?
question: Pourquoi une ligne du fichier n'a-t-elle trouvé aucun mouvement ?
question: Que se passe-t-il pour une catégorie qui n'existe pas dans ScoutMagic ?
paths: /config/migration-donnees/finances
---

« Catégories et commentaires des mouvements » reprend, depuis le fichier Excel exporté de la page Finances de votre ancien site, la catégorie et le commentaire de chaque mouvement bancaire. Il ne crée aucun mouvement : il complète ceux que ScoutMagic connaît déjà.

## Avant de commencer

Importez d'abord les extraits bancaires de toute la période, dans Finances › Importer. Les catégories que ScoutMagic ne connaît pas encore sont créées par l'import.

## Déposer le fichier

Déposez le fichier tel que l'ancien site l'exporte (.xlsx), puis cliquez sur « Lire le fichier ». Il doit garder ses colonnes « Numéro de compte », « Date », « Montant », et « Catégorie » ou « Commentaires ». Rien n'est écrit avant votre confirmation.

## Ce que l'import change

- Une cellule remplie remplace la catégorie ou le commentaire, même choisis ou saisis à la main ; une cellule vide les laisse.
- La catégorie reprise devient un choix manuel : les règles automatiques ne la changent plus.
- Aucun courriel n'est envoyé.

## Les lignes écartées

Quand « Détails » porte la référence de la banque (« REFERENCE BANQUE : … »), la ligne retrouve le seul mouvement du compte qui la porte, quels que soient sa date et son montant. Sinon, elle cherche le mouvement du même compte, du même montant et de la même date, à trois jours près, puis départage par la contrepartie et la communication. Le bilan donne le numéro de la ligne, sa date, son montant et le motif :

- « Aucun mouvement de ce compte ne porte cette référence bancaire » : l'extrait BNP n'est peut-être pas importé, ou l'a été en CODA ; la ligne n'est pas cherchée autrement ;
- « Référence bancaire illisible » : incomplète ou arrondie par un tableur ;
- « Aucun mouvement correspondant dans ScoutMagic » : comparez le compte, le montant (avec son signe) et la date à ceux du mouvement ;
- « Plusieurs mouvements correspondent », « Une autre ligne du fichier désigne le même mouvement » ou « … porte la même référence bancaire » : rien n'est appliqué, complétez ce mouvement à la main dans Finances › Mouvements ;
- « … dont un au libellé arrondi par un tableur » : importez de nouveau l'extrait d'origine de la banque, qui répare le libellé, puis redéposez le fichier ;
- « … la communication du fichier est arrondie par un tableur » : demandez un export où elle est écrite en entier ;
- « Mouvement non finalisé sur l'ancien site » : la ligne de séquence 0.

## Les catégories créées

Une catégorie inconnue est créée sous le nom du fichier ; complétez sa description dans Configuration › Finances › Catégories. Toutes sont créées ; l'aperçu nomme les cinquante premières. Si une catégorie désactivée porte ce nom, réactivez-la, puis redéposez le fichier.

## Déposer un fichier plus récent

Un export plus récent reprend ce qui a changé ; le reste est compté dans « Déjà présents ». Il remplace aussi ce que vous avez saisi dans ScoutMagic depuis : ne le redéposez que pendant la migration.
