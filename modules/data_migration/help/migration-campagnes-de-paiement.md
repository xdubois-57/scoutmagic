---
id: migration-campagnes-de-paiement
title: Reprendre les campagnes de paiement de l'ancien site
summary: Les campagnes encore ouvertes sur l'ancien site continuent ici, avec les communications structurées que les familles ont déjà reçues.
category: Configuration
role_min: superadmin
discovery: off
question: Comment reprendre une campagne de paiement en cours sur notre ancien site ?
question: Les familles doivent-elles changer de communication structurée ?
question: Pourquoi une campagne importée a-t-elle moins de lignes que l'ancien site ?
paths: /config/migration-donnees/campagnes
---

« Campagnes de paiement » reprend les campagnes encore ouvertes de votre ancien site. Les familles gardent la communication structurée qu'elles ont reçue.

## Avant de commencer

**Chargez d'abord les extraits bancaires de toute la période**, dans Finances › Importer. C'est ce qui permet de savoir qui a déjà payé : l'ancien site ne transmet pas les montants reçus.

L'ancien site donnait la même communication chaque année. Un ancien virement chargé après l'import pourrait donc payer la campagne de cette année par erreur.

Vérifiez aussi que :

- le compte bancaire existe dans ScoutMagic, avec son IBAN ;
- les membres sont importés de Desk ;
- l'année scoute de chaque campagne existe.

## Déposer l'archive

Déposez le fichier ZIP préparé sur l'ancien site. L'aperçu dit combien de lignes ont déjà un virement et combien n'en ont pas. Rien n'est écrit avant votre confirmation.

- « Aucune ligne ne trouve de virement » : les extraits manquent sans doute. Abandonnez, chargez-les, puis redéposez l'archive.
- Des virements plus anciens que leur campagne : c'est normal pour les années précédentes, ils ne paieront rien ici. Si le nombre vous étonne, vérifiez la date de début des campagnes dans l'archive.

L'import compte en « éléments » : chaque campagne en est un, et chaque ligne aussi.

## Ce que l'import crée

- Chaque campagne est ouverte, dans Finances › Campagnes. Aucun message ne part.
- Une ligne clôturée à la main sans être payée devient une créance abandonnée : elle n'est plus réclamée.
- Une catégorie que ScoutMagic ne connaît pas est créée.

## S'il manque des lignes

Une ligne écartée n'arrête pas les autres. Le bilan compte les éléments écartés par motif, et donne l'identifiant sur l'ancien site des 50 premiers, campagnes et lignes confondues :

- « Membre introuvable dans ScoutMagic » : importez ce membre depuis Desk ;
- « Compte inconnu dans ScoutMagic » : ajoutez l'IBAN au compte dans Finances ;
- « Catégorie Finances inutilisable » : une catégorie désactivée porte ce nom, ou plusieurs ;
- « Campagne inconnue » : la campagne de cette ligne a été écartée, voyez son propre motif ;
- « … la même catégorie » : deux campagnes de l'archive ont la même catégorie, un virement ne dit pas laquelle il paie. Gardez-en une seule dans l'archive ;
- « Communication déjà utilisée sur ce site », « Communication structurée invalide », « Montant illisible » : la ligne est à corriger dans l'archive.

Corrigez, puis relancez le même fichier, ou déposez l'archive corrigée : seules les lignes manquantes sont ajoutées. C'est aussi ce qu'il faut faire après une interruption.
