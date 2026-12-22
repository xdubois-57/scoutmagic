---
id: camps-courrier
title: Le courrier des camps
summary: Si le site relève la boîte e-mail de l'unité, les messages des contacts d'un séjour s'y rangent, ou vous sont proposés dans « Courrier des camps ». Un simple mot dans l'objet ne suffit jamais.
category: Espace animateurs
role_min: chief
discovery: 3
question: Comment ranger les e-mails du propriétaire avec le camp concerné ?
question: Pourquoi les e-mails du propriétaire arrivent-ils sur le séjour ?
question: Comment dédier une adresse e-mail aux camps ?
paths: /chefs/camps/courrier
related: camps-courrier-ecran, camps, camps-propositions, config-camps
---

Si votre unité relève ses e-mails depuis ScoutMagic, les messages d'un
séjour peuvent s'y rattacher seuls, selon la boîte où ils arrivent.

## Une boîte partagée

L'adresse ordinaire de l'unité, que d'autres modules lisent aussi. Le
module des camps y est **volontairement très prudent** :

- une réponse dans une conversation déjà rattachée à un séjour y est
  rattachée ;
- le message d'un contact du séjour, écrit dans une période proche du
  séjour, devient une **proposition** que le staff d'unité confirme ou
  écarte.

Rien d'autre : jamais un mot dans l'objet, jamais un nom de lieu. Un
contact ne compte que pour un expéditeur vérifié, et pour le courrier
reçu **après** son ajout. Une adresse de l'unité ne peut pas être celle
d'un contact. Un séjour annulé ne compte jamais.

## Une boîte dédiée

Une adresse dont **tout** le contenu concerne les camps, par exemple
camps@votre-unite.be. Un superadministrateur la déclare dédiée aux camps
dans la configuration du courrier entrant ; à partir de là, aucun autre
module ne la lit, et **tout** son contenu apparaît sur cet écran, rattaché
ou non.

Le message d'un contact y est rattaché à son séjour. Deux séjours du
même contact : les dates annoncées départagent, sinon chacun devient une
proposition.

Sur une boîte dédiée, le site lit aussi **les dates que le message
annonce** — *du 12 au 19 juillet 2026* dans l'objet, le corps ou une
pièce jointe. Un seul séjour couvre exactement ces dates : le message y
est rattaché, avec la mention « Période annoncée dans le message ».
Plusieurs séjours les couvrent : une proposition par séjour, et aucun
choisi.

Expéditeur **non vérifié** : le séjour n'est que **proposé**, et rien
n'est classé ni rempli avant confirmation.

Voir aussi « L'écran du courrier des camps ».

## Créer un camp depuis un message

Un message qui annonce des dates sans ambiguïté peut devenir un séjour.

**Automatiquement**, si la configuration l'autorise : le séjour est créé
« à confirmer » sous un terrain que le site reconnaît déjà, et le message
est classé dessous. Seulement pour un expéditeur vérifié, et au plus
cinq séjours par 24 heures, le suivant étant réessayé plus tard ; sinon
le message attend sur l'écran. **Le nom d'expéditeur ne baptise jamais
un terrain.**

Un terrain inconnu n'est créé que si le module d'intelligence artificielle
est actif : son nom est alors **lu dans le message**, avec la consigne de
ne jamais renvoyer un nom de personne et de ne rien renvoyer en cas
d'hésitation. Sinon, aucun terrain n'est créé et le message vous attend
sur l'écran « Courrier des camps ».

**À la main** : « Créer un camp depuis ce message » ouvre le formulaire
habituel, dates, prix et lieu déjà remplis quand le site a su les lire.
Vous corrigez, vous enregistrez, le message va se ranger sous le séjour.
Le bouton reste là même en mode automatique.

Ce que le site lit dans un message : voir « Les informations lues dans
un message ».
