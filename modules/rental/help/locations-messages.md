---
id: locations-messages
title: Les messages d'une location
summary: La page « Messages » d'une réservation réunit, dans l'ordre, tout ce qui s'est dit avec le locataire — sa page de suivi, ses e-mails, ceux de l'unité et ceux du site — et c'est là qu'on lui écrit.
category: Espace membres
role_min: identified
audience: rental.asset_manager
discovery: 3
question: Où voir les messages d'un locataire sur sa réservation ?
question: Comment écrire au locataire ?
question: Pourquoi un e-mail du locataire n'apparaît-il pas sur sa réservation ?
question: Pourquoi un e-mail en échec ne peut-il plus être renvoyé ?
paths: /mes-locations/*/reservations/*, /mes-locations/*/reservations/*/messages
related: gerer-les-locations, locations-adresses, courrier-entrant, courrier-reponse, courrier-unite
---

« Messages » est l'onglet qui suit le tableau de bord. Il se lit comme
une conversation, du plus ancien au plus récent, et s'ouvre en bas : le
locataire à gauche, l'unité à droite, avec sous chaque message son auteur
et son canal (page de suivi, e-mail, boîte de l'unité). Les e-mails que le
site envoie tout seul sont des lignes grises ; « Messages seulement » les
masque. Un long message se déplie avec « Lire la suite », et le texte
qu'il cite reste replié. « Non visible par le locataire » signale ce que
sa page de suivi ne montre pas.

Le menu « … » d'un message propose « Voir l'original », ses pièces
jointes, « Marquer comme non lu » et « Détacher ».

## Écrire au locataire

Le champ en bas de la page part par e-mail au locataire et s'affiche
sur sa page de suivi ; « Écrire au locataire », au tableau de bord, y
mène. L'IA, si configurée, rédige un brouillon des précisions qui
manquent encore au dossier : relisez-le. Elle ne redemande jamais ce que
le dossier contient déjà, ni le contrat ou les paiements, que le site
suit lui-même ; s'il ne reste rien à demander, elle le dit et n'écrit
rien.

## Être prévenu

Un message du locataire est signalé par la notification « Nouveau message
du locataire », par un bandeau sur le tableau de bord et par une pastille
sur l'onglet. Ce compte est celui de l'équipe : il retombe dès qu'un
gestionnaire ouvre la page, où « Nouveaux messages » marque où commencent
ceux que personne n'avait encore lus.

## Un e-mail qui n'est pas parti

Il est marqué « échec d'envoi » : « Renvoyer » le fait repartir, avec le
lien de suivi actuel. Un e-mail qui demande ce qui est déjà fait ou n'a
plus lieu d'être — une copie signée déjà reçue, une réservation annulée
depuis — ne se renvoie plus : la raison remplace le bouton.

## D'où viennent les e-mails

Ils arrivent des boîtes de l'unité ouvertes aux Locations. Si aucune ne
l'est, la page le dit : un superadministrateur en ajoute une depuis
*Configuration > Courrier entrant*. Un e-mail écrit depuis une adresse
personnelle n'apparaît pas ici.

Une réponse à un e-mail du site est reconnue grâce à son adresse de
réponse signée ; un message qui poursuit une conversation déjà rattachée,
ou qui cite la référence depuis une adresse connue, aussi ; depuis une
adresse inconnue, l'IA ou le Chef d'Unité tranche. L'adresse du
locataire seule ne suffit que sur une adresse réservée aux Locations ;
sur le courrier général de l'unité, le Chef d'Unité rattache le premier
message à la main. Quand le site hésite, l'IA tranche si elle est
configurée, et le message porte « Rattachement incertain ».

Les « Adresses du locataire », repliées en haut de la page, sont celles
dont le courrier rejoint la conversation.

## Détacher

« Détacher » répond à « Ce message ne concerne pas cette réservation ? ».
Le message quitte la page, avec ses pièces jointes encore « Non classé »,
et ne sera plus jamais rattaché tout seul à cette réservation. Un document
déjà reclassé, un contrat signé par exemple, reste sur la réservation.
