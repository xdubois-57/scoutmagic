---
id: config-calendrier
title: Configurer le calendrier
summary: Réservez un calendrier aux animateurs ou aux chefs d'unité, choisissez qui y encode, et préremplissez le titre, les heures et le lieu des nouvelles activités.
category: Configuration
role_min: superadmin
question: Comment créer un calendrier réservé aux animateurs ?
question: Qui a le droit de modifier un calendrier ?
question: Comment vider un calendrier sans le supprimer ?
paths: /config/calendar
related: calendrier, calendrier-animateurs
---

Cette page règle le calendrier d'ensemble : qui voit et qui modifie
quels calendriers, les valeurs préremplies à la création d'un
évènement, les liens d'abonnement et les rappels.

## Les calendriers, qui les voit et qui les modifie

Chaque section a son calendrier, créé automatiquement ; vous pouvez y
ajouter des calendriers supplémentaires — « Animateurs » existe
d'office. Chacun porte deux réglages : l'un pour la lecture, l'autre
pour l'écriture.

« Vu par » dit qui consulte le calendrier : **tous** (y compris les
familles et les visiteurs), **les animateurs** (l'encadrement) ou,
pour un calendrier supplémentaire ou celui du Staff d'U, **les chefs
d'unité**. Un autre calendrier de section ne peut pas leur être
réservé : ses animateurs voient ses évènements dans les présences. Les calendriers
des sections d'animés naissent vus par tous ; ceux du Staff d'U et des
branches aînées, réservés à l'encadrement.

« Modifié par » dit qui y encode des activités : **ses animateurs**,
le réglage d'origine, ou **les chefs d'unité**. Sur un calendrier de
section, « ses animateurs » signifie les animateurs de cette
section-là et personne d'autre ; les chefs d'unité encodent partout
dans tous les cas. C'est ce second réglage qui permet un calendrier
que toute l'équipe consulte mais que seule l'équipe d'unité tient à
jour.

On ne peut pas confier la modification à des personnes qui ne voient
pas le calendrier. Restreindre « Vu par » aux chefs d'unité remonte donc
« Modifié par » avec lui ; l'inverse est refusé avec un message.

Les deux **s'enregistrent dès que vous les changez** : pas de bouton
« Enregistrer », un message confirme.

## Vider un calendrier

**Supprimer tous les évènements** efface définitivement les évènements
et leurs présences ; le calendrier et ses liens restent. Refusé tant
qu'un covoiturage à venir y est lié. Un calendrier importé peut ensuite
l'être à nouveau. Locations et gardes restent affichées.

## Les valeurs par défaut

Le titre, les heures et le lieu proposés quand un animateur crée un
évènement se règlent ici — « Réunion », 14:00, 17:45 et « Local »
d'origine.

## Les liens d'agenda

Chaque calendrier supplémentaire a son lien d'abonnement ; le lien
« Unité complète » regroupe tout, calendriers de section compris, et
les membres ont leur lien personnel sur la page publique. Chaque titre y
commence par le nom de la section ou du calendrier, tenu à jour.

> « Vu par » ne vaut que pour les pages du site : ces liens, eux, ne
> demandent aucune connexion et montrent leur contenu à qui les
> possède. Un lien qui a fuité se neutralise avec « Régénérer » — les
> agendas abonnés devront être réabonnés.

## Les rappels

Un seul rappel se règle ici : le **rappel avant un évènement de
plusieurs jours** — un e-mail aux responsables de la section, un
nombre de jours à l'avance (quatorze par défaut). Désactivé d'origine.

Le **rappel de veille** (« votre activité a lieu demain ») part tout
seul à 18 h aux personnes liées à la section, sans rien à régler ici :
chacune choisit s'il lui parvient dans ses préférences de notification.
