---
id: sos-staff
title: Organiser les gardes SOS
summary: Dans le planning du mois, marquez qui est de garde chaque jour : le numéro SOS de l'unité est renvoyé tout seul vers son GSM.
category: Espace chefs d'U
role_min: admin
question: Téléphone d'urgence : qui est de garde ce week-end ?
question: Comment remplir la grille de garde du mois ?
paths: /admin/sos/planning
related: sos-staff-redirection, sos-staff-reglages, sos-staff-garde-non-assuree, config-sos
---

Le numéro SOS de l'unité sonne toujours chez quelqu'un : l'onglet
**Planning** de « Gérer le téléphone d'urgence » décide chez qui, jour par
jour. Le renvoi d'appel se programme tout seul d'après les gardes
attribuées.

Les membres sont identifiés par leur totem suivi du prénom et du nom,
par exemple **Fennec (Jean Dupont)**. Sans totem, le prénom et le nom
suffisent. Deux personnes partageant un totem restent ainsi distinctes,
dans le planning comme dans les réglages du numéro par défaut.

## Sur ordinateur : la grille

La grille du mois croise les jours et les membres du Staff d'Unité.
Cliquez une case pour la faire tourner entre trois états : vide, **de
garde** (coche verte), **indisponible** (croix rouge). Tout
s'enregistre aussitôt. La confirmation dit où arrivent les appels
maintenant et la prochaine bascule ; si le renvoi n'a pas pu suivre, elle
devient un avertissement orange. Si quelqu'un a modifié ce mois depuis
l'ouverture de la page, l'enregistrement est refusé et rien ne change :
rechargez la page. Les
colonnes orange, à gauche, montrent les activités des sections : de
quoi éviter de donner la garde à quelqu'un déjà en week-end.

## Sur téléphone : la liste des jours

Le mois se lit comme une liste : une ligne par jour, avec le nom de la
personne qui reçoit réellement les appels. Un jour sans garde affiche
« Par défaut — » suivi du nom concerné. Si plusieurs personnes sont
marquées de garde le même jour, la ligne le signale : seule la première de
la liste reçoit les appels. Le mois en cours commence à aujourd'hui ; le
lien « Aller à aujourd'hui » y ramène.

Touchez une ligne : la journée s'ouvre **en plein écran**. La date est en
haut, avec un bouton **Fermer** pour revenir au planning ; en dessous,
chaque membre du Staff d'Unité a ses trois boutons **Garde**, **Indispo** et
**Rien**, et la liste défile si elle est longue. Les activités des sections
de la journée sont rappelées en tête.

Vous planifiez ici les gardes de tout le monde, toujours dans l'année
en cours : une année prévisualisée ne change rien ici, un bandeau le
rappelle.

## Une garde « non assurée »

Une personne de garde qui quitte le Staff d'Unité, ou dont Desk n'a plus le
GSM, ne reçoit plus les appels : le planning l'affiche, et le site
prévient. Voir « Une garde SOS non assurée ».

## Les gardes sur le calendrier

Si le module Calendrier est actif, les périodes de garde y apparaissent,
**calculées en direct** : elles suivent chaque enregistrement et ne se
modifient pas depuis le calendrier. D'anciens évènements
« SOS Staff d'U : … » écrits avant ce calcul peuvent subsister en
double ; supprimez-les une fois, ils ne reviendront pas.

Le nom complet apparaît pour une personne identifiée. Les liens de calendrier
partagés conservent le libellé court : le totem, ou le prénom sans totem.

Le raccordement à l'opérateur se fait sur la page de configuration du
module, réservée à l'administration du site.
