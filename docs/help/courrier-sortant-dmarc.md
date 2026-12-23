---
id: courrier-sortant-dmarc
title: Qui envoie du courrier en votre nom
summary: Ce que racontent les rapports DMARC, comment les recevoir, et ce qu'il faut regarder avant de durcir votre politique.
category: Configuration
role_min: superadmin
discovery: off
question: Qui envoie des messages avec l'adresse de mon unité ?
question: Pourquoi je ne reçois aucun rapport DMARC ?
question: Un serveur inconnu envoie en mon nom, est-ce grave ?
question: Puis-je passer ma politique DMARC à reject ?
paths: /config/courrier-sortant/dmarc
related: courrier-sortant, courrier-sortant-tendances, courrier-sortant-authentification, courrier-sortant-sonde, courrier-sortant-rebonds
---

## À quoi sert cette page

Chaque grand fournisseur de boîtes aux lettres — Gmail, Outlook, Yahoo —
tient le compte des messages qu'il reçoit **en votre nom** : ceux dont
l'expéditeur annonce le domaine de votre unité. Une fois par jour, il
vous envoie un résumé : quels serveurs ont écrit chez lui avec votre
adresse, combien de messages, et s'ils étaient correctement authentifiés
par SPF ou par DKIM.

Cette page rassemble ces résumés, et répond à une seule question : **qui
envoie du courrier en votre nom, et est-ce que ça passe ?**

## Recevoir les rapports

Si la page dit « Aucun rapport reçu », il manque l'une des trois :

1. **Votre DNS les demande.** C'est le champ `rua` de votre
   enregistrement DMARC, que la page « Authentification » vous montre.
   Sans lui, personne ne vous écrit.
2. **L'adresse du `rua` existe.** Une adresse inventée ne reçoit rien, et
   personne ne vous préviendra.
3. **Le site relève cette boîte**, par le module « Courrier entrant ».

Comptez un à deux jours entre la publication du `rua` et le premier
rapport.

## Lire le tableau

Chaque ligne est un **serveur expéditeur**, jamais une personne : ces
rapports ne nomment aucun destinataire, ce sont des compteurs.

Un badge vert nomme le relais, ou l'envoi local, dont le site a la
**preuve** qu'il se sert. Pour l'envoi local, cette preuve vient de vos
propres messages revenus dans une boîte témoin ou par « Vérification des
retours ». Il reste « Source non reconnue » sans l'un des deux, si la boîte
n'indique pas l'adresse d'arrivée, ou si l'hébergeur remplace l'adresse
d'enveloppe. Ce n'est pas un soupçon.

Le **nom public** dit à qui appartient le serveur, pas que l'envoi vient
de vous.

« Expéditeur non vérifié » : rien ne prouve que ce rapport vient du
fournisseur annoncé. « Envoyé depuis » donne le domaine prouvé. Un rapport sur un autre domaine est ignoré.

## Avant de durcir votre politique

`p=reject` demande aux fournisseurs de rejeter les messages qui
**échouent** à DMARC ; chacun garde sa propre politique. Regardez donc la
colonne « Non authentifiés » :

- **sur un serveur reconnu**, ce sont sans doute vos messages : corrigez leur SPF ou
  leur DKIM avant de durcir ;
- **sur une source non reconnue**, c'est souvent une usurpation, parfois un
  outil de l'unité mal configuré.

Une source non reconnue dont les messages **réussissent** n'est pas visée
par `p=reject`. C'est le plus souvent votre hébergeur, un service
d'infolettre ou une ancienne plateforme : vérifiez-en l'origine si elle ne
vous dit rien.

## Ce que ces rapports ne disent pas

**Authentifié n'est pas lu.** Un message parfaitement signé peut très
bien être dans les indésirables. Seule la page « Sonde » répond à cette
question-là.

Les rapports qui contiendraient vos messages eux-mêmes, dits
« forensiques », ne sont ni demandés ni acceptés par ce site.

## Combien de temps c'est gardé

Quatre-vingt-dix jours. La page en montre trente ; les autres servent à
dater un serveur que vous venez de remarquer.
