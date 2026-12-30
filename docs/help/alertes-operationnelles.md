---
id: alertes-operationnelles
title: Être prévenu quand le site va mal
summary: Les alertes que le site envoie de lui-même, et pourquoi il ne les répète pas.
category: Configuration
role_min: admin
discovery: off
question: Pourquoi ai-je reçu un e-mail disant que le disque est presque plein ?
question: Le site peut-il me prévenir si les sauvegardes ne se font plus ?
question: Pourquoi l'alerte ne revient-elle pas alors que le problème dure ?
paths: /admin/points-attention
related: alertes-operationnelles-destinataires, sauvegardes, mises-a-jour, connexion-securisee, regles-serveur-web, securite-hebergement
---

Le site surveille quelques points qui, s'ils lâchent, ne se voient nulle
part avant qu'il soit trop tard : le disque se remplit, les sauvegardes
s'arrêtent, la tâche planifiée ne tourne plus, les e-mails ne partent
plus. Quand l'un d'eux bascule, les super administrateurs sont prévenus —
par la cloche, par notification et **par e-mail**.

## Pourquoi l'e-mail compte ici

Si le disque est plein ou si la tâche planifiée s'est arrêtée, personne
ne va visiter le site pour voir une pastille. L'alerte doit sortir du
site pour servir à quelque chose. C'est le seul type de notification du
site dont l'e-mail est activé par défaut.

Trois exceptions : les alertes qui parlent du courrier lui-même — les
envois qui échouent, la voie d'authentification vide, la file des
messages différés qui ne se vide plus — ne partent pas par e-mail, pour
une raison qui se passe d'explication. Vous les trouverez dans la cloche
et dans les points d'attention.

## Vous ne recevrez le message qu'une fois

C'est voulu. Une alerte qui répète « disque à 92 % » à chaque passage de
la tâche planifiée est coupée en trois jours — et le jour où elle aurait
servi, elle n'existe plus.

Le site vous prévient donc **au moment où la situation bascule**, et se
tait ensuite. Il ne recommencera que si le problème a d'abord été
réellement réglé : il faut repasser nettement sous le seuil, pas juste
osciller autour. Redescendre à 84 % puis remonter à 86 % ne compte pas.

Le retour à la normale n'est pas annoncé.

## Où voir ce qui ne va pas en ce moment

Le message part une fois, mais la page **Points d'attention** montre tout
ce qui est encore vrai, tant que ça l'est. C'est là qu'il faut regarder
si vous avez manqué un message, ou si vous venez d'arriver dans l'unité.

> Une alerte disparaît de cette page parce que le problème a cessé, jamais
> parce que quelqu'un l'a lue. Rien ne se coche et rien ne s'archive.

## Ce qui est surveillé

- **Espace disque** — au-delà d'un certain remplissage, une sauvegarde ou
  un envoi de photo peut être refusé.
- **Sauvegardes** — quand la dernière sauvegarde réussie devient trop
  ancienne, ou qu'il n'y en a jamais eu.
- **Tâche planifiée** — le moteur du site. Sans elle, plus rien ne part.
- **Envoi d'e-mails** — quand les envois échouent à répétition.
- **Voie d'authentification** — quand plus aucun fournisseur ne peut porter
  un lien de connexion. La plus grave : plus personne n'entre, vous compris.
- **Messages différés** — quand la file des messages mis de côté cesse de
  se vider. Leurs expéditeurs, eux, ont vu un envoi réussi.
- **E-mails jamais partis** — dès qu'un e-mail du site a été abandonné sans
  être parti (aucun fournisseur ne l'a accepté à temps) alors que rien ne
  le signale à la personne qui l'a envoyé. L'alerte donne le nombre des
  dernières 24 heures et mène au courrier sortant, d'où on peut le
  relancer ; elle se réarme d'elle-même après une journée sans nouveau cas.
  Un envoi groupé ou un e-mail de location affichent leur échec eux-mêmes et
  n'y comptent pas, pas plus qu'une adresse suspendue ou une désinscription.
- **Enregistrements DNS de l'e-mail** — quand le SPF, le DKIM
  ou le DMARC du domaine manque : le courrier finit plus souvent en indésirables.
- **Mode développement** — s'il a été laissé activé, le site se réinstalle
  à chaque nouveau commit, ce qui n'est pas fait pour le site d'une unité.
- **Connexion sécurisée** — si le site est servi en HTTP, sans chiffrement.
