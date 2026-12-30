---
id: locations-parcours
title: Le parcours d'une réservation
summary: Le tableau de bord d'une réservation nomme ce qui la retient et propose l'action suivante ; une étape faite hors du site, comme un acompte en liquide, se coche à la main.
category: Espace membres
role_min: identified
audience: rental.asset_manager
question: Location : comment savoir ce qu'il me reste à faire sur une réservation ?
question: Comment marquer une étape faite en dehors du site ?
question: Pourquoi le bouton proposé n'est-il jamais « Refuser la demande » ?
paths: /mes-locations/*/reservations/*
related: locations-reservation, locations-modifications, locations-signatures, gerer-les-locations, locations-documents
---

Le haut du tableau de bord d'une réservation répond à deux questions :
où en est-elle, et que faut-il faire.

## Prochaine action

Une phrase nomme ce qui retient la réservation : une modification en
cours d'abord — son contrat de remplacement à envoyer, la copie signée
attendue ou à contresigner —, puis une question qui attend la réponse du
locataire, puis l'étape suivante. Un retard du locataire et des dates
qui ne sont plus bloquées s'ajoutent sur une ligne à part.

Dessous, **un seul bouton** quand c'est à l'unité d'agir : l'action qui
fait avancer la réservation ; aucun quand on attend le locataire. Refuser ou annuler n'est jamais l'action proposée :
ce sont des décisions réelles, rangées derrière « Autres décisions ».
Confirmée, elle ne s'annule plus une fois l'état des lieux d'entrée signé,
un décompte validé ou le départ passé.

**Votre réponse à une demande, c'est le contrat.** Générez-le depuis son
étape, relisez le PDF, puis envoyez-le : l'envoi passe la réservation à
« Contrat envoyé » et garde les dates bloquées au moins 15 jours, le
temps qu'il soit signé. Le locataire signe et renvoie une copie — ses
dates sont alors « Dates bloquées fermement » —, l'unité contresigne. On
ne confirme qu'au bout de l'accord, quand tout ce qui précède
« Réservation confirmée » est fait ; d'ici là, la ligne dit ce qui
manque. Confirmer reste votre décision : ni la copie ni la contresignature
ne confirment d'elles-mêmes.

## Cycle de vie

Cinq phases : la demande, l'accord, avant le séjour, le séjour, après le
séjour. Avant la confirmation, les phases qui suivent l'accord restent
visibles, sans bouton ni case active.

Chaque étape dit **comment elle se coche** :

- **se dérive du site** — d'elle-même, d'après ce qui s'est passé ici,
  comme un paiement pointé dans les Finances ;
- **à faire ici** — un bouton mène à ce qu'il faut faire ;
- **en attente du locataire** — elle se cochera quand il aura répondu.

## Cocher une étape à la main

Toute étape à faire se coche en touchant **son rond numéroté** — un
contrat signé sur papier, un acompte payé en liquide. Une confirmation
rappelle que le site ne la vérifiera plus. La coche compte comme celle
du site : étape suivante, « À traiter », rappels. **Une étape de paiement
cochée compte ce qui lui manquait comme reçu** : le locataire ne le paie
plus, et sa facture le montre « hors virement ». La ligne dit qui l'a
cochée et quand ; le même rond la rouvre, montant compris. Une étape que
le site a vérifiée lui-même ne se rouvre pas.
Les deux états des lieux ne se cochent jamais : ils se signent avec le
locataire, et une fois signés ne se rouvrent plus.

Les ronds « Réservation confirmée » et « Location clôturée » lancent la
transition. Ceux de « Demande reçue » et de « Dates
bloquées » ne font rien. Cocher « Contrat envoyé » passe la réservation
à « Contrat envoyé » ; le rouvrir la remet à « Demande reçue ».
