---
id: import-bancaire-refus
title: "Import bancaire : lignes écartées et refus"
summary: Pourquoi des lignes d'un relevé n'ont pas été importées, ou pourquoi tout le fichier a été refusé.
category: Espace animateurs
role_min: intendant
discovery: off
question: Pourquoi certaines lignes de mon relevé n'ont-elles pas été importées ?
question: Pourquoi mon import bancaire a-t-il été refusé ?
paths: /finance/import
related: importer-extraits, finances
---

## Les lignes mises de côté

La page de résultat nomme chaque IBAN du fichier dont les lignes n'ont
pas été importées, et dit pourquoi :

- **aucun compte du site ne porte cet IBAN** : le compte n'existe pas
  encore sur le site. Le superadmin l'ajoute, avec son IBAN, dans
  Configuration › Comptes ; réimportez ensuite le même fichier, les
  lignes déjà entrées seront ignorées. Aucun compte n'est jamais créé
  à partir d'un relevé ;
- **le compte n'est pas actif**, ou **plusieurs comptes actifs portent
  le même IBAN** : c'est à régler dans Configuration › Comptes ;
- **vous n'avez pas accès au compte** : il est réservé à un rôle plus
  élevé ou au trésorier d'une autre section.

## Les lignes ignorées d'un compte

Le reste du relevé est importé normalement.

- **Une ligne sans « REFERENCE BANQUE »** : c'est la référence que la banque
  écrit dans la colonne « Détails » d'un CSV BNP, et la seule chose qui
  identifie un mouvement. Sans elle, le site ne pourrait pas reconnaître la
  ligne au prochain import. La page la nomme : son numéro dans le fichier, sa
  date, son montant. Exportez à nouveau le fichier depuis votre banque, puis
  importez-le ; les lignes déjà présentes seront ignorées. Une référence tapée
  par le payeur dans sa communication ne compte pas.
- **Une ligne au statut autre que « Accepté »**, par exemple « Refusé » : la
  banque ne l'a pas exécutée. La page en donne seulement le nombre ; il n'y a
  rien à faire.

## Les refus

- **Aucune année scoute ne couvre une date du fichier** : l'exercice
  comptable est l'année scoute, et elle ne se crée jamais depuis un
  relevé. La page nomme les dates et l'année manquante ; celle-ci se
  prépare depuis la page « Année scoute ». Si les dates vous semblent
  fausses, c'est le fichier qu'il faut vérifier.
- **Une ligne plus ancienne que la durée de conservation** (cinq ans par
  défaut) : la purge automatique l'effacerait aussitôt. La page donne la
  date à partir de laquelle les mouvements sont acceptés ; exportez une
  période qui commence à cette date.
- **Le solde après ce relevé manque** au premier import d'un compte, pour un
  fichier qui ne le donne pas (CSV BNP). Saisissez-le dans le champ
  « Solde après ce relevé » : c'est le solde final de l'extrait, celui qui suit
  la dernière opération, et non le solde d'ouverture.
- **Un solde saisi alors qu'il n'a pas lieu d'être** : le fichier le donne
  déjà (CODA), il couvre plusieurs comptes, ou le compte a déjà un solde de
  référence. Laissez le champ vide.
- **Un fichier CODA incohérent** : les mouvements d'un relevé ne mènent pas à
  son solde final. Le fichier est probablement tronqué ; exportez-le à
  nouveau.
- **Un CSV BNP qui porte plusieurs comptes** : ce format ne donne pas de solde
  par compte, et le site ne range pas les lignes d'un compte sous un autre.
  Exportez un fichier par compte depuis votre banque en ligne, et importez-les
  l'un après l'autre.
- **Un montant ou une date illisible dans un CSV BNP** : la page nomme la ligne
  du fichier. Un montant s'écrit `1.234,56`, `35,98` ou `35.98` ; une date,
  `31/12/2026`. Le site refuse plutôt que deviner : `1.234` peut valoir
  1,234 € comme 1 234 €, et un « 31/02 » n'existe pas. Si la ligne vient
  telle quelle de la banque, exportez le fichier à nouveau sans l'ouvrir dans
  un tableur, qui réécrit souvent montants et dates.

Dans tous ces cas, **rien n'est importé**, sur aucun compte : un
fichier entre en entier ou pas du tout.
