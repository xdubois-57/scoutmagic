---
id: effacement-anciens-membres
title: Effacement des anciens membres
summary: Ce que le site efface après la durée de conservation, et la confirmation de la première exécution.
category: Configuration
role_min: superadmin
discovery: off
question: Quand le site efface-t-il la fiche d'un ancien membre ?
question: Pourquoi l'effacement des anciens membres attend-il une confirmation ?
paths: /config/rgpd/purge
related: config-rgpd, reglages
---

Le site ne garde pas les données d'un ancien membre pour toujours. Une
tâche planifiée efface :

- la **fiche d'un ancien membre**, avec tout ce qui y est rattaché dans
  les modules, quand sa dernière année scoute s'est terminée depuis plus
  longtemps que la durée de conservation ;
- un **compte d'accès** qu'aucune fiche gardée ne porte plus, quand
  personne ne s'en est servi depuis cette même durée. Un compte
  superadmin n'est jamais effacé.

La durée se règle dans **Paramètres**, « Conservation des anciens
membres (années) ». Elle vaut 5 ans par défaut ; une valeur illisible
revient à 5 ans, et le journal le signale.

Une **demande d'inscription** en cours ou récente garde sa personne.

## Rien ne part avant votre confirmation

La première fois, la page « Effacement des anciens membres » montre ce
qui serait effacé : combien d'anciens membres, combien de comptes, et
pour le premier lot, combien de données seraient supprimées, anonymisées
ou gardées. Elle ne montre aucun nom. Tant que vous n'avez pas confirmé,
la tâche n'efface personne.

Si vous raccourcissez ensuite la durée, l'effacement se met en pause
jusqu'à une nouvelle confirmation. Allonger la durée ne demande rien :
elle efface alors moins de monde que ce que vous avez vu.

## Ce qui reste

- Certaines données sont **gardées** pour une raison donnée : une
  pièce comptable que la loi impose de conserver, par exemple.
- Une donnée retrouvée **seulement par une adresse e-mail ou postale
  partagée** avec d'autres membres de la famille, et qui concerne un
  autre membre (la demande d'inscription d'un frère ou d'une sœur, la
  réponse à un formulaire faite pour une autre fiche, un foyer où vit un
  autre membre de la même année, un envoi qui ne visait que d'autres
  membres), n'est jamais effacée automatiquement. L'aperçu la signale
  « à vérifier à la main ».
- En revanche, une **demande d'inscription** ou une **réponse à un
  formulaire** rattachée à aucune fiche est effacée si elle a été envoyée
  depuis l'adresse de la personne, même quand cette adresse est partagée.
- Les **statistiques** des années passées continuent de compter les
  membres effacés, en nombres seulement et par groupes d'au moins
  5 personnes : un groupe plus petit est fondu dans un groupe plus large,
  pour que personne ne puisse y être reconnu. Quand les membres effacés
  d'une année comptent moins de 5 personnes en tout, rien n'en est
  gardé : ils n'apparaissent plus dans les statistiques de cette année.

## Un ancien membre qui revient

Un ancien membre effacé qui se réinscrit est, pour le site, une
nouvelle personne : sa fiche repart de l'import Desk, sans rien de ce
qui avait été effacé.

## Après une restauration

Le site garde la liste de ce qu'il a effacé (des numéros internes et des
dates, jamais un nom). Si une sauvegarde restaurée ramène une personne
déjà effacée, la tâche l'efface à nouveau.

Cela vaut pour une sauvegarde de ce site. Une archive venue d'une autre
installation décrit d'autres personnes : elle garde sa propre liste, et le
journal le signale après la restauration.
