---
id: courrier-sortant-authentification
title: Sous quelle adresse le site écrit
summary: Les adresses d'expédition et de réponse, les enregistrements DNS, et la vérification que les retours arrivent.
category: Configuration
role_min: superadmin
discovery: off
question: Pourquoi les e-mails du site arrivent-ils dans les indésirables ?
question: Où arrivent les réponses aux messages du site ?
question: Comment savoir si le SPF et le DKIM sont bien publiés ?
question: Comment vérifier que le courrier de retour arrive quelque part ?
paths: /config/courrier-sortant, /config/courrier-sortant/authentification
related: courrier-sortant, courrier-sortant-pannes, adresses-email
---

Les serveurs des destinataires vérifient que votre domaine autorise bien
le site à écrire en son nom ; cette page dit sous quelle adresse il écrit, et si cette
vérification passe.

## Une adresse, quatre rôles

La même adresse joue souvent les quatre rôles :

- **Expéditeur affiché** : ce que la personne lit dans sa boîte.
- **Réponses** : où arrive un simple « Répondre ». Laissez le champ vide
  si l'adresse d'expédition est relevée ; renseignez-le si personne ne la
  relève.
- **Retour des rebonds** : où le serveur du destinataire écrit quand il
  refuse le message. **C'est sur le domaine de cette adresse-là que le
  SPF est vérifié**, jamais sur celui de l'expéditeur affiché.
- **Rapports DMARC** : où les autres opérateurs envoient leur résumé
  périodique. Facultatif : sans adresse, aucun rapport n'est demandé et
  rien ne cesse de fonctionner.

## Les trois enregistrements DNS

Le bouton « Vérifier les enregistrements » interroge votre zone DNS en
direct et propose la valeur à publier. Il n'est pas lancé à l'ouverture de
la page.

La valeur proposée **intègre celle déjà publiée** plutôt que de la
remplacer : un domaine ne peut porter qu'un seul SPF et qu'un seul
`_dmarc`, et en ajouter un second les invalide tous les deux.

« Régénérer la clé DKIM » remplace la paire de clés, et se fait **ici et
nulle part ailleurs** : c'est la page qui montre la nouvelle valeur à
publier et qui la vérifie. Tant que votre zone porte l'ancienne, tous les
messages échouent à DKIM. La dernière vérification est oubliée du même
coup — elle décrivait une clé qui n'existe plus.

DKIM exige la clé publique complète dans un unique TXT au sélecteur indiqué.
Les fragments proposés par l’hébergeur doivent appartenir à ce même
enregistrement.

Si vous avez plusieurs relais dans vos chaînes, **le SPF doit tous les
autoriser**. Le jour où le premier tombe, le message part par le suivant ;
un SPF qui ne le nomme pas fait échouer exactement les messages que le
repli devait sauver.

## Le DNS inverse

Il vérifie aussi que l'adresse d'envoi locale renvoie à un nom (PTR), et ce
nom à elle (A/AAAA). Le site la connaît une fois qu'un envoi local est
revenu dans une boîte relevée. Un défaut se corrige chez l'hébergeur.

## Vérifier que les retours arrivent

Le site s'écrit à lui-même et regarde si le message revient dans une boîte
relevée par « Courrier entrant ». C'est un aller-retour réel : comparer
les adresses ne servirait à rien, une adresse d'unité étant très souvent
un alias qui délivre dans une boîte portant un autre nom.

Trois états : **vérifié**, avec la boîte et la date ; **jamais arrivé**,
et les réponses se perdent ; **jamais vérifié**. Modifier une adresse
remet son état à « jamais vérifié ».

Sans le module « Courrier entrant », ou sans boîte ouverte à « Courrier
sortant », la vérification annonce qu'elle est impossible. Envoyer du
courrier n'en dépend pas.
