---
id: verification-facture
title: Lire le rapport de vérification d'une facture
summary: Le rapport compare la facture à Desk le jour de son émission et nomme les écarts : membre facturé mais parti, absent de la facture, mauvaise catégorie, réduction oubliée.
category: Espace chefs d'U
role_min: admin
discovery: 3
question: La facture de la fédération est-elle juste ?
question: Pour qui la fédération nous facture-t-elle à tort ?
paths: /admin/fees/factures/*
related: factures-federation, justesse-des-tarifs, cotisations
---

Le rapport utilise la **photographie Desk** la plus proche avant l'émission,
ou la première après si nécessaire. L'écart de dates est affiché.

## État de la vérification

**Conforme** exige des contrôles complets sans écart ; **Vérifiée avec écarts**
indique une vérification complète avec différences.
**Vérification partielle** signifie qu'un contrôle reste possible ou qu'un
écart certain est établi. **Non vérifiable** signifie qu'aucun contrôle
n'est possible et qu'aucun écart certain n'est établi.
Zéro écart ne prouve pas une conformité.

Les compteurs distinguent les lignes en écart et les constats nominatifs.
Une même situation peut figurer dans les deux onglets.

## Lignes reconstituées : combien et à quel prix ?

Les quantités utilisent les tarifs Desk figés : Normale, Couple, Familiale
et IAmA. Invités est prioritaire pour une personne absente l'année précédente
dont la première fonction commence pendant la période configurée.
Les ménages actuels ne sont pas recalculés.

Le prix est contrôlé **séparément**, avec le barème confirmé pour la saison
exacte de la facture. Zéro est un prix connu ; une valeur absente reste
inconnue. Les prix facturés ne sont jamais modifiés.

Un prix reste vérifiable sans photographie, sans section ou avec une
quantité négative. Les réductions restent hors de ce barème.

Une quantité négative, un tarif réparti, une référence ou une donnée
inconnue peut empêcher le décompte. Une ligne positive sans section ou tarif
certain limite aussi les cohortes compatibles, sans bloquer les autres
cohortes ni les prix connus. Les raisons figurent dans **Limites de vérification**.
Les lignes dont tous les contrôles applicables concordent sont repliées,
mais restent consultables.

## Écarts nominatifs : qui ?

**Facturé mais parti** est informatif : vérifiez Desk, qui contenait encore
la personne.

**Membre absent de la facture** nécessite une liste nominative non ambiguë
couvrant sa section et son tarif. Un résumé, une personne non reconnue ou
un crédit peut empêcher cette conclusion. Une ligne positive sans identités
complètes peut cacher une personne sous un mauvais tarif ou une mauvaise
section : aucune absence nominative de même nature n'est alors déduite.
Les contrôles de quantité et de prix restent disponibles selon leurs limites.

**Section différente** est sans incidence financière.

**Catégorie différente** signale un tarif impossible. Si plusieurs tarifs
restent possibles, l'attendu et l'incidence restent inconnus. Sinon,
l'incidence utilise uniquement un prix non ambigu de cette facture.

**Réduction breveté non appliquée** nécessite une réduction nominative
comparable dans la section. Une formation non reconnue reste inconnue.

Les personnes non reconnues sont comptées sans nom dans le rapport.
Une ligne sans noms limite la vérification nominative.

L'export reprend lignes, écarts nominatifs et limites sur trois feuilles.
Les incidences ne s'additionnent pas : elles peuvent décrire le même écart.
