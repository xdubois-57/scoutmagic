---
id: connexion-renforcee-unite
title: Exiger la connexion renforcée et débloquer un membre
summary: Exiger la connexion renforcée pour un rôle, voir comment chacun se connecte, et aider un membre qui a perdu son téléphone ou son mot de passe.
category: Espace chefs d'U
role_min: admin
question: Comment exiger la connexion renforcée pour les animateurs ?
question: Que se passe-t-il si je décoche un rôle ?
question: Un membre a perdu son téléphone, comment le débloquer ?
question: Comment réinitialiser le mot de passe d'un membre ?
paths: /admin/members/securite
related: connexion-renforcee, fiche-membre-admin, membres-admin
---

La connexion renforcée remplace le lien de connexion par e-mail par un
mot de passe et le code d'une application d'authentification, ou par une
clé numérique. Chacun peut l'activer pour soi ; l'unité peut aussi
l'exiger pour un rôle.

## L'exiger pour un rôle

Dans « Membres », onglet « Sécurité de la connexion », cochez les rôles
concernés : membres et parents, intendants, animateurs, staff d'unité,
superadmins. Rien n'est coché au départ.

Avant d'enregistrer, le compteur dit combien de comptes sont concernés,
combien sont déjà prêts, et combien seront guidés à leur prochaine
connexion, dont ceux qui n'ont pas encore de mot de passe. L'assistant
« Protégez votre compte » les accompagne ; tant que ce n'est pas fait, le
site ne leur ouvre que cet assistant.

## Décocher un rôle

Le lien par e-mail revient à ceux à qui elle n'était exigée que par ce
rôle. Leur mot de passe et leur application restent configurés, et
chacun reçoit un e-mail. Ceux qui l'avaient activée eux-mêmes la gardent.
Le compteur l'annonce avant d'enregistrer.

Chaque changement est inscrit dans le journal de sécurité.

## Débloquer un membre

Sur la fiche du membre, la carte « Connexion » montre, pour chaque
adresse qui ouvre un compte, s'il a un mot de passe, une application, des
clés numériques, et s'il est en connexion renforcée.

- **Téléphone perdu** : « Retirer l'application d'authentification ». Si
  son rôle l'exige, il sera guidé à sa prochaine connexion pour ajouter
  son nouveau téléphone. S'il l'avait choisie lui-même, la connexion
  renforcée est désactivée et le lien par e-mail revient.
- **Mot de passe oublié** : « Réinitialiser le mot de passe ». L'ancien
  cesse de fonctionner et il reçoit un lien pour en choisir un nouveau.

Les deux ferment ses sessions et retirent ses clés numériques et ses
appareils synchronisés : quelqu'un qui aurait eu son téléphone en main ne
peut plus revenir par eux. Il les ajoute à nouveau depuis « Mon compte ».

Les deux ferment ses sessions et lui envoient un e-mail qui dit que vous
l'avez fait. Vérifiez d'abord que c'est bien lui qui le demande, de vive
voix par exemple.

Ces actions sont impossibles sur votre propre compte : passez par « Mon
compte ». Le compte d'un superadmin ne peut être débloqué que par un
autre superadmin, ou par le staff d'unité s'il n'y en a qu'un.
