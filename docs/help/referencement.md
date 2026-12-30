---
id: referencement
title: Référencement
summary: Ce que le site dit de lui-même à Google ou Bing, comment le vérifier et le leur soumettre, et ce que cela ne garantit pas.
category: Configuration
role_min: superadmin
question: Comment faire connaître le site à Google ?
question: Pourquoi une actualité n'apparaît-elle pas dans Google ?
question: Que faire si j'ai mon propre fichier robots.txt ?
related: installation-serveur, reglages, sante-hebergement
---

Le site publie, à côté de ses pages, ce qu'un moteur de recherche a besoin
de savoir. Il faut une seule chose : l'**URL de base**, dans Installation &
serveur. Sans elle, rien de ce qui suit n'est publié, et la ligne
« Référencement » de la page Santé le signale.

## Ce que le site publie

- **Le plan du site**, à l'adresse du site suivie de `/sitemap.xml` :
  l'accueil, les pages libres publiques, les actualités en ligne et
  publiques, la page des locations et chaque bien visible, les
  inscriptions et le calendrier. Jamais une page réservée aux membres, un
  document ni un lien reçu par e-mail.
- **Le fichier robots.txt** généré, qui nomme ce plan.
- **Sur chaque page du plan**, son adresse de référence et une courte
  description. Pour l'accueil, c'est le réglage « Description pour les
  moteurs de recherche » (Paramètres) ou, s'il est vide, une phrase faite
  du nom de l'unité et de sa localité. Pour une page libre ou un bien, ce
  sont les premiers mots de son texte. Pour une actualité, c'est son
  résumé.
- **Une fiche de l'unité** sur l'accueil (nom, logo téléversé, e-mail de
  contact) et une fiche par actualité (titre, dates, image).

## Vérifier et soumettre

Ouvrez l'adresse du site suivie de `/sitemap.xml` : la liste des adresses
doit s'afficher. Soumettez-la ensuite une fois dans Google Search Console
et dans Bing Webmaster Tools, après avoir prouvé que le site est le vôtre.
Ces outils disent ensuite quelles pages sont indexées.

## Une actualité absente

Une actualité n'est proposée que si elle est en ligne, publique, cochée
« Indexer cette page dans les moteurs de recherche », et jusqu'à la date
« Arrêter l'indexation le » incluse. Sinon, elle quitte le plan du site
et le moteur l'oublie à son passage suivant.

## Votre propre robots.txt

Un fichier `robots.txt` déposé par FTP à la racine du site remplace celui
que le site génère. Ajoutez-y la ligne `Sitemap:` suivie de l'adresse du
plan, sinon les moteurs ne le trouvent pas seuls. La page Santé le
vérifie.

## Ce que cela ne garantit pas

Le plan du site est une proposition. Le moteur décide seul s'il indexe une
page, quand, et à quel rang. Une page n'est jamais rendue privée par son
absence du plan : ce qui est réservé l'est par la connexion.
