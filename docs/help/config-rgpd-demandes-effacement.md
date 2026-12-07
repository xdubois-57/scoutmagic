---
id: config-rgpd-demandes-effacement
title: Exécuter une demande d'effacement
summary: Voir ce qu'effacer une personne supprimerait, anonymiserait ou garderait, puis l'effacer après une confirmation renforcée.
category: Configuration
role_min: superadmin
discovery: off
question: Comment effacer les données d'une personne qui le demande ?
question: Que garde le site après l'effacement d'une personne ?
paths: /config/rgpd/demandes/*/effacement
related: config-rgpd-demandes, config-rgpd
---

Une demande d'effacement s'exécute depuis sa page, tant qu'elle est en
cours : cliquez sur « Voir l'aperçu de l'effacement ». Seule la personne
que la demande désigne est effacée : la fiche d'un membre, ou un compte,
ou ce qui est rattaché à une adresse e-mail.

## L'aperçu

Pour chaque partie du site, l'aperçu dit combien de données seraient
supprimées, anonymisées (le document reste, sans la personne) ou gardées,
avec la raison de chacune, par exemple une obligation comptable. Une
donnée « À vérifier à la main » n'est pas effacée automatiquement : elle
peut concerner un autre membre de la famille.

Si la personne est inscrite pour l'année scoute en cours, la page le dit.
Vous pouvez l'effacer, mais le prochain import Desk recréera sa fiche tant
qu'elle y figure : demandez aussi à la fédération de la retirer.

Si une partie du site n'a pas pu répondre, l'effacement ne peut pas être
exécuté.

## Confirmer

Cochez la case qui reprend les nombres de l'aperçu, et tapez « EFFACER »
suivi du nombre de données supprimées, comme la page l'indique. Cliquez
sur « Effacer définitivement », puis confirmez encore une fois.

Si la demande, la personne qu'elle désigne ou les nombres de l'aperçu ont
changé depuis son affichage, rien n'est effacé et l'aperçu à jour
s'affiche. Une donnée modifiée sans changer ces nombres (une note
réécrite) est effacée telle qu'elle est. Une même confirmation ne
s'exécute jamais deux fois.

Une note de suivi est ajoutée à la demande, avec les nombres. Répondez
ensuite à la personne, puis passez la demande à « Traitée ».

> La demande elle-même est gardée après l'effacement : elle prouve que
> l'unité a répondu. Elle est effacée trois ans après sa clôture.
