---
id: verification-facture
title: Lire le rapport de vérification d'une facture
summary: Ce que la fédération a compté, ce que Desk contenait le jour de l'émission, et nominativement où les deux divergent.
category: Espace chefs d'U
role_min: admin
discovery: 3
question: La facture de la fédération est-elle juste ?
question: Pour qui la fédération nous facture-t-elle à tort ?
paths: /admin/fees/factures/*
related: factures-federation, justesse-des-tarifs, cotisations
---

Le rapport compare la facture à la **photographie Desk** la plus proche
avant son émission, ou à la première après si nécessaire. L'écart de dates
est affiché ; la situation actuelle ne remplace jamais cette photographie.

## État de la vérification

**Conforme** signifie que tous les contrôles applicables sont déterminables
et sans écart. **Vérifiée avec écarts** indique une vérification complète
avec des différences. **Vérification partielle** signifie que certains
contrôles restent possibles ou qu'un écart nominatif est établi ;
**Non vérifiable** signifie qu'aucun contrôle n'est possible et qu'aucun
écart certain n'est établi.
Les écarts constatés restent visibles même lorsque la vérification est
partielle. Zéro écart ne prouve pas une conformité.

## Lignes reconstituées : combien et à quel prix ?

La quantité attendue utilise les tarifs Desk figés : Normale, Couple,
Familiale et IAmA. Le tarif Invités est prioritaire pour une personne
absente l'année précédente dont la première fonction commence pendant
la période configurée. Une date ou une présence inconnue peut empêcher
ce contrôle. Le site ne recalcule pas les ménages actuels.

Le prix unitaire est contrôlé **séparément**, avec le barème confirmé pour
l'année scoute de la facture. Un montant nul connu reste un prix ; une
valeur absente reste inconnue. Le barème actuel ne permet pas de vérifier
le prix d'une autre saison. Les prix facturés ne sont jamais modifiés.

Un prix peut être vérifié même sans photographie, sans section ou sur
une quantité négative. Une réduction reste hors du barème des cinq
cotisations. Une référence inconnue ne donne aucun faux verdict.

Une quantité négative, un tarif réparti sur plusieurs lignes ou une
donnée pertinente inconnue peut empêcher le décompte. Les raisons sont
indiquées dans le tableau et dans **Limites de vérification**.
Une ligne positive dont la section ou le tarif est inconnu peut aussi
empêcher le décompte d'une autre ligne de portée compatible, sans bloquer
le contrôle indépendant de son prix ni les autres cohortes.
Seules les lignes dont tous les contrôles applicables concordent sont
repliées et comptées ; elles restent consultables.

## Écarts nominatifs : qui ?

**Facturé mais parti** est une information : vérifiez l'encodage Desk,
qui contenait encore la personne. Ce n'est pas une erreur de facture.

**Membre absent de la facture** ne concerne qu'une section et un tarif
effectivement couverts par une liste nominative non ambiguë. Une facture
Invités seule n'oublie pas les autres membres. Un récapitulatif, une
personne non reconnue ou un crédit peut empêcher cette conclusion.

**Section différente** n'a aucune incidence sur le montant.

**Catégorie différente** signale un tarif facturé impossible pour cette
personne, même si plusieurs tarifs restent possibles. Dans ce cas, le
tarif attendu et l'incidence restent inconnus. Une incidence déterminable
utilise uniquement un prix non ambigu de cette facture, jamais un barème
d'une autre saison.

**Réduction breveté non appliquée** nécessite une réduction nominative
comparable dans la section. Un niveau de formation non reconnu reste
inconnu ; il ne prouve pas une absence de brevet.

Les noms non reconnus sont comptés mais pas conservés. Une ligne sans
noms limite la vérification nominative, même si sa quantité concorde.

L'export reprend les lignes, les écarts nominatifs et les limites sur
trois feuilles. Les incidences ne s'additionnent pas : plusieurs constats
peuvent décrire le même écart.
