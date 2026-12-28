---
id: redirections-url
title: Faire mener un ancien lien à la bonne page
summary: Configuration > Redirections d'URL fait mener une ancienne adresse de ce site, trouvée dans un vieil e-mail ou sur une affiche, à la page qui la remplace. Une page du site l'emporte toujours.
category: Configuration
role_min: superadmin
question: Comment réparer un ancien lien qui répond « page introuvable » ?
question: Pourquoi ma redirection est-elle marquée « Conflit » ?
question: Pourquoi le site refuse-t-il l'ancienne adresse que j'indique ?
paths: /config/redirections
related: pages-de-texte, modules, decouvrir-le-site
---

Un ancien e-mail, une affiche ou un autre site contient parfois un lien
vers une page qui n'existe plus ici. Une redirection fait mener ce lien à
la bonne page.

## Ajouter une redirection

1. Ouvrez **Configuration > Redirections d'URL** et choisissez **Ajouter
   une redirection**.
2. Collez l'ancien lien entier : son chemin et ses paramètres se
   remplissent tout seuls. Vous pouvez aussi les écrire à la main.
3. Gardez seulement les paramètres qui désignent la page, par exemple
   `uuid`. Les autres sont ignorés et ne sont jamais transmis.
4. Indiquez la page de destination, par exemple `/news/12`. Le site
   affiche son titre : vérifiez que c'est la bonne.
5. Choisissez **Enregistrer**, puis essayez l'ancien lien.

Les deux adresses sont sur ce site. Une redirection ne mène jamais vers un
autre site.

## Ce que le site refuse

- **Une adresse déjà prise** : une page du site, celle d'un module même
  désactivé, un fichier. Des paramètres n'y changent rien.
- **Deux redirections pour un même lien.** Pour un même chemin, elles
  doivent porter sur des valeurs différentes d'un même paramètre.
- **Une redirection vers une autre redirection.** Indiquez directement la
  page finale.
- **Un lien privé comme destination**, qui contient un code : tout le
  monde le recevrait.

## Qui peut ouvrir la page

La redirection ne donne aucun droit. Si la page est réservée aux membres,
le visiteur doit d'abord se connecter.

## Les états

- **Active** : l'ancien lien mène à la page. Le site compte les
  utilisations et garde le jour de la dernière, sans rien retenir du
  visiteur. Une redirection qui ne sert plus depuis longtemps peut être
  supprimée.
- **Inactive** : l'ancien lien répond « page introuvable ».
- **Conflit** : une page du site occupe maintenant cette adresse, par
  exemple parce qu'un module vient d'être activé. C'est elle qui
  s'affiche. Changez l'ancienne adresse ou supprimez la redirection.

Si le site n'a plus ce genre de page, par exemple parce que son module a
été désactivé, il l'écrit sous l'état. Il ne remarque pas la suppression
d'un seul article : ouvrez l'ancien lien pour vérifier.
