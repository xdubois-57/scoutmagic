---
id: config-rgpd-registre
title: Le registre des activités de traitement
summary: Ce que le site inscrit lui-même au registre RGPD, ce que l'unité y ajoute, et les exports Excel et PDF.
category: Configuration
role_min: superadmin
discovery: off
question: Où trouver le registre des traitements RGPD de l'unité ?
question: Comment ajouter au registre un fichier papier ou un dossier partagé ?
question: Comment exporter le registre RGPD en Excel ou en PDF ?
paths: /config/rgpd/registre
related: config-rgpd, config-rgpd-revue, donnees-personnelles
---

Le RGPD demande à l'unité de tenir un registre de ce qu'elle fait de
données personnelles. Configuration › RGPD › Registre le tient pour
vous. Il est réservé aux superadministrateurs et n'est pas publié : la
page publique « Protection des données » reste la politique.

## Ce que le site inscrit lui-même

Pour le cœur du site et chaque module actif, le registre montre les
traitements que le site déclare : finalité, personnes concernées,
données, source, base légale, destinataires et durée de conservation en
vigueur, avec un lien vers la documentation détaillée. Un module activé
ou désactivé y entre ou en sort de lui-même. Le responsable, l'adresse
de contact et le délégué sont ceux de la politique ; les prestataires,
ceux que la configuration engage réellement. Le registre lui-même y
figure, parmi les traitements du cœur du site.

Ces descriptions ne se modifient pas : elles disent ce que le logiciel
fait. Si l'unité fait plus — une copie papier, un autre destinataire,
une précision sur la conservation —, « Compléter » sous le traitement
l'ajoute, et « Enregistrer le complément » l'inscrit. Videz tous les
champs pour retirer un complément.

## Ce que l'unité fait en dehors du site

Un dossier partagé, un classeur de fiches médicales au local, un service
extérieur : ajoutez-le avec « Ajouter un traitement », puis « Ajouter au
registre ». Le nom, la finalité et la base légale sont obligatoires ;
décrivez aussi les personnes concernées, les données, l'outil, les
destinataires, la durée et les mesures de sécurité. « Modifier » et
« Supprimer » sont sous chaque traitement.

Un enregistrement refusé — un champ obligatoire vide, un texte trop
long — rouvre le formulaire avec ce que vous aviez écrit et la raison du
refus : corrigez, puis enregistrez à nouveau.

Ce que vous écrivez est chiffré et n'apparaît jamais dans le journal,
qui note seulement quelle entrée et quels champs ont changé. Évitez
malgré tout d'y nommer quelqu'un sans nécessité.

## Les exports

- « Exporter en Excel » : le registre complet en trois feuilles
  (responsable, traitements, prestataires). C'est le format à partager
  avec la fédération ou un conseiller.
- « Photographie en PDF » : une copie datée, pour un classeur ou une
  archive.

Le registre tenu dans le site fait foi ; un export n'est qu'une copie au
moment où vous l'avez fait.

> Si un module ne répond pas, la page le signale en rouge et les exports
> disent que le registre est incomplet.
