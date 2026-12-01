---
id: attestations-distribuer
title: Distribuer un lot d'attestations
summary: Publier sur les pages des membres, prévenir les familles, lire les compteurs d'envoi.
category: Espace chefs d'U
role_min: admin
discovery: 3
question: Comment envoyer les attestations fiscales aux familles ?
question: Comment savoir si une famille a bien reçu son attestation ?
paths: /admin/attestations/*
related: attestations, attestations-verifier, attestations-couverture, attestations-envoi-interrompu
---

Publier et prévenir sont deux gestes, et c'est voulu.

## Publier

« Publier » dépose chaque attestation conservée sur la page de son membre.
À partir de là, le lot est verrouillé : vous ne pouvez plus rien y changer.
Pour répondre à une famille, vous pouvez ouvrir son attestation depuis sa
fiche, ou depuis le lot lui-même avec le bouton **PDF** de sa ligne — une
par une, et chaque ouverture est consignée au journal. Aucune famille ne
voit celle d'une autre, et un animateur de section n'en voit aucune.

Les lignes non cochées sont supprimées à ce moment-là, y compris celles qui
n'ont pas de membre. Le lot conserve leur nombre, pas leur contenu.

## Prévenir les familles

Tant que personne n'a appuyé, l'écran affiche « Familles non prévenues ».
Une attestation sert au moment où la famille en a besoin : sans
avertissement, elle la réclamera des mois plus tard, par e-mail.

Chaque famille reçoit son document en pièce jointe. C'est ce qui atteint
aussi celles qui ont quitté l'unité et n'ont plus accès au site. Les
messages partent par petits groupes ; rechargez la page pour suivre.

L'objet et le message nomment l'animé concerné, après le nom du lot
(Attestation fiscale 2025 — Emma Dupont) : une famille de trois enfants
reçoit trois messages qu'elle distingue sans ouvrir les pièces jointes.
Un renvoi depuis la fiche du membre est rédigé de la même façon.

Une notification accompagne l'envoi — une seule par compte, jamais une par
enfant.

> Le bouton disparaît dès que l'envoi est lancé : un envoi ne se rattrape
> pas, et deux exemplaires du même document valent moins qu'un.

Si l'écran affiche « Envoi interrompu », voyez la rubrique sur la reprise
d'un envoi interrompu.

## Reprendre un lot

Si un découpage s'est révélé décalé — chaque famille a reçu l'attestation
d'une autre — **reprenez le lot en entier**. Les documents déposés sur les
pages des membres sont retirés, les attestations découpées supprimées, et
vous revenez au dépôt d'un nouveau fichier. Un membre qui détient aussi une
attestation d'un autre lot la conserve.

Ce que la reprise ne défait pas, c'est l'e-mail : les attestations déjà
envoyées sont dans des boîtes mail, et rien ne les rattrape. Prévenez les
familles concernées vous-même.

Un lot encore en brouillon s'abandonne de la même façon, depuis le même
endroit.

## Les compteurs d'envoi

**Envoyée** : le message est parti vers au moins une des adresses actuelles du
membre. Ces adresses sont celle que Desk donne sur la fiche la plus récente
du membre, et chaque adresse supplémentaire confirmée sur sa page. Chacune
reçoit son propre message, sans voir les autres.

**Aucune adresse connue** : le membre n'a aucune adresse actuelle. Rien n'est
parti par e-mail. C'est aussi le cas quand Desk a retiré l'adresse de la fiche
la plus récente sans en mettre une autre : l'ancienne adresse ne reçoit plus
rien. Une famille qui a quitté l'unité garde l'adresse de sa dernière fiche.

**Envoi refusé** : l'adresse existe mais n'a pas fonctionné cette fois. Le
site ne réessaie pas — un échec ne permet pas de savoir si le message est
parti ou non, et une attestation reçue deux fois est pire qu'une attestation
reçue une fois.

Dans ces deux derniers cas, l'attestation est bien déposée sur la page du
membre : une famille qui a un accès au site l'y trouve. Corrigez l'adresse
dans Desk pour les prochains envois.
