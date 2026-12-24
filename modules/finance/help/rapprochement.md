---
id: rapprochement
title: Paiements à traiter
summary: Dans les Finances, « Paiements à traiter » propose de répartir un virement groupé entre les créances du foyer : vous corrigez, puis confirmez. Trop-perçus et communications inconnues s'y règlent aussi.
category: Espace animateurs
role_min: intendant
discovery: 3
question: Un parent a payé pour trois enfants en un virement, que faire ?
question: Un virement porte une communication que le site ne reconnaît pas, que faire ?
question: Un virement est arrivé sans communication, comment le rattacher ?
question: Comment rembourser une famille qui a payé en trop ?
paths: /finance/reconciliation, /finance/receivables/*/qr
related: campagnes, finances, importer-extraits, controle-des-creances
---

Le site rattache tout seul un virement dont la communication structurée
désigne une créance qu'il connaît — sauf un virement daté de bien avant
elle (avant l'année scoute qui précède celle où elle a été créée), qui
attend votre décision. « Paiements à traiter » réunit
**uniquement** ce qui attend ensuite une décision de votre part. Une
situation n'apparaît que dans **une seule** des quatre rubriques, et
chacune a une issue : tout traité, la page est vide.

Un mouvement **sans communication structurée** n'est pas un paiement à
traiter : il reste dans « Mouvements ». Si c'est pourtant le paiement
d'une créance, ouvrez-le et choisissez « Rattacher à une créance ».

## À répartir

Un virement unique qui couvre plusieurs créances du même foyer. Le site
propose la répartition, vous corrigez puis confirmez. Une ligne refusée
annule toute la répartition. Si la famille voulait plutôt être remboursée, choisissez « Rembourser
plutôt » : le surplus passe en trop-perçu à rembourser.

## Non imputés

Un crédit qui porte une **communication structurée valide** ne
correspondant à aucune créance, sur aucun compte — ou qui désigne une
créance créée bien après lui : la page le dit, et ne le rattache pas
toute seule. Deux issues :

- le **rattacher** à une créance, en tapant le nom du membre ;
- indiquer que **ce paiement ne correspond pas à une créance
  ScoutMagic**. Cette décision est conservée : le crédit ne reviendra
  pas au prochain import, et il reste visible dans « Mouvements ».

## Trop-perçus

Une créance qui a reçu plus que son montant, quand ce surplus n'est pas
déjà proposé à la répartition. Deux réponses : le déclarer à rembourser,
ou l'imputer sur une autre créance du même foyer, souvent la bonne
réponse : un parent qui arrondit veut payer, pas se faire rembourser
6,75 €.

Une location peut afficher un trop-perçu attendu : depuis la réservation,
le gestionnaire y a rattaché en entier un virement sans communication,
celui d'un assureur par exemple, avant le décompte qui facture le dégât.
Attendez ce décompte avant de rembourser.

Pour rembourser, faites le virement depuis la banque **avec la
communication de la créance** : à l'import de l'extrait, le débit est
rapproché tout seul, dans la limite du trop-perçu, et la créance passe
à « remboursé ».

## Mauvais compte

Un paiement dont la communication désigne une créance d'un **autre
compte** — jamais aussi « Non imputé ». **Rien ne s'impute à
distance** : l'argent doit physiquement arriver sur le bon compte.

Faites un vrai virement entre les deux comptes, en **reprenant la
communication d'origine** — sans elle, le crédit qui arrive ne se
rattache à rien. Catégorisez le débit d'un côté et le crédit de l'autre
comme un **mouvement interne**, faute de quoi l'unité compte deux fois
la même recette.

> Les deux signalements restent affichés tant que le virement n'est pas
> fait **et** que les deux comptes n'ont pas été réimportés. Entre les
> deux, ce n'est pas un défaut.

## Montrer le QR à un parent

Sur une créance impayée ou partielle, « Afficher le QR » ouvre un code
plein écran, à faire scanner avec l'application bancaire du parent. Il
demande ce qui **reste** à payer, jamais le montant de départ. Le nom du
membre reste affiché : c'est ce qui évite de montrer la créance du
voisin.
