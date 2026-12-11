---
id: migration-adresses-secondaires
title: Reprendre les adresses e-mail secondaires de l'ancien site
summary: Les adresses supplémentaires des membres, rattachées par l'identifiant Desk, confirmées aussitôt et sans courriel.
category: Configuration
role_min: superadmin
discovery: off
question: Comment importer les adresses e-mail secondaires de notre ancien site ?
question: Pourquoi les adresses importées n'ont-elles pas à être confirmées ?
question: Pourquoi une adresse importée est-elle ignorée ?
paths: /config/migration-donnees/adresses-secondaires
---

« Adresses e-mail secondaires » reprend, depuis un fichier ZIP préparé sur l'ancien site, les adresses supplémentaires de vos membres : celle de l'autre parent, d'un grand-parent, une adresse professionnelle. Elles apparaissent aussitôt sur la fiche du membre, comme une adresse ajoutée à la main puis confirmée.

## Avant de commencer

Importez d'abord l'export Desk de l'unité : chaque adresse est rattachée à un membre par son identifiant Desk, et une adresse dont le membre est inconnu du site est ignorée. Aucun membre n'est créé par l'import. Une adresse envoyée sous l'ancien identifiant d'une fiche fusionnée rejoint la fiche actuelle.

## Ce que l'import fait des adresses

- **Elles sont confirmées tout de suite, sans courriel.** Personne ne reçoit de lien de confirmation, ni d'alerte de sécurité. Vous faites confiance à l'ancien site : n'exportez que des adresses en service, jamais une adresse désactivée, jamais confirmée ou dont les messages reviennent en erreur.
- **Une adresse importée reçoit les messages du membre et permet de se connecter à son nom.** C'est la raison pour laquelle l'aperçu vous le rappelle avant la confirmation.
- Le membre peut retirer l'adresse comme n'importe quelle autre, depuis sa fiche.

## Ce qui n'est jamais modifié

- Une adresse que le membre a déjà, quel que soit son état (confirmée, à confirmer, retirée), est comptée dans « Déjà présents » et laissée telle quelle : l'import ne confirme pas une adresse en attente et ne réactive pas une adresse retirée.
- L'adresse Desk du membre n'est pas touchée et n'est jamais ajoutée en double.
- Un membre a **cinq adresses secondaires** au plus. Les lignes sont lues dans l'ordre du fichier : au-delà de cinq, les suivantes sont ignorées.

## Les adresses ignorées

Le bilan donne, pour chaque adresse ignorée, l'identifiant Desk, la ligne du fichier et le motif, jamais l'adresse elle-même : membre introuvable, adresse invalide, déjà l'adresse principale du membre, adresse en double dans le fichier, plus de cinq adresses secondaires. Une erreur se corrige sur l'ancien site : préparez alors une nouvelle archive et déposez-la, les adresses déjà importées ne le seront pas une deuxième fois, même si le membre les a retirées depuis. « Relancer le même fichier » relit l'archive déjà déposée : il sert quand c'est ScoutMagic qui a changé, par exemple un membre ajouté depuis.
