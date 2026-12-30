---
id: locations-emails-en-attente
title: Un e-mail au locataire « En attente »
summary: Quand aucun fournisseur d'envoi n'a pu prendre un e-mail au locataire, le site le garde et réessaie ; la réservation dit où il en est.
category: Espace membres
role_min: identified
discovery: off
question: Que veut dire « En attente » sur un e-mail au locataire ?
question: Pourquoi « Renvoyer » n'est-il pas proposé sur un e-mail en attente ?
question: Pourquoi ai-je reçu « E-mail au locataire non parti » ?
paths: /mes-locations/*/reservations/*/messages
related: locations-messages, gerer-les-locations
---

Quand aucun fournisseur d'envoi n'a pu prendre un e-mail au moment de
l'envoi — quota du jour atteint, relais indisponible —, le site le garde et
réessaie de lui-même. Dans l'onglet « Messages » de la réservation, il est
alors marqué « En attente » : « Pas encore parti : le site réessaie
automatiquement. »

## Pas de « Renvoyer » pendant l'attente

Le site détient encore le message : un second envoi en ferait un doublon.
« Renvoyer » n'apparaît qu'en cas d'échec.

## Ce qui se passe ensuite

- **Il part** : il devient un e-mail envoyé, daté du moment où il est
  vraiment parti.
- **Le site y renonce** : il passe en « Échec d'envoi », avec la raison —
  une adresse suspendue après des refus répétés, par exemple — et on peut
  le renvoyer, s'il a encore lieu d'être : une demande déjà satisfaite ou
  une réservation terminée affiche la raison à la place du bouton. Les
  gestionnaires du bien — à défaut, le Staff d'U — reçoivent une
  notification « E-mail au locataire non parti », une fois par envoi
  abandonné, qui mène aux messages de la réservation. Elle ne cite ni
  l'adresse du locataire ni le contenu de l'e-mail.
- **La réservation a été supprimée entre temps** : l'e-mail ne part pas.
