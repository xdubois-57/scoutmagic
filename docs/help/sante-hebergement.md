---
id: sante-hebergement
title: Santé de l'hébergement
summary: Configuration > Maintenance vérifie ce dont le site dépend chez l'hébergeur. Sans tâche cron, ni sauvegarde, ni rappel, ni notification, et aucune erreur ne le signale : la page dit quoi demander.
category: Configuration
role_min: superadmin
question: Comment savoir si la tâche cron du site tourne ?
question: Que demander à mon hébergeur quand une fonction ne marche pas ?
paths: /config/maintenance
related: securite-hebergement, mises-a-jour, actions-planifiees, installation-serveur
---

La maintenance du site est rangée en six pages, reliées par les onglets
en haut de l'écran. Celle-ci est la première.

Au-dessus, une boîte contrôle chaque semaine les versions et les failles
de sécurité connues : voir l'aide « Mises à jour et sécurité de
l'hébergement ».

## Une ligne par dépendance

Chaque ligne dit trois choses : si l'élément répond, ce qui cesse de
marcher sans lui, et — quand il manque — ce qu'il faut demander à votre
hébergeur.

- **Tâche cron** — le site a besoin que l'hébergeur le réveille
  régulièrement. Sans elle, rien ne se passe en dehors des visites : ni
  sauvegarde automatique, ni mise à jour, ni rappel, ni notification, et
  aucune erreur ne le signale. Si elle n'a jamais été détectée, ou plus
  depuis un moment, la page affiche la ligne exacte à ajouter dans la
  rubrique « Tâches planifiées » ou « Cron ». Le mot `php` au début de la
  ligne est obligatoire. En orange, ses passages s'interrompent avant la
  fin : voyez le journal.
- **Fichiers d'installation** — `bootstrap.php` et `token.php` ne
  servent qu'à l'installation. La ligne nomme celui qui reste :
  supprimez-le par FTP.
- **Exécution de commandes**, deux lignes : le PHP qui répond aux
  visiteurs et celui du cron peuvent avoir des droits différents. La
  vidéo et la compression des PDF dépendent du cron, qui les vérifie
  toutes les dix minutes ; avant, l'état est « pas encore vérifié », pas
  « absent ». La ligne du PHP web est neutre si le cron fonctionne.
- **ffmpeg et ffprobe** — sans eux, la galerie et les groupes refusent
  les vidéos. La ligne recopie l'erreur exacte à transmettre.
- **Compression des PDF** — vérifiée par le cron ; sans outil, les PDF ne
  sont pas compressés, sans rien refuser.
- **Lecture isolée des PDF reçus** — sans elle, un PDF piégé reçu par
  e-mail peut arrêter un passage du cron.
- **Lecture des PDF scannés** — vérifiée par le cron : il faut la
  commande `timeout`, Ghostscript et l'extension Imagick. Sans eux, un
  PDF reçu sans texte (un scan) n'est pas transformé en image, donc pas
  lu par l'IA, et son justificatif se classe à la main. C'est voulu : un
  rendu qu'on ne peut pas arrêter pourrait retenir tout le cron.
- **Ghostscript (PHP du site)** — sans lui, la copie PDF d'un contrat
  de location est contresignée sans ses annotations, après confirmation.
- **Chiffrement des archives** — sans lui, la sauvegarde complète et la
  sauvegarde portable sont indisponibles.
- **libsodium** — sans elle, les sauvegardes portables se chiffrent
  moins solidement (ligne orange).
- **GD** — sans elle, aucune image n'est transformée (vignettes, icônes
  de l'application, photos de section).
- **Courrier entrant (IMAP)** — les extensions de la relève du courrier.
- **PHP, base de données, écriture dans `storage/`** — la version de PHP,
  le moteur et la version de la base, et la possibilité d'enregistrer
  des fichiers.

## Ce que la page ne montre pas

L'espace disque est sur Configuration › Stockage ; l'état des mises à
jour automatiques, sur la page Mise à jour.

## Une migration restée incomplète

Si une mise à jour a dû abandonner une modification de la base de
données, un bandeau rouge le signale en haut de chacune des pages de
maintenance, avec les instructions concernées. Il disparaît de lui-même
dès qu'une migration suivante se termine sans erreur.
