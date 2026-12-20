---
id: covoiturage-lieu
title: Le lieu du covoiturage et celui des évènements
summary: Le formulaire signale quand le lieu du covoiturage n'est pas celui de ses évènements, et peut reporter la correction dans le calendrier.
category: Espace animateurs
role_min: chief
question: Pourquoi le formulaire dit-il que le lieu n'est pas celui de l'évènement ?
question: Comment corriger le lieu d'un évènement depuis le covoiturage ?
question: Pourquoi ne puis-je pas mettre à jour les évènements associés ?
paths: /covoiturage/organiser/nouveau, /covoiturage/organiser/*/modifier
related: covoiturage-organiser, calendrier-lieu-carte
---

Un covoiturage a **une destination**. Le formulaire la compare à celle de
chaque évènement retenu, à l'ouverture et à chaque changement des
évènements, de l'adresse ou du point.

## Ce qui est comparé

L'adresse du covoiturage reprend le lieu des évènements, et **le point
qu'ils ont déjà** sur la carte : il n'est pas recherché une seconde fois.
Un point placé à la main dans le calendrier reste « Placé à la main ».

Un avertissement jaune nomme les évènements dont le lieu diffère : un
autre texte, aucune localisation, ou — si le covoiturage a un point —
pas de point ou un point à plus de **100 m**. Les majuscules, les accents
et les espaces ne comptent pas.

Si les évènements n'indiquent pas tous le même lieu entre eux, la case
« J'ai vérifié : c'est bien la même destination. » reste demandée, comme
avant.

## Mettre à jour les évènements

Dans le même avertissement, une seconde case, **décochée** par défaut :
« Mettre à jour la localisation des évènements associés avec celle du
covoiturage. » Cochée, l'enregistrement remplace le texte et le point
des évènements qui diffèrent, et rien d'autre. Si le covoiturage n'a pas
de point, celui des évènements est retiré, puis recherché depuis la
nouvelle adresse : la phrase sous la case le dit. Les familles reçoivent
« Activité modifiée » comme pour toute modification du lieu.

Changez d'évènements ou de destination, et la case se décoche : vous
confirmez ce que vous voyez.

Décochée, les évènements ne changent pas.

## Les droits du calendrier

Organiser un covoiturage ne donne aucun droit sur le calendrier : il
faut pouvoir modifier **chacun** de ces évènements dans le calendrier. Sinon,
la case est grisée et le formulaire nomme l'évènement en cause ; le
covoiturage s'enregistre normalement sans elle.

Tout ou rien : si un évènement ne peut pas être modifié, ni lui, ni les
autres, ni le covoiturage ne sont enregistrés.
