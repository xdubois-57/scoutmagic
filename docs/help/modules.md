---
id: modules
title: Activer et désactiver les modules
summary: La page Modules allume ou éteint les fonctions optionnelles : calendrier, photos, finances… Désactiver un module ne supprime rien : données et réglages reviennent à la réactivation.
category: Configuration
role_min: superadmin
question: Comment activer une nouvelle fonction du site ?
question: Que se passe-t-il si je désactive un module ?
question: Pourquoi un module refuse-t-il de se désactiver ?
question: Où trouver un module dans la liste ?
paths: /config/modules
related: reglages
---

Les modules sont les fonctions optionnelles du site : calendrier,
photos, discussions, finances, inscriptions... La page Modules les
liste avec leur version, leur description et un interrupteur.

## Trouver un module

Les modules sont groupés par thème — Communication, Activités, Membres
et effectifs, Argent, Services de l'unité, Le site, Technique — et
classés par ordre alphabétique dans chaque groupe. Les trois boutons en
haut réduisent la liste aux modules actifs ou inactifs ; un thème dont
plus rien n'est affiché disparaît de l'écran.

## Activer

Basculer l'interrupteur prépare la base de données du module, met en
place ses réglages par défaut, puis fait apparaître ses pages dans les
menus — la page se recharge pour en tenir compte. Certains modules en
nécessitent d'autres : la ligne l'indique (« Nécessite : ... ») et
l'interrupteur reste bloqué tant que le module requis n'est pas actif.

## Désactiver

Désactiver un module retire ses pages des menus et rend ses adresses
introuvables — mais **ne supprime rien** : données et réglages sont
conservés, et tout revient à la réactivation. Un module dont un autre
dépend refuse de se désactiver tant que ce dernier est actif ; le
message vous dit lequel désactiver d'abord.

## Les badges d'état

- **Actif / Inactif** : l'état de l'interrupteur.
- **Erreur** : le module est mal formé — son détail s'affiche au
  survol du badge. Il ne peut pas être activé en l'état.
- **Manquant** : le module était installé mais ses fichiers ont
  disparu du serveur, généralement après une mise à jour ou une
  manipulation de fichiers. Ses données restent en base.

Certains modules n'apparaissent que sur des installations
particulières (outils de test, tableau de bord support) : leur absence
de la liste sur votre site est normale.
