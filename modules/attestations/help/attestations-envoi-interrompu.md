---
id: attestations-envoi-interrompu
title: Reprendre un envoi d'attestations interrompu
summary: Quand l'envoi aux familles s'est arrêté avant la fin, le relancer sans rien envoyer deux fois.
category: Espace chefs d'U
role_min: admin
discovery: off
question: L'envoi des attestations est bloqué, comment le relancer ?
question: Pourquoi le lot affiche « Envoi interrompu » ?
question: Une famille va-t-elle recevoir son attestation deux fois si je relance ?
paths: /admin/attestations/*
related: attestations-distribuer, attestations
---

Les attestations partent par petits groupes. Si l'un d'eux rencontre une
panne passagère, l'envoi reprend seul quelques minutes plus tard : vous
n'avez rien à faire.

## Quand l'envoi s'arrête

Après plusieurs échecs de suite, l'envoi s'arrête. L'écran du lot affiche
alors « Envoi interrompu » à la place de « Envoi en cours », avec le
nombre d'attestations qui restent à envoyer.

Cliquez sur **Reprendre l'envoi**. Seules les attestations qui ne sont pas
encore parties sont envoyées : une famille déjà servie ne reçoit rien de
plus, même si vous cliquez deux fois ou depuis deux onglets. La
notification aux familles part à la fin, comme pour un premier envoi.

Si le compteur indique zéro attestation restante, tout est parti : il ne
manquait que la notification, et la reprise l'envoie. Elle ne part jamais
deux fois.

## Si l'envoi s'arrête à nouveau

La cause n'a pas disparu. Le journal des événements (Configuration >
Journal) garde une ligne par échec ; transmettez-la à la personne qui
s'occupe du site.

Une attestation dont l'envoi a été coupé au mauvais moment est comptée
« Envoi refusé » : on ne sait pas si elle est partie, et le site ne la
renvoie pas. Elle reste sur la page du membre, où sa famille la trouve.

> Ne confondez pas avec « Reprendre le lot », qui retire les documents des
> pages des membres.
