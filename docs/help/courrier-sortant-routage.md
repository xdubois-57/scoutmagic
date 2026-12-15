---
id: courrier-sortant-routage
title: Faire passer un fournisseur par un autre relais
summary: Quand les boîtes témoins montrent qu'un fournisseur écarte vos envois, vous pouvez router ses messages par un autre de vos relais — ou laisser le site le faire.
category: Configuration
role_min: superadmin
discovery: off
question: Un fournisseur met tous mes envois en indésirables, que faire ?
question: Comment changer de relais pour Gmail seulement ?
question: Qu'est-ce que le routage automatique par fournisseur ?
paths: /config/courrier-sortant/temoins
related: courrier-sortant-temoins, courrier-sortant-acheminement, courrier-sortant
---

## Ce que le tableau vous propose

Sous les résultats, « Ce que ces résultats suggèrent » reprend chaque
fournisseur de messagerie mesuré et dit ce qu'on peut en conclure. Quand
l'un d'eux écarte une part notable de vos envois, un bouton vous propose
de faire passer ses messages par un autre de vos relais.

Le relais proposé est simplement le suivant dans l'ordre de la voie
« Masse », celui que vous avez vous-même déclaré sur la page
« Acheminement ». Rien n'est appliqué tant que vous ne cliquez pas.

Chaque fournisseur dit aussi par quels relais ses copies sont parties
(« mesuré via ») : ses chiffres peuvent en mélanger deux.

## Deux verrous, et ils ne sont pas décoratifs

**Il faut au moins cinq envois mesurés** chez un fournisseur avant qu'un
constat veuille dire quelque chose. En dessous, une seule campagne
malchanceuse représente la majorité des observations, et router
là-dessus, c'est router sur du bruit. Ces cinq envois se comptent en
**publipostages**, pas en copies : cinq boîtes chez le même fournisseur
sur un seul envoi, c'est une observation répétée cinq fois.

**Et changer de relais n'est pas gratuit.** La réputation d'un relais se
construit sur un trafic régulier et prévisible. En envoyer une partie
ailleurs donne à chacun moins de ce dont sa réputation dépend : un
constat répété sur plusieurs envois vaut qu'on agisse, un mauvais mois
non.

## Si vous n'avez qu'un seul relais

Il n'y a nulle part où router, et la page l'écrit. Revoyez plutôt ce
que vous envoyez — objet, fréquence, pièces jointes — et la page
« Authentification ».

## Le routage automatique

Le bouton « Appliquer automatiquement » confie la décision au site. Il
agit une fois par fournisseur, lors du balayage quotidien, et seulement
quand les deux verrous ci-dessus sont franchis.

Il ne revient **jamais** en arrière de lui-même : un fournisseur qui ne
pose plus de problème ne le pose plus **sur son nouveau relais**, et le
ramener sur l'ancien le remettrait en difficulté. Revenir à l'ordre
habituel reste votre décision, depuis le lien de la ligne concernée.

## Où le retrouver, et qui a le dernier mot

Ce qui est appliqué apparaît dans « Acheminement », sous « Proposé par
les boîtes témoins ». Une exception que vous y écrivez pour le même
fournisseur passe toujours avant : les témoins n'y touchent plus, et
leur ligne affiche « Choix manuel en place ».

## Ce qui n'est jamais routé

Les boîtes témoins ne proposent que pour les **publipostages** : c'est
la seule voie qu'elles mesurent. Un lien de connexion, une
réinitialisation du mot de passe, une notification ne changent de relais
que par une exception que vous avez écrite vous-même — et pour chaque
message d'accès au compte accepté par un relais, le journal garde, sauf
panne du journal, le relais et la règle suivis.

Un relais désactivé, à quota épuisé ou mis de côté par le coupe-circuit
reste écarté malgré votre choix comme malgré celui des témoins : ces
raisons-là priment toujours.
