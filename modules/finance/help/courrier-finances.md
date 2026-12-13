---
id: courrier-finances
title: Un reçu reçu par e-mail
summary: Si les Finances lisent une boîte e-mail de l'unité, la facture ou la photo jointe devient un reçu, rangé ou proposé sur le bon compte d'après l'IBAN cité ou l'animateur qui l'envoie.
category: Espace animateurs
role_min: intendant
discovery: 3
question: Comment envoyer un ticket de caisse par e-mail aux Finances ?
question: Une facture est arrivée par e-mail, comment la classer ?
question: Pourquoi une pièce jointe n'est-elle pas classée toute seule ?
question: Pourquoi un reçu reçu par e-mail n'est-il pas associé à son paiement ?
paths: /finance/receipts
related: recus, courrier-entrant, courrier-unite
---

Si le module Finances a été autorisé à lire une boîte, une pièce jointe
qui arrive peut devenir un reçu — s'il s'agit d'un PDF ou d'une image. Un
tableur n'est pas un reçu, et un message sans pièce jointe ne donne rien.

Ensuite, trois règles, dans cet ordre.

## 1. L'IBAN d'un de vos comptes est cité dans le message

Sur une boîte **dédiée** aux finances, ou si l'expéditeur anime la section
à laquelle ce compte appartient, le reçu est enregistré sur ce compte sans
confirmation : deux indices indépendants disent la même chose.
« Changer de compte » corrige une erreur en un clic.

Sinon le site vous **propose** ce compte, en tête de la page Reçus, dans
« Courrier à trier ». « Rattacher » enregistre la pièce jointe comme reçu
de ce compte, en votre nom ; « Écarter » est définitif.

S'il cite deux de vos comptes, il ne propose rien : c'est presque
toujours un virement interne.

Une même facture transmise deux fois ne fait qu'un reçu.

## 2. L'expéditeur anime un seul staff

Un animateur envoie la photo d'un ticket à la trésorerie. Le site
reconnaît son adresse — du Desk ou secondaire confirmée —, voit qu'il
anime **un seul** staff, et classe le reçu sur le compte de ce staff,
sans confirmation. L'intendant compte comme un animateur, et c'est le
staff de l'année où le message est **reçu** qui compte, pas la date
qu'il affiche.

S'il anime deux staffs, ou si son staff n'a pas exactement un compte
**actif**, le site ne choisit pas et passe à la règle suivante.

Sur un message **transféré**, le site regarde d'abord qui l'a transféré,
puis, à défaut, l'expéditeur d'origine cité dans le corps.

## 3. Rien ne le place

Sur une boîte **dédiée** aux finances, le reçu est quand même conservé,
sans compte, dans « Compte inconnu » sur la page Reçus, où la trésorerie
le trie.

Sur l'adresse **générale** de l'unité, le site lit le document lui-même :
le texte d'un PDF sur le site, une photo ou un scan par l'IA si elle
est activée, une fois par message au plus. Ce qui ressemble à un reçu — « Total », « TVA », un
montant — rejoint « Compte inconnu ». Le message, lui, n'est pas
rattaché : il reste visible du seul staff d'unité.

## L'associer à son paiement

Le site associe seul un reçu reçu par e-mail au mouvement bancaire
correspondant si l'expéditeur réel est **vérifié** et fait partie du
staff de l'année — animateur, intendant, staff d'unité ou trésorier.
L'expéditeur d'origine d'un message transféré ne compte jamais.

Sinon, le mouvement trouvé vous est **proposé** dans « Courrier à
trier » : « Confirmer » associe le reçu et le range sur le compte du
mouvement ; « Refuser » ne le propose plus pour ce mouvement.

## Détacher le message ne supprime pas le reçu

Retirer le message du compte est une décision sur le courrier, pas sur la
comptabilité : le reçu reste, et se retire depuis l'écran des reçus.
