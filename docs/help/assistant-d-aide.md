---
id: assistant-d-aide
title: Poser une question à l'assistant
summary: Si votre unité l'a configuré, « Demander à l'assistant » apparaît sous les résultats : il rédige une réponse à partir des sujets d'aide, sans jamais lire les données de l'unité.
category: Premiers pas
role_min: chief
question: Comment poser une question quand la recherche dans l'aide ne trouve rien ?
question: Est-ce que l'assistant voit les données de mon unité ?
question: Que deviennent les questions que je pose à l'assistant ?
related: recherche-dans-l-aide, aide
paths: /aide/assistant
---

L'assistant lit les sujets d'aide du site et rédige une réponse à votre
question, en français. Tapez votre question dans le champ de recherche de
l'aide : si aucun sujet ne répond, le bouton « Demander à l'assistant »
apparaît sous les résultats et l'envoie telle quelle. Il a aussi sa
propre page, pour un échange plus long.

Pour poser une deuxième question, videz le champ avec la croix à sa
droite et recommencez.

Il n'est proposé que si votre unité a configuré un fournisseur
d'intelligence artificielle. Sans cela, la recherche reste entière : elle
ne dépend de rien d'extérieur.

## Ce qu'il sait, et ce qu'il ignore

Il lit uniquement les sujets d'aide, ceux auxquels votre rôle donne
accès. **Il ne consulte jamais les données de votre unité** : ni les
membres, ni les sections, ni les montants. Il ne peut donc pas répondre à
« combien la famille Dupont doit-elle ? », mais bien à « où voir ce que
les familles doivent encore ? ».

Sous chaque réponse figurent les sujets qu'il a lus, en liens : ouvrez-les
pour vérifier ce qu'il vous a répondu. Un assistant se relit.

## Poser une bonne question

Décrivez ce que vous cherchez à faire plutôt que l'écran que vous
imaginez. « Je dois prévenir les parents d'une section que la réunion est
annulée » donne une meilleure réponse que « envoi d'e-mails ».

N'écrivez ni nom, ni adresse, ni montant : votre question est transmise
au fournisseur d'IA choisi par l'unité, et rien de tout cela n'est
nécessaire pour obtenir une réponse.

## Ce qu'il advient de vos questions

Votre conversation reste dans votre session : elle disparaît à la
déconnexion et après une heure sans échange. Votre question et les échanges
précédents sont transmis au fournisseur d'IA pour permettre les questions
de suivi. Le contexte de page transmis décrit seulement le type de page,
jamais les identifiants ou jetons de son adresse.

La réponse à une première question, sans historique, peut être réutilisée
pour la même question et le même contexte de page. Le cache ne conserve
pas le texte de la question. Les réponses aux questions de suivi ne sont
pas mises dans ce cache partagé. Le journal conserve uniquement des
compteurs et les sujets consultés.

Le nombre de questions par heure est limité, pour que l'assistant reste
disponible à tout le monde. Si vous atteignez cette limite, la recherche
dans l'aide, elle, continue de fonctionner.
