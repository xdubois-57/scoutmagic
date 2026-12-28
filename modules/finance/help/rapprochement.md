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
désigne une créance qu'il connaît. « Paiements à traiter » réunit
**uniquement** ce qui attend votre décision, dans **une seule** des quatre
rubriques ; tout traité, la page est vide.

Un mouvement **sans communication structurée** n'est pas un paiement à
traiter : il reste dans « Mouvements ». Si c'est pourtant le paiement
d'une créance, ouvrez-le et choisissez « Rattacher à une créance ».

## À répartir

Un virement unique qui couvre plusieurs créances du même foyer. Le site
propose la répartition, vous corrigez puis confirmez. Une ligne refusée,
ou un montant illisible (« 2450,50 » se lit, pas « 2.450 »),
annule toute la répartition. Si la famille voulait plutôt être
remboursée, choisissez « Rembourser plutôt » : le surplus passe en trop-perçu à rembourser.

## Non imputés

Un crédit dont la **communication structurée valide** ne désigne aucune
créance, ou une créance créée bien après lui (plus d'un an scout) : il
n'est pas rattaché tout seul. De même pour un virement citant
plusieurs créances sans en payer aucune. Deux issues :

- le **rattacher** à une créance, en tapant le nom du membre ;
- indiquer que **ce paiement ne correspond pas à une créance
  ScoutMagic**. La décision est conservée : le crédit ne revient
  pas au prochain import, et il reste visible dans « Mouvements ».

## Trop-perçus

Une créance ayant reçu plus que son montant, sans que ce surplus soit
déjà proposé à la répartition. Deux réponses : le déclarer à rembourser,
ou l'imputer sur une autre créance du même foyer, souvent la bonne
réponse : un parent qui arrondit veut payer.

Une location peut afficher un trop-perçu attendu : depuis la réservation,
le gestionnaire y a rattaché en entier un virement sans communication,
celui d'un assureur, avant le décompte qui facture le dégât.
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
> fait **et** les deux comptes réimportés. Entre-temps, ce n'est pas un
> défaut.

## Montrer le QR à un parent

Sur une créance impayée ou partielle, « Afficher le QR » ouvre un code
plein écran, à faire scanner avec l'application bancaire du parent. Il
demande ce qui **reste** à payer, jamais le montant de départ. Le nom du
membre reste affiché : c'est ce qui évite de montrer la créance du
voisin.
