---
id: regles-serveur-web
title: « Règles du serveur web »
summary: Le contrôle quotidien des fichiers que le serveur web doit refuser, ce que disent ses deux alertes, et quoi demander à l'hébergeur.
category: Configuration
role_min: superadmin
discovery: off
question: Pourquoi le serveur web sert-il des fichiers qu'il devrait refuser ?
question: Que veut dire « le contrôle des règles du serveur web n'a pas pu se faire » ?
question: Comment vérifier que l'hébergeur applique les fichiers .htaccess ?
paths: /config/maintenance
related: alertes-operationnelles, installation-serveur
---

Le site garde des fichiers que personne ne doit pouvoir télécharger : ses
clés, ses sauvegardes, ses journaux. Ce sont les règles du serveur web,
écrites dans les fichiers `.htaccess`, qui les refusent. L'installation les
vérifie une fois ; ce contrôle les revérifie **chaque jour**.

## Ce qui est contrôlé

La tâche planifiée dépose quelques fichiers témoins, au contenu tiré au
hasard, puis les demande au site à son adresse publique, celle de la
configuration. Elle les efface aussitôt après. Sont demandés :

- un fichier ordinaire, qui **doit** être servi : sans lui, le reste ne
  prouve rien ;
- un fichier caché et `error_log`, le journal d'erreurs PHP, à la racine
  du site ;
- dans l'arborescence unique, un fichier et un fichier PHP du dossier
  `storage/`, où arrive tout ce qui est envoyé au site.

Un vrai `error_log`, ou le journal d'erreurs du site sous `storage/logs/`,
est demandé tel quel : ses premiers octets sont lus sur le serveur pour
comparer, sans être modifiés ni effacés ni envoyés. Aucune redirection
n'est suivie, et l'alerte nomme les témoins servis sans leur contenu.

## « Le serveur web sert des fichiers qu'il devrait refuser »

Un témoin a été servi : n'importe qui peut télécharger les fichiers de
même nature. Le plus souvent, l'hébergeur n'applique plus les fichiers
`.htaccess`, après une migration ou un changement de réglage. Demandez-lui
d'autoriser leurs règles (réglage `AllowOverride All`) pour le dossier du
site. L'alerte s'éteint d'elle-même au contrôle suivant qui ne trouve plus
rien.

## « Le contrôle des règles du serveur web n'a pas pu se faire »

Le site n'a pas pu se joindre lui-même, ou n'a pas retrouvé le fichier
témoin qui devait être servi. La raison est donnée avec l'alerte :

- **adresse non renseignée ou incorrecte** : vérifiez l'adresse du site
  dans sa configuration ;
- **adresse injoignable** : certains hébergeurs empêchent le serveur
  d'appeler sa propre adresse ; demandez-leur de l'autoriser ;
- **autre réponse que le témoin** : l'adresse mène ailleurs, ou redirige ;
- **témoin non écrit ou sans réponse** : le contrôle est incomplet.

Tant que le contrôle ne peut pas se faire, rien ne dit si les fichiers
privés sont encore protégés.
