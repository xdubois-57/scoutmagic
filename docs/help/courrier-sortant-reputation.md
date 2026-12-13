---
id: courrier-sortant-reputation
title: Quand les e-mails du site arrivent en indésirables
summary: Pourquoi l'envoi par l'hébergement pèse sur la délivrabilité, quel relais choisir, et comment suivre la réputation du domaine.
category: Configuration
role_min: superadmin
discovery: off
question: Pourquoi nos e-mails arrivent-ils en spam alors que SPF, DKIM et DMARC passent ?
question: Faut-il un service d'envoi dédié pour nos publipostages ?
question: Comment suivre la réputation de notre domaine chez Gmail ?
related: courrier-sortant, courrier-sortant-sonde, courrier-sortant-authentification
---

Un message authentifié peut quand même finir en indésirables. SPF,
DKIM et DMARC prouvent qu'il vient bien de votre domaine ; ils ne disent
pas si ce domaine et le serveur qui l'envoie ont bonne réputation.

## L'envoi local de l'hébergement

Sans relais, le site confie ses messages au programme d'envoi de
l'hébergement (la fonction `mail()` du serveur). Sur un hébergement
mutualisé, deux choses vous échappent alors :

- **l'adresse IP** est partagée avec d'autres clients : leur courrier
  pèse sur le vôtre ;
- **l'adresse de retour** des rebonds peut être remplacée par le compte
  de l'hébergeur. Les refus partent chez lui, et certains filtres notent
  que l'enveloppe ne correspond pas à l'expéditeur.

C'est pourquoi le tableau de bord du courrier sortant signale l'envoi
local, et pourquoi la page « Authentification » dit, dans ce cas, que
l'adresse de retour est seulement demandée.

## Le relais recommandé

Ajoutez un **relais SMTP authentifié** qui envoie avec votre adresse
d'expédition : celui de votre messagerie suffit pour les messages du
quotidien. Si l'unité envoie des publipostages, un **service d'envoi
dédié** compatible SMTP (Brevo, Mailjet, Postmark, Amazon SES…) tient
mieux la charge et soigne sa réputation. Le site n'en impose aucun.

## Une identité cohérente

Le nom d'expédition et l'étiquette entre crochets au début de chaque
objet doivent désigner la même unité. « Unité du Petit Ry » à côté de
« [25SV] » ressemble à deux expéditeurs : le tableau de bord le signale.

## Suivre la réputation

- **Google Postmaster Tools** (postmaster.google.com) montre, une fois
  votre domaine vérifié, la réputation que Gmail lui donne et la part de
  messages signalés comme spam. Il faut un certain volume d'envois
  avant que des chiffres apparaissent.
- Demandez aux **premiers destinataires** qui trouvent un message en
  indésirables de le signaler comme n'étant pas du spam, avec le bouton
  prévu par leur messagerie, ou de le déplacer dans la boîte de
  réception : c'est le signal qui compte le plus pour un domaine jeune.
- La sonde de délivrabilité dit où un message de test est tombé, avant
  et après un changement.
