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

« Catégories et commentaires des mouvements » reprend, depuis le fichier Excel que la page Finances de votre ancien site exporte, la catégorie et le commentaire de chaque mouvement bancaire. Il ne crée aucun mouvement : il les remet sur les mouvements que ScoutMagic connaît déjà.

## Avant de commencer

Importez d'abord les extraits bancaires de toute la période, dans Finances › Importer. Une ligne du fichier ne s'applique qu'à un mouvement déjà présent dans ScoutMagic. Vérifiez aussi que vos catégories existent sous le même nom dans Configuration › Finances › Catégories : une catégorie inconnue n'est jamais créée.

## Déposer le fichier

Déposez le fichier tel que l'ancien site l'exporte (.xlsx), sans le retoucher, puis cliquez sur « Lire le fichier ». Il doit garder ses colonnes « Numéro de compte », « Date », « Montant », et « Catégorie » ou « Commentaires » ; les autres colonnes sont ignorées. Rien n'est écrit avant votre confirmation : l'aperçu dit combien de catégories et de commentaires seront remplacés.

## Ce que l'import change

- **Une cellule remplie remplace** la catégorie ou le commentaire du mouvement ; **une cellule vide les laisse** tels quels.
- La catégorie reprise compte comme un choix manuel : les règles automatiques ne la changent plus.
- Rien d'autre ne change : montant, date, libellé, exercice, reçus et paiements restent ceux de ScoutMagic. Aucun courriel n'est envoyé.

## Une ligne sans mouvement, ou avec plusieurs

Chaque ligne cherche le mouvement du même compte, du même montant et de la même date (à trois jours près si aucun n'a cette date), puis départage par l'IBAN de la contrepartie et la communication. Le bilan donne, pour chaque ligne écartée, son numéro dans le fichier, sa date, son montant et le motif :

- « Aucun mouvement correspondant dans ScoutMagic » : l'extrait qui le contient n'a pas encore été importé ;
- « Plusieurs mouvements correspondent » : rien ne les départage, la ligne n'est pas appliquée ; corrigez ce mouvement à la main dans Finances › Mouvements ;
- « Mouvement non finalisé sur l'ancien site » : la ligne de séquence 0, qui pouvait encore changer.

## Une catégorie inconnue

Le commentaire de la ligne est repris quand même, et la catégorie du mouvement ne change pas. L'aperçu nomme chaque catégorie inconnue avec son nombre de lignes. Pour la reprendre aussi, créez-la dans Configuration › Finances › Catégories sous le même nom, puis déposez à nouveau le fichier avant de confirmer.

## Déposer un fichier plus récent

Chaque dépôt est examiné à neuf : un export plus récent reprend ce qui a changé sur l'ancien site, et ce qui est déjà à jour est compté dans « Déjà présents ». Attention, le fichier remplace aussi ce que vous avez saisi dans ScoutMagic depuis : ne le redéposez que pendant la migration.
