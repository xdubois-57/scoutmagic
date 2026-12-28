---
id: campagnes
title: Lancer une campagne de paiement
summary: Chaque membre de la liste reçoit sa demande et sa communication structurée ; les paiements se pointent seuls à l'import des extraits bancaires.
category: Espace animateurs
role_min: intendant
discovery: 1
question: Comment réclamer la cotisation à toutes les familles ?
question: Comment savoir qui a payé et qui n'a pas payé ?
paths: /finance/campaigns, /finance/campaigns/new, /finance/campaigns/*
related: etiquettes-paiement, rappels, rapprochement, mes-paiements, finances, importer-extraits, outils-finance
---

Une campagne facture un montant à chaque membre d'une liste — les
cotisations de l'année, le solde d'un camp, un week-end — et suit les
paiements au fur et à mesure que les extraits bancaires arrivent.

## Une créance par membre

Chaque membre de la liste reçoit **sa** demande, avec **sa**
communication structurée. Une famille de trois enfants reçoit donc trois
demandes, et pas une seule au nom du foyer.

C'est ce qui rend chaque virement identifiable à son arrivée : demandez
aux familles **un virement par créance**, et dites-leur pourquoi dans le
rappel.

## Préparer le fichier

Trois étapes, dans cet ordre :

1. Exportez la liste des membres concernés depuis la page « Membres par
   section ».
2. Ajoutez une colonne **Montant** au fichier, et complétez-la ligne par
   ligne — les montants peuvent différer d'une personne à l'autre,
   5 000 € au plus par ligne. Écrivez « 2450 » ou « 2450,50 » :
   « 2.450 », qui se lit de deux façons, est refusé.
3. Rechargez le fichier sur la page « Campagnes », sans supprimer les
   autres colonnes, avec le compte et la **catégorie** où classer les
   paiements.

> Ne reconstruisez jamais la liste à la main dans Excel. La colonne
> « ID interne » produite par l'export est ce qui rattache chaque montant
> au bon membre. Sans elle, le chargement est refusé : le site ne devine
> pas un membre à partir de son nom, que deux frères partagent.

Une ligne dont l'identifiant est absent, vide ou inconnu fait échouer le
chargement **entier** : aucune campagne n'est créée, et l'écran nomme
toutes les lignes fautives d'un coup. Les colonnes que vous gardez en
plus sont libres : elles deviennent les variables de fusion des rappels.

## Suivre les paiements

L'écran d'une campagne trie les créances par nom de famille, pour que
celles d'un même foyer se suivent. Le filtre par défaut, « À traiter »,
montre les impayées, les partielles, et les payées qui portent un
trop-perçu non réglé — celles-là appellent encore un geste.

**L'export reprend exactement les créances affichées**, et le bouton
porte leur nombre : changez de filtre avant d'exporter si ce n'est pas
ce que vous voulez.

Rien ne se coche à la main : un statut vient des relevés bancaires
importés. Abandonner une créance — une dispense, une erreur de facturation — la
solde sans qu'aucun paiement n'entre en caisse.

## Les étiquettes à découper

Le bouton « Étiquettes » produit une feuille A4 de 27 étiquettes à
découper, une par créance qui doit encore quelque chose — voir
« Distribuer des étiquettes de paiement ».

## Note interne

Chaque créance peut porter une note, visible des seuls trésoriers et
**jamais** de la famille. Elle apparaît dans l'export, jamais dans un
rappel.

## Clôturer

Une campagne clôturée cesse de réclamer : plus de brouillon de rappel,
plus de notification aux familles, plus d'étiquettes, et ses créances
impayées disparaissent de la page d'accueil et de la page des membres,
code QR compris.

Elle reste consultable. Un paiement qui arrive encore est rattaché à sa
créance, et la note comme l'abandon restent possibles. La rouvrir rétablit
tout.
