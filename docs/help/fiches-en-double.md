---
id: fiches-en-double
title: Les fiches en double
summary: Après chaque import Desk, la page « Fiches en double » propose les paires suspectes. « Fusionner les deux fiches » réunit photos, badges et historique ; une fusion ne se défait pas.
category: Espace chefs d'U
role_min: admin
discovery: 3
question: La même personne apparaît deux fois, comment réunir ses fiches ?
question: Pourquoi un animé a-t-il perdu son historique après un import ?
paths: /admin/doublons
related: points-attention, import-desk, page-membre
---

Quand quelqu'un quitte l'unité puis revient un an plus tard, il arrive
qu'on le recrée dans Desk au lieu de rouvrir son ancienne fiche. Desk lui
donne alors un nouveau numéro de tiers, et le site crée une nouvelle
fiche.

Son historique se scinde. Photos, badges, documents privés, périodes de
section, totem : tout reste accroché à l'ancienne fiche, et la page de la
personne revenue est vide sans que rien ne l'explique.

## Ce que le site propose

Après chaque import, le site compare les fiches créées ce jour-là aux
années précédentes, sur le nom, le prénom **et** la date de naissance. Les
trois ensemble : des jumeaux partagent un nom et une date de naissance.

Les imports faits dans le désordre (une migration, par exemple, où
2026-2027 est entré avant 2025-2026) échappent à cette comparaison. Le
bouton **« Rechercher les doublons »**, en haut de la page, compare alors
les fiches de toutes les années, avec les mêmes trois critères. Il ajoute
les paires nouvelles à la liste et dit combien il en a trouvé ; il ne
fusionne rien et ne repropose pas une paire déjà tranchée.

Il vous propose des paires. Il ne décide jamais : deux personnes peuvent
porter le même nom, le même prénom et la même date de naissance. Quand les
deux fiches ont partagé une adresse, la page vous le signale — c'est un
indice, jamais une preuve, puisqu'un frère ou une sœur partage la même
adresse.

## Vos deux réponses

**« Fusionner les deux fiches »** rattache l'historique de la fiche recréée
à la fiche conservée. La page énumère à l'avance ce qui va être
rattaché : années, photos, badges, documents, et ce que chaque module
actif apporte (soirées de présence, fiche santé, réponses de
réinscription…). Elle dit aussi ce qui resterait sur la fiche recréée,
module par module.

**« Ce sont deux personnes »** écarte la paire définitivement. C'est une
réponse à part entière : sans elle, chaque import reproposerait la même
paire.

> Une fusion ne se défait pas. Vérifiez les deux fiches avant de
> confirmer — c'est la raison pour laquelle la page vous montre d'abord ce
> qui va bouger.

Deux fiches présentes la même année scoute peuvent apparaître : elles ne
se fusionnent pas, puisque Desk les compte comme deux personnes.

## Après la fusion

Rien n'est supprimé : l'ancienne fiche est conservée, marquée comme
fusionnée. Son ancien numéro de tiers devient un alias, de sorte qu'un
prochain import qui le contiendrait encore retrouve la bonne personne au
lieu de recréer la scission.
