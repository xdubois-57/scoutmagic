---
id: import-bancaire-solde
title: "Import bancaire : le solde"
summary: D'où vient le solde d'un compte, et comment le corriger en réimportant un relevé.
category: Espace animateurs
role_min: intendant
discovery: off
question: Pourquoi mon solde ne correspond-il pas à celui de la banque ?
question: Comment corriger le solde d'un compte ?
question: Puis-je importer un ancien relevé après un plus récent ?
paths: /finance/import
related: importer-extraits, import-bancaire-lignes, import-bancaire-refus
---

## D'où vient le solde

Le site part d'un **solde de référence** et y ajoute les mouvements datés
après lui. Un fichier CODA donne ce solde lui-même : laissez le champ vide. Un
CSV BNP ne le donne pas ; le champ « Solde après ce relevé » est alors :

- **obligatoire** au premier import d'un compte ;
- **facultatif** ensuite : sans lui, le solde se recalcule depuis les
  mouvements.

C'est le solde final du relevé, celui qui suit sa dernière opération. Il fait
foi à la date de la dernière ligne du fichier.

## Corriger un solde

Réimportez un relevé BNP du compte en indiquant le bon solde : le même fichier
convient, ses lignes déjà présentes sont ignorées. Le solde saisi **remplace**
celui de cette date, et tout ce qui suit se recalcule, jusqu'au solde de
référence suivant s'il y en a un. Pour corriger le solde d'aujourd'hui, prenez
donc votre relevé le plus récent.

La page de résultat affiche l'écart avec le solde calculé. S'il vous surprend,
cherchez une période qui manque. Pensez aussi au dernier jour d'un relevé : un
paiement arrivé ce jour-là après l'export est considéré comme déjà compris dans
le solde saisi. Indiquez le solde à l'import suivant pour rattraper l'écart.

## Importer un ancien relevé après coup

L'ordre des imports ne compte pas. Un relevé plus ancien complète les soldes de
sa période et ne change pas le solde d'aujourd'hui, que vous indiquiez son
solde ou non. Seule exception : s'il corrige la date d'une ligne déjà présente et
la fait passer de l'autre côté d'un solde donné par un fichier CODA.

Avant le plus ancien mouvement importé, le solde reste inconnu : le site ne
l'invente pas.
