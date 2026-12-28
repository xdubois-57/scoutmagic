---
id: import-bancaire-lignes
title: "Import bancaire : lignes écartées"
summary: Pourquoi des lignes d'un relevé n'ont pas été importées alors que le fichier a été accepté.
category: Espace animateurs
role_min: intendant
discovery: off
question: Pourquoi certaines lignes de mon relevé n'ont-elles pas été importées ?
question: Que faire d'une ligne sans « REFERENCE BANQUE » ?
paths: /finance/import
related: importer-extraits, import-bancaire-refus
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
- **Une ligne au statut autre que « Accepté »** (« Geaccepteerd » dans un
  export en néerlandais), par exemple « Refusé » : la
  banque ne l'a pas exécutée. La page en donne seulement le nombre ; il n'y a
  rien à faire.

## Une ligne déjà présente qui change de date

La banque corrige parfois la date d'un paiement du jour. Au prochain import,
la ligne prend la date du fichier (sauf si son exercice reculait avant le
précédent : le fichier est alors refusé ; un exercice fixé à la main, lui,
ne bouge pas), sans rien perdre de sa catégorie, de son
commentaire ni de ses reçus. La page dit combien de lignes ont changé et, si
un solde saisi à la main devait suivre, de combien il a été ajusté.
Votre solde actuel ne change pas, sauf si la nouvelle date passe de l'autre
côté d'un solde donné par la banque dans un fichier CODA : c'est alors le solde
de la banque qui compte.

Dans un fichier CODA, une date corrigée donne une **nouvelle** ligne : l'ancienne
reste, avec sa catégorie et ses reçus.

## Un libellé arrondi par un tableur

Un mouvement importé avant ce refus peut afficher un libellé comme
`1,03195E+11`. Importez de nouveau l'extrait d'origine de la banque : la ligne
du même compte, de la même référence et du même montant reprend le libellé
exact, si ses chiffres donnent bien ce nombre arrondi. Le montant, la date, le
commentaire et les choix faits à la main ne changent pas. Comme à chaque
import, le libellé exact peut ensuite rapprocher une créance ou un reçu qui
l'attendait, et donner la catégorie de cette créance. Une ligne dont le
libellé ne correspond pas reste à vérifier.
