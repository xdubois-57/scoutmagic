---
id: import-bancaire-refus
title: "Import bancaire : fichier refusé"
summary: Pourquoi un relevé a été refusé en entier, et quoi corriger.
category: Espace animateurs
role_min: intendant
discovery: off
question: Pourquoi mon import bancaire a-t-il été refusé ?
question: Que corriger dans un relevé que le site refuse ?
paths: /finance/import
related: importer-extraits, import-bancaire-lignes
---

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
- **Une ligne déjà importée reculerait trop loin** : le fichier lui donne
  une date antérieure à l'exercice précédent. La page nomme la ligne ;
  vérifiez sa date dans le fichier ou exportez-le à nouveau.
- **Le solde après ce relevé manque** au premier import d'un compte, pour un
  fichier qui ne le donne pas (CSV BNP). Saisissez-le dans le champ
  « Solde après ce relevé » : c'est le solde final de l'extrait, celui qui suit
  la dernière opération, et non le solde d'ouverture.
- **Le solde après ce relevé manque** alors que le fichier apporte une nouvelle
  opération datée du jour du dernier solde de référence, ou d'avant, et va
  jusqu'à ce jour ou plus loin (CSV BNP) : choisissez de nouveau le fichier et
  indiquez le solde de la banque. Un relevé plus ancien, terminé avant ce jour,
  s'importe sans solde.
- **Un solde saisi alors qu'il n'a pas lieu d'être** : le fichier le donne
  déjà (CODA) ou il couvre plusieurs comptes. Laissez le champ vide.
- **Un solde illisible** : écrivez-le `1234,56`. `1.234` peut se lire de deux
  façons.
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
- **Une communication écrite comme un nombre arrondi**, par exemple
  `1,03195E+11` (un nombre d'au moins douze chiffres) : un tableur a ouvert
  puis réenregistré le fichier, et les
  chiffres perdus ne se retrouvent pas. Téléchargez de nouveau l'extrait depuis
  la banque et importez-le sans l'ouvrir.

Dans tous ces cas, **rien n'est importé**, sur aucun compte : un
fichier entre en entier ou pas du tout.
