---
id: alertes-operationnelles-destinataires
title: Qui reçoit les alertes opérationnelles
summary: Les canaux qui comptent, l'avertissement des préférences et le signal quand plus personne n'est prévenu.
category: Configuration
role_min: admin
discovery: off
question: Si je coupe « Site » pour une alerte, l'e-mail part-il encore ?
question: Pourquoi un avertissement sous une alerte dans mes préférences ?
question: Pourquoi une alerte « n'atteint plus personne » ?
paths: /notifications/preferences
related: alertes-operationnelles, notifications-preferences
---

Les alertes opérationnelles — disque presque plein, sauvegardes trop
anciennes, tâche planifiée arrêtée, envois d'e-mail en échec — partent
vers chaque **super administrateur actif** qu'un de leurs canaux peut
réellement atteindre. Un compte désactivé n'est pas prévenu.

## Un seul canal suffit

Ces alertes servent quand personne ne regarde le site. Pour elles,
l'interrupteur « Site » des « Préférences de notification » ne décide
que de la cloche :

- coupez « Site » et gardez le mail ou le push : l'alerte vous arrive
  toujours par ce canal, et rien n'apparaît dans votre cloche ;
- le push ne compte que si au moins un de vos appareils y est inscrit
  (depuis « Mon compte ») ; sinon, un second avertissement le signale
  quand il reste seul allumé ;
- gardez « Site » allumé : elle apparaît aussi dans la cloche.

L'alerte sur l'envoi d'e-mails ne part jamais par e-mail : pour elle,
seuls « Site » et le push comptent.

## Les trois canaux coupés

Si vous coupez les trois, un avertissement s'affiche sous la ligne :
l'alerte ne vous atteindrait plus du tout. Rallumez au moins un canal.

## Quand plus personne n'est prévenu

Si aucun super administrateur actif ne peut recevoir une de ces alertes,
par aucun canal, la page **Points d'attention** le signale en rouge tant que
c'est vrai : une alerte qui partirait ne serait lue par personne. Il
suffit qu'un super administrateur rallume un canal dans ses préférences
pour que le signal disparaisse.
