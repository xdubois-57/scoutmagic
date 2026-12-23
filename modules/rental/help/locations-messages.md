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
et son canal. Un e-mail montre son sujet, et « Voir » l'ouvre en entier.

Le menu « … » d'un message propose, selon le cas, « Voir l'original »,
ses pièces jointes, « Marquer comme non lu » et « Détacher ».

## Ce que voit le locataire

Un œil barré, près de la date, marque ce que sa page de suivi ne montre
pas : l'e-mail d'une autre personne, par exemple. Le menu « … » en décide
autrement : « Afficher au locataire » ou « Masquer au locataire ». Le
choix vaut pour tous les gestionnaires ; le locataire n'est pas prévenu.
Avant d'afficher, relisez : il lira tout le texte.

## Écrire au locataire

« Écrire au locataire », sous le dernier message ou au tableau de bord,
part par e-mail et s'affiche sur sa page de suivi. L'IA, si configurée,
rédige un brouillon des précisions qui manquent encore au dossier :
relisez-le. Le site écarte ce qu'elle propose sur ce que le dossier
contient déjà, ou sur le contrat et les paiements, qu'il suit lui-même ;
une question mal classée par l'IA peut toutefois passer. S'il ne reste
rien à demander, elle le dit et n'écrit rien.

## Être prévenu

Un message du locataire est signalé par une notification, un bandeau sur
le tableau de bord et une pastille sur l'onglet, jusqu'à ce qu'un
gestionnaire ouvre la page. « Nouveaux messages » y marque où commencent
ceux que personne n'avait lus.

## Un e-mail qui n'est pas parti

Il est marqué « échec d'envoi » : « Renvoyer » le fait repartir, avec le
lien de suivi actuel. Un e-mail devenu sans objet — une copie signée déjà
reçue, une réservation annulée — ne se renvoie plus : la raison remplace
le bouton.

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
