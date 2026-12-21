---
id: attestations-verifier
title: Vérifier un lot avant de le distribuer
summary: Relire l'appariement, trancher les homonymes et décider ce qui part.
category: Espace chefs d'U
role_min: admin
discovery: off
question: Comment vérifier un lot d'attestations avant de l'envoyer ?
question: Deux membres portent le même nom, laquelle est la bonne ?
paths: /admin/attestations/*
related: attestations, attestations-distribuer
---

Après le découpage, le site vous montre une ligne par attestation : le nom
lu dans le PDF, et le membre auquel il correspond. C'est le moment de
vérifier. Ensuite, plus rien ne rapproche les deux : le document s'appelle
« Attestation fiscale 2025 » sur la page de son membre, et rien n'y indique
quel nom est imprimé à l'intérieur.

L'appariement se fait sur le nom, la seule information que le document
porte, et couvre toutes les années scoutes : une attestation fiscale
concerne souvent quelqu'un qui a quitté l'unité entre-temps.

## Contrôler le découpage

Chaque ligne porte un bouton **PDF** : il télécharge l'attestation telle
qu'elle a été découpée pour cette ligne, avec ses pages à elle — ni le
fichier déposé, ni celle d'une autre ligne. C'est la façon de vérifier un
découpage décalé : le nom lu peut être juste et les pages appartenir au
voisin.

Ce bouton ne change rien au lot. Chaque ouverture d'une attestation
rattachée à un membre est consignée au journal.

Une attestation dont la longueur diffère de la plus fréquente (la plus
courte en cas d'égalité) est signalée : ouvrez son PDF.

## Les lignes à traiter

**Homonymie** : plusieurs membres portent ce nom. Le site ne choisit
jamais à votre place — choisissez le bon membre dans la liste, puis
« Rattacher ». Le compteur « à traiter » retombe à zéro quand tout est décidé.

**Plusieurs noms** : les pages citent plusieurs membres, le découpage est
peut-être décalé. Jamais cochée d'avance : ouvrez le PDF. Si toutes ses pages
concernent le même membre, choisissez-le puis « Rattacher » ; sinon
ne la rattachez pas (elle ne sera pas distribuée) et redéposez un fichier aux attestations séparées.

**Non apparié** : aucun membre de ce nom. Sans membre, il n'y a ni page où
déposer le document, ni destinataire.

Ces lignes restent affichées quel que soit le filtre.

## Choisir ce qui part

Chaque ligne est cochée d'avance : tout est distribué sauf décision
contraire. Le filtre par fonction sert à traiter un groupe d'un geste —
afficher les animateurs, tout décocher — et la commande d'ensemble
n'agit que sur les lignes affichées, ce que son libellé rappelle en
donnant leur nombre.

Deux compteurs, deux questions différentes. Celui qui compte les lignes
« affichées » parle du filtre. **Celui qui les compte « à distribuer »
décide** de ce que le lot contiendra.

Un membre qui a déjà reçu une attestation de la même catégorie pour la
même année est signalé sous sa ligne, avec la date. C'est un
avertissement, pas un blocage : le second document peut être une correction
légitime.

> Les lignes non cochées sont supprimées à la publication, y compris celles
> qui n'ont pas de membre. Le lot conserve leur nombre, pas leur contenu,
> et le fichier d'origine n'existe plus : pour les récupérer, il faut
> redéposer un fichier.

Une fois tout tranché, « Publier » dépose les attestations sur les pages des
membres. La suite — prévenir les familles, suivre les envois — est décrite
dans **Distribuer un lot d'attestations**.
