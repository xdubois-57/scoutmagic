---
id: mises-a-jour
title: Mettre à jour le site
summary: Vérifier, installer et automatiser les mises à jour.
category: Configuration
role_min: superadmin
discovery: off
question: Comment installer la dernière version du site ?
question: Comment faire installer les mises à jour toutes seules ?
paths: /config/maintenance/mise-a-jour
related: sauvegardes, reinitialisation
---

Le site se met à jour depuis ses versions officielles publiées en
ligne, sans manipulation de fichiers. Le bloc « Mise à jour » affiche
la version installée, ses notes et la date de la dernière vérification
du canal suivi. « Le site est à jour » n'apparaît qu'après une
vérification qui n'a rien trouvé de plus récent.

## La dernière tentative

Un bandeau rouge signale une dernière installation échouée, et dit si
le site a été restauré ; l'historique, plus bas, détaille la suite. La
tâche cron, sans laquelle rien ne s'installe seul, se vérifie sur Santé
de l'hébergement.

## Vérifier et installer

« Vérifier maintenant » interroge la source des versions. Si une
version plus récente existe, ses notes s'affichent avec un bouton
« Installer ». Avant toute installation, le site prend seul une
sauvegarde complète de sécurité ; pendant l'installation, les
visiteurs voient une page « Mise à jour en cours ».

Ce bouton propose la dernière version disponible, quel que soit le
niveau des installations automatiques. Deux exceptions :

- en mode « Développement », c'est le dernier état de la branche
  surveillée qui est proposé, quel qu'il soit ;
- si plusieurs versions **majeures** sont parues depuis la vôtre, le
  site propose la première d'entre elles plutôt que la toute
  dernière, et l'indique (« étape intermédiaire vers la version… »).
  Les versions majeures s'installent ainsi une par une, chacune avec
  sa propre sauvegarde de sécurité. Relancez « Vérifier maintenant »
  après chaque étape.

Une installation déjà prévue ou en cours n'est jamais lancée deux
fois : un second clic, un autre onglet ou un autre administrateur suit
son avancement (« Sauvegarde en cours », « Migration en cours »…).
« Installer maintenant » avance une installation programmée.

Si l'installation échoue, le site se restaure depuis la sauvegarde —
l'historique indique « Échouée — restaurée automatiquement ». Installer
demande le rôle de super administrateur.

## Automatiser

Le bloc « Mises à jour automatiques » installe les nouvelles versions
sans intervention, au créneau hebdomadaire que vous choisissez (jour
et heure, heure belge). Trois niveaux :

- **Patch uniquement** : corrections de bugs et de sécurité.
- **Patch + Mineur** (recommandé) : ajoute les nouvelles
  fonctionnalités compatibles.
- **Patch + Mineur + Majeur** : y compris les versions qui changent
  le fonctionnement en profondeur — déconseillé en automatique sur un
  site utilisé.

Le quatrième mode, « Développement », installe chaque évolution
immédiatement : il est réservé aux sites de test et le dit clairement.
Il installe toujours le dernier état de la branche, même si les
annonces arrivent dans le désordre ; une évolution publiée pendant une
installation est installée juste après.

Chaque installation automatique se signale, réussie ou non, par une
notification dans la cloche des super administrateurs, active d'office
et réglable dans leurs préférences. Une installation lancée par
« Installer maintenant » ne prévient que vous ; suivre ou avancer une
installation existante ne change pas qui est prévenu.

> Restez sur « Patch + Mineur » pour un site d'unité : corrections et
> nouveautés, sans changement majeur imprévu.

## Si les nouvelles versions ne sont pas détectées

La détection automatique repose sur un lien entre votre site et la
source des versions ; la page avertit s'il manque. « Vérifier
maintenant » fonctionne toujours.
