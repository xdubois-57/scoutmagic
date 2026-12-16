---
id: courrier-releve
title: Relever une adresse et lire ses erreurs
summary: Ce que vérifie « Vérifier et enregistrer », ce que dit la liste des adresses, et comment lire une erreur de relève.
category: Configuration
role_min: superadmin
discovery: off
question: Pourquoi l'adresse est-elle refusée à l'enregistrement ?
question: Que veut dire l'erreur affichée sur une adresse ?
paths: /config/courrier-entrant
related: courrier-entrant, courrier-dossiers, courrier-unite
---

## La vérification avant d'enregistrer

« Vérifier et enregistrer » ouvre une connexion et lit la liste des
dossiers. Si elle échoue, **rien n'est enregistré** : l'adresse n'est pas
ajoutée, ou garde ses réglages précédents. Les champs restent remplis,
sauf le mot de passe, à retaper.

En modification, un mot de passe laissé vide garde l'ancien — sauf si le
serveur, le port, le chiffrement ou l'adresse change : il faut alors le
saisir de nouveau, car le mot de passe enregistré n'est jamais envoyé à un
autre serveur que celui pour lequel il a été saisi.

La vérification ne lit aucun message et ne touche pas à la date de
dernière relève. Quand elle réussit, la modification est enregistrée et
l'erreur affichée sur l'adresse disparaît : elle portait sur les anciens
réglages. Si la relève suivante échoue encore, la liste le dira.

## La liste des adresses

Chaque adresse dit quand elle a été relevée. En cas d'échec, une phrase
dit ce qui ne va pas : corrigez le réglage avec « Modifier ». Pour
relever tout de suite, sans attendre le prochain passage, utilisez
« Relever le courrier maintenant » dans « Courrier reçu ».

## Lire une erreur de relève

L'erreur dit à quelle étape la relève s'est arrêtée :

- **le serveur n'a pas répondu** : la connexion elle-même n'a pas pu
  s'établir — vérifiez le serveur, le port et que l'hébergement autorise
  les connexions sortantes ;
- **authentification refusée** : le mot de passe a changé, ou ce n'est
  pas un mot de passe d'application ;
- **certificat non vérifié** : vérifiez le nom du serveur et le
  chiffrement ; il n'existe pas d'option pour passer outre ;
- **dossier introuvable** : le dossier nommé n'existe plus sous ce nom
  exact. Ouvrez l'adresse avec « Modifier » : une fois la connexion
  vérifiée, la liste des dossiers le signale (voir
  [les dossiers lus](/aide/courrier-dossiers)), et l'enregistrement le
  retire. Sans JavaScript, l'adresse garde ses dossiers ;
- **une étape après une connexion réussie** (liste des dossiers,
  ouverture d'un dossier, lecture des messages) : les identifiants sont
  bons, c'est le serveur qui a refusé ou coupé. Le nom technique entre
  parenthèses est celui que le support vous demandera.

## Un message trop lourd, ou qui bloque la relève

Un message plus lourd que la « Taille maximale d'un message relevé (Mo) »
(*Configuration > Réglages*, 25 Mo par défaut) n'est pas téléchargé : il
reste dans la boîte, et le journal donne la boîte, le dossier, le numéro du
message et sa taille. Un message dont la lecture a interrompu la relève
trois fois de suite est lui aussi laissé de côté et signalé au journal ;
les messages suivants arrivent normalement.

## Retrouver le diagnostic

Après une relève en échec, consultez **Journal d'événements**, catégorie
« inbound_mail ». Chaque échec manuel y figure avec la boîte concernée,
l'étape, les classes d'erreurs et les codes disponibles. Pour les relèves
automatiques, seul le premier échec ou un changement de cause produit un
événement ; un autre indique le rétablissement.
Si le journal refuse un diagnostic automatique, son écriture est retentée
à la relève suivante si la même panne persiste.

La réponse du serveur, lorsqu'elle est disponible, est limitée à 300
caractères après masquage des identifiants connus, mots de passe, adresses
e-mail et commandes d'authentification. Le débogage IMAP reste désactivé.
Ces diagnostics font aussi partie des archives de support : un secret
inconnu du site, comme un jeton propre au serveur, peut malgré tout
échapper au masquage.
