---
id: sos-staff-redirection
title: Vérifier et corriger le renvoi SOS
summary: L'état réel du renvoi chez l'opérateur, et le bouton qui le remet d'aplomb.
category: Espace chefs d'U
role_min: admin
discovery: off
question: Le renvoi du numéro SOS ne va pas chez la bonne personne, que faire ?
question: Où voir vers qui le numéro SOS est renvoyé en ce moment ?
paths: /admin/sos, /admin/sos/transitions
related: sos-staff, sos-staff-reglages
---

Le **Tableau de bord** est la page d'entrée de « Gérer le téléphone
d'urgence ». Son premier bloc, « Redirection actuelle », affiche l'état
**réel** du renvoi, lu chez l'opérateur — pas ce que le site croit avoir
fait : actif ou non, et vers quel numéro. En dessous, « Redirections
planifiées » liste les bascules à venir, la prochaine en évidence.

Sur une installation d'essai, le bandeau **« Opérateur simulé »** reste
visible tant que la simulation est active. Les états et les changements
affichés concernent uniquement cette simulation : la vraie ligne n'est
pas pilotée par le site. Une vérification réussie de la simulation ne
confirme jamais le bon fonctionnement de la vraie ligne.

Le prochain changement est le premier de la liste, suivi des autres
changements à venir par date et heure croissantes. Les changements passés
viennent ensuite, du plus récent au plus ancien. Cet ordre s'applique à
l'ensemble de la liste, avant sa pagination. Le tableau de bord couvre
le mois en cours et le suivant : une relève prévue le premier du mois
suivant reste visible à la fin du mois.

## Remettre le renvoi d'aplomb

Quand le renvoi réel ne correspond pas à ce que le planning prévoit pour
l'instant présent — la personne de garde, sinon le numéro par défaut —, le
bloc l'écrit et propose un bouton :

- **Réactiver la redirection** si le renvoi est inactif ;
- **Resynchroniser la redirection** s'il est actif mais sur un autre
  numéro.

Un seul clic suffit, sans confirmation : le site recalcule lui-même la
destination, change le renvoi, **relit l'état chez l'opérateur** et ne
dit « Redirection réactivée et vérifiée » (ou « resynchronisée ») qu'une
fois la vérification faite. Si cela échoue, un message rouge l'explique
et vous pouvez réessayer. Les gardes
et les bascules déjà programmées ne bougent pas.

Si le renvoi est déjà conforme, il n'y a pas de bouton. S'il est illisible
chez l'opérateur, ou si aucun numéro valable n'est disponible (ni garde ni
numéro par défaut), la page le dit sans rien proposer : il faut d'abord
régler ce problème-là.

Avant l'heure de changement de garde, le renvoi attendu est encore celui de
la veille : c'est normal, la nouvelle garde commence à cette heure-là.

## Ce que le site vérifie tout seul

Après chaque enregistrement du planning ou du numéro par défaut, puis
toutes les heures, le site compare le renvoi réel au planning et le corrige.
Un changement refusé par l'opérateur est retenté après 5, 15 et
60 minutes. Tant que le renvoi reste faux, un point d'attention urgent
s'affiche, et chaque chef d'unité reçoit une alerte par e-mail et par
notification, une seule fois par panne. Il suffit souvent d'attendre la
prochaine tentative ; sinon, vérifiez la configuration de l'opérateur.

Le tableau de bord donne l'heure du dernier contrôle automatique. Plus de
trois heures sans contrôle : les tâches planifiées du site sont arrêtées et
aucun changement de garde n'est appliqué. Un bandeau rouge et un point
d'attention urgent le disent ; prévenez l'administration du site.
