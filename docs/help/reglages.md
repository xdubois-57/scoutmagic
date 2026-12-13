---
id: reglages
title: Modifier les paramètres du site
summary: Configuration > Paramètres règle les adresses de l'unité, les couleurs de l'application installée, les dates de l'import Desk… Le nom de l'unité, lui, se change sur Installation & serveur.
category: Configuration
role_min: superadmin
question: Où change-t-on le nom ou les couleurs du site ?
question: Où trouver le réglage d'une fonction précise du site ?
paths: /config/settings
related: modules, installation-serveur
---

La page Paramètres rassemble les réglages du cœur du site et de chaque
module actif, en sections repliables. Le badge de chaque section
indique combien de réglages elle contient.

## Modifier une valeur

Touchez une ligne : une fenêtre s'ouvre avec la description du réglage
et un champ adapté — case à cocher, liste de choix, couleur, texte.
« Enregistrer » applique la valeur immédiatement, et chaque
modification est consignée au journal avec l'ancienne et la nouvelle
valeur.

Une ligne grisée avec un cadenas est en lecture seule : ce réglage se
gère depuis une page dédiée, ou décrit un état du serveur qui ne se
change pas ici.

## Ce qu'on ne trouve pas ici

Certains paramètres ont volontairement leur propre page, parce qu'un
simple champ ne suffirait pas à en expliquer les conséquences :

- l'identité du site, la base de données, l'e-mail et le logo :
  page « Installation & serveur » ;
- les mises à jour automatiques et les sauvegardes : page
  « Maintenance » ;
- les statistiques d'utilisation : page « Diagnostic » ;
- l'activation des fonctions du site : page « Modules ».

Les valeurs secrètes (mots de passe, clés) n'apparaissent jamais sur
cette page.

## Les adresses de l'unité

- L'**adresse postale de l'unité** est son adresse légale. Les documents
  officiels l'impriment, par exemple comme adresse du bailleur d'une
  location quand aucun autre bailleur n'est configuré.
- L'**adresse des locaux** est l'endroit où l'unité se réunit. Pour un
  terrain sans véritable adresse, décrivez le lieu et ajoutez sa
  latitude et sa longitude, en degrés décimaux (50.8466, 4.3528). Le
  calendrier la propose comme lieu d'un nouvel évènement, sauf si un
  autre lieu par défaut y est configuré.

## D'autres réglages à connaître

- Les deux dates de l'**import Desk**, « Ouverture de l'import pour
  l'année suivante » et « Date d'encodage Desk » : elles décident des
  années importables (voir « Quelle année scoute importer, et quand »),
  et le réglage refuse une paire incohérente en citant les deux valeurs.
- La **plage d'heures calmes par défaut** des notifications : elle
  s'applique à tous les membres qui n'ont pas défini la leur.
- Les **couleurs de l'application installée** : changer la couleur de
  fond régénère automatiquement les icônes de l'application à partir
  du logo de l'unité.

En cas de doute sur un réglage, sa description dit à quoi il sert ; ne
changez que ce que vous comprenez — la plupart des valeurs par défaut
conviennent à toutes les unités.
