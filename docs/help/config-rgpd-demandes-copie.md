---
id: config-rgpd-demandes-copie
title: Préparer la copie des données d'une personne
summary: Répondre à une demande d'accès ou de portabilité par une archive chiffrée, après avoir relu et masqué ce qui concerne d'autres personnes.
category: Configuration
role_min: superadmin
discovery: off
question: Comment envoyer à une personne une copie de ses données ?
question: Comment masquer le nom d'un tiers dans une copie des données ?
question: Où trouver le mot de passe de la copie des données ?
paths: /config/rgpd/demandes/*/copie
related: config-rgpd-demandes, config-rgpd
---

Une demande d'accès ou de portabilité se répond par une copie de tout ce
que le site détient sur la personne. Sur la page de la demande, tant
qu'elle est en cours, cliquez sur « Relire et préparer la copie ».

## Relire

La page montre chaque partie du site qui détient quelque chose sur la
personne, rubrique par rubrique, avec les fichiers. Les notes écrites par
le Staff d'unité sur sa fiche en font partie.

- Cochez « Écarter toute cette rubrique », « Écarter cette ligne » ou
  « écarter ce fichier » pour ce qui concerne seulement quelqu'un d'autre.
  Si un parent demande ses propres données, écartez ce qui ne concerne que
  son enfant : les données d'un enfant ne se donnent qu'à une demande faite
  pour cet enfant.
- Dans « Passages à masquer », écrivez un passage par ligne, par exemple le
  nom d'un autre enfant. Partout où il apparaît, il est remplacé par
  « [passage masqué] ». Un fichier ne se masque pas : écartez-le.

Ce qui est écarté ou masqué n'est pas dans l'archive.

## Préparer et télécharger

Cliquez sur « Préparer la copie chiffrée ». Le mot de passe de l'archive
s'affiche alors, une seule fois : notez-le. Transmettez-le à la personne
par un autre canal que l'archive, par exemple par téléphone si l'archive
part par e-mail.

La copie est préparée en arrière-plan. La page du mot de passe reste
affichée : quand la copie est prête, cliquez sur « J'ai noté le mot de
passe — voir la copie ». Si la préparation dure plus d'une heure, la
page cesse d'attendre et le dit : revenez voir la copie plus tard. « Télécharger l'archive chiffrée » ne fonctionne qu'une fois, et
seulement pour le compte qui l'a préparée. Dans l'application installée,
si l'archive est refusée (plus de 64 Mo, ou déjà 20 documents mis de côté
dans cette session), la copie n'est pas consommée : elle reste prête, et
vous pouvez la télécharger de nouveau, depuis un navigateur ordinaire par
exemple. L'archive contient un document
lisible dans un navigateur, les mêmes données dans un fichier JSON et les
fichiers gardés.

Si les données de la personne changent pendant que vous les relisez, rien
n'est préparé : la page vous les montre à nouveau, avec vos passages à
masquer. L'archive contient exactement les données que vous avez relues :
ce qui arrive ensuite (une notification, une connexion) n'y est pas. Les
fichiers, eux, sont lus quand l'archive est écrite : un fichier modifié
entre-temps y est dans sa version du moment.

> La copie ne se télécharge plus 24 heures après sa préparation. Elle est
> supprimée du serveur dès son téléchargement, dès la clôture de la
> demande, sinon par le nettoyage qui suit son expiration. Un serveur qui ne sait
> pas chiffrer une archive ZIP ne prépare aucune copie.
