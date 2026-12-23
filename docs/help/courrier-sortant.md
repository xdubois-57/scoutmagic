---
id: courrier-sortant
title: Par où partent les e-mails du site
summary: Chaque voie — connexion, notifications, publipostages — a sa liste de fournisseurs. Désactivez un relais gratuit dans la voie « Masse » : un publipostage ne consommera plus le quota de vos liens de connexion.
category: Configuration
role_min: superadmin
question: Pourquoi un publipostage empêche-t-il les liens de connexion de partir ?
question: Pourquoi les e-mails du site ne partent-ils plus ?
question: Comment ajouter un deuxième fournisseur d'envoi ?
question: À quoi sert la cadence d'un fournisseur ?
paths: /config/courrier-sortant, /config/courrier-sortant/acheminement, /config/courrier-sortant/fournisseurs, /config/courrier-sortant/fournisseurs/nouveau, /config/courrier-sortant/fournisseurs/*
related: courrier-sortant-pannes, courrier-sortant-acheminement, courrier-sortant-authentification, installation-serveur, config-emails, adresses-email
---

Le site envoie du courrier pour trois raisons très différentes : vous
connecter, vous prévenir, et écrire aux familles. La page « Courrier
sortant » dit par où chacun passe.

## Un fournisseur suffit pour commencer

Un **fournisseur** est un relais qui accepte vos messages et les remet.
Sur sa fiche : nom, serveur, port et identifiants, ceux-ci conservés
chiffrés hors de la base de données. Le **mot de passe** ne vous est
jamais réaffiché — laissez le champ vide pour garder celui qui est
enregistré. L'**identifiant**, lui, reste visible : sans cela vous ne
sauriez pas quel compte sert.

L'**envoi local** est toujours présent, en bas de liste : le serveur
expédie lui-même, sans relais. Il ne se supprime pas, seulement se
désactive ou se déplace. Gardez-le en dernier recours : beaucoup
d'hébergeurs bloquent la sortie, et la réputation de leur adresse IP ne
vous appartient pas.

## Trois voies, trois chaînes

Chaque voie a sa liste ordonnée de fournisseurs : on essaie le premier
actif, puis le suivant s'il échoue ou a atteint son quota du jour.

- **Authentification** — les liens de connexion, la réinitialisation du
  mot de passe, les confirmations d'adresse.
- **Transactionnel** — les notifications, les alertes, les accusés de
  réception.
- **Masse** — les publipostages, et rien d'autre.

Dans « Acheminement », le tableau « Ordre des relais » les montre sur sa
dernière ligne, « Tous les autres ». Son crayon ouvre l'ordre par
défaut : les flèches déplacent un fournisseur, « Actif » l'allume ou
l'éteint. Une voie garde toujours **au moins un fournisseur actif** :
vider « Authentification » laisserait tout le monde à la porte du site,
vous compris.

C'est ici que se règle le problème le plus courant : un publipostage de
quatre cents messages épuise d'un coup le quota d'un relais gratuit.
Désactivez ce relais dans la voie « Masse » et le publipostage ne peut
plus consommer le quota dont dépendent vos liens de connexion.

Les lignes au-dessus sont les **exceptions** : pour une famille de
messagerie ou un domaine précis, un autre relais passe en tête. Voir
« Les exceptions d'acheminement par destinataire ».

## La cadence, et ce qu'elle ne fait pas

Derrière « Avancé », chaque fournisseur porte une cadence — tant de
messages toutes les tant de minutes — et un quota journalier. La cadence
ne s'applique qu'à la voie « Masse ». Une notification ou un lien de
connexion part immédiatement : un lien n'a qu'un quart d'heure à vivre,
il ne peut pas attendre le prochain créneau d'un lot.

Quand une voie bascule sur le fournisseur suivant, elle adopte **sa**
cadence et **son** quota, jamais ceux du précédent.

Cochez « Déléguer la signature DKIM au fournisseur SMTP » seulement si ce
relais signe lui-même pour votre domaine.

Quand un fournisseur tombe ou qu'un message ne peut pas partir : voir
« Quand le courrier ne part plus ».

> Un message classé en indésirables n'apparaît nulle part sur cette page :
> il a été accepté. Les compteurs disent ce qui est parti, pas ce qui a
> été lu.
