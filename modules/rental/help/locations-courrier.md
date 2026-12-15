---
id: locations-courrier
title: Le courrier des locations
summary: Les e-mails du locataire, et ceux qu'on lui écrit depuis une boîte de l'unité ouverte aux Locations, se rangent d'eux-mêmes sur la page « Courrier » de sa réservation.
category: Espace membres
role_min: identified
audience: rental.asset_manager
discovery: 3
question: Où voir les e-mails d'un locataire sur sa réservation ?
question: Pourquoi un e-mail du locataire n'apparaît-il pas sur sa réservation ?
question: Que devient un message quand je le détache d'une réservation ?
question: Pourquoi voit-on les e-mails que nous avons écrits au locataire ?
paths: /mes-locations/*/reservations/*, /mes-locations/*/reservations/*/courrier
related: gerer-les-locations, locations-adresses, courrier-entrant, courrier-reponse, courrier-unite
---

Chaque réservation a une page « Courrier ». Elle montre le courrier de
**cette** réservation, du plus récent au plus ancien, et rien d'autre :
les e-mails du locataire, marqués « Reçu », et ceux qui lui ont été
envoyés, marqués « Envoyé » : ceux du site, et ceux qu'un membre de
l'unité lui a écrits depuis une boîte de l'unité ouverte aux Locations.
« Lire le message » ouvre un message en entier.

Un e-mail du site qui n'a pas pu partir est marqué « Non envoyé » :
« Renvoyer » le fait repartir tel quel, avec le lien de suivi actuel de
la réservation. Une fois parti, il n'est plus marqué.

Les e-mails arrivent depuis les boîtes de l'unité ouvertes aux Locations.
Si aucune ne l'est, la page le dit : un superadministrateur peut
ajouter le courrier général de l'unité, ou une adresse réservée aux
Locations, depuis *Configuration > Courrier entrant*.
Un e-mail écrit depuis une adresse personnelle n'apparaît pas ici.

## Ce que le site reconnaît tout seul

Une réponse à un e-mail du site est reconnue grâce à l'adresse de
réponse signée qu'il porte. Un message du locataire qui cite la
référence de sa réservation y est rattaché, de même que la suite d'une
conversation déjà rattachée. Citée depuis une adresse inconnue de la
réservation, la référence ne suffit pas : l'IA ou le Chef d'Unité tranche.

L'adresse du locataire, seule, ne suffit que sur une **adresse réservée
aux Locations**, pour un message daté de la demande à 60 jours après le
départ. Sur le **courrier général de l'unité**, elle ne rattache rien :
elle dit qui écrit, pas de quoi. Un nouveau message du locataire y attend
que le Chef d'Unité le rattache à la main ; la suite de la conversation
suit alors d'elle-même.

Un e-mail écrit au locataire depuis une boîte de l'unité se reconnaît de
la même façon, d'après ses destinataires — par la seule adresse, sur une
adresse réservée aux Locations uniquement : il apparaît « À : » suivi de
l'adresse. Un e-mail du site n'y apparaît jamais deux fois, même si la
boîte en garde une copie dans ses envoyés.

Quand le site hésite, l'IA tranche dans l'heure si elle est configurée,
en le signalant ; sinon le message n'apparaît sur aucune réservation.

## Être prévenu

Un message rattaché à une réservation vous est signalé par la
notification « Nouveau message du locataire ». L'onglet Courrier affiche
alors entre parenthèses le nombre de messages à lire, et la vue d'ensemble
du bien liste la réservation sous « Nouveaux messages ». Ce compte est le vôtre : il retombe quand vous
ouvrez la page Courrier, pas quand un autre gestionnaire l'ouvre.

## Détacher

« Détacher » répond à « Ce message ne concerne pas cette réservation ? ».
Le message quitte la page, avec ses pièces jointes encore « Non classé »,
et le site ne le rattachera plus jamais tout seul à cette réservation.
Il peut encore l'être à une autre. Un document déjà reclassé, un contrat
signé par exemple, reste sur la réservation.
