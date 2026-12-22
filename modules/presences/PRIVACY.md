# Présences — protection des données

Le détail du traitement des données personnelles par le module `presences`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/presences/src/Privacy/PresencesProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

## Ce que le module traite

**Finalité** : Permettre au staff d'une section de noter, réunion par réunion, quels animés étaient présents, afin de repérer un décrochage et d'en parler avec la famille.

**Qui est concerné** : les **animés** d'une section, et eux seuls. La présence des animateurs et des intendants n'est pas suivie.

**Données traitées** :

- Un état par (évènement du calendrier de la section, animé) : présent, excusé, absent ou non renseigné. Une absence de ligne signifie « non renseigné » : rien n'est créé à l'avance.
- Un commentaire libre écrit par le staff au sujet de cet animé ce jour-là (« prévenu jeudi », « rendez-vous médical »). Ce texte porte sur un mineur : il est **chiffré au repos** (AES-256-GCM), déchiffré uniquement au moment de l'affichage, et n'apparaît jamais dans le journal d'audit ni dans un message d'erreur.
- L'identifiant du compte ayant enregistré la dernière modification, et sa date.

**Qui peut les voir** : les animateurs de la section concernée, et les chefs d'unité. Ce droit est recalculé à chaque consultation à partir des fonctions de l'année scoute en cours — un animateur qui quitte la section perd l'accès dès l'import suivant, sans que rien n'ait à être révoqué. **Les familles ne voient jamais ces données**, ni sur la page de leur enfant, ni ailleurs : c'est une appréciation du staff, elle reste au staff, au même titre que les notes internes sur un membre.

**Sortie du site** : un chef ou un animateur de la section peut exporter la section entière au format Excel, commentaires et mots des familles compris, pour préparer une conversation ou un conseil d'unité. Le fichier quitte alors les protections du site et sa diffusion relève de la personne qui l'a téléchargé ; l'export est journalisé sous forme de compteurs, sans aucun nom.

**Base légale** : Intérêt légitime (suivi de la participation des animés et sécurité de l'encadrement — savoir qui était présent lors d'une activité).

## Ce que la famille signale (#1713)

**Finalité** : permettre à la famille de prévenir le staff qu'un animé sera absent à une réunion à venir, et de lui laisser un mot (« arrivera vers 15 h »).

**Données traitées**, dans une table à part (`presences_family_notes`), jamais mélangée à ce que pointe le staff :

- Une absence excusée par la famille, par (réunion, animé), avec le compte qui l'a donnée et sa date. Retirer l'excuse efface aussi son auteur et sa date.
- Un mot libre pour le staff, **chiffré au repos** (AES-256-GCM), limité à 500 caractères, avec le compte qui l'a écrit et sa date. Il n'apparaît jamais dans le journal, qui ne garde que des identifiants, l'action et, pour un refus, sa raison.

**Qui peut les écrire** : un compte lié à l'animé (adresse principale ou secondaire de sa fiche de l'année), pour une réunion du calendrier de la section de cet animé. Ce lien est recalculé à chaque requête : rien n'est à révoquer quand un enfant change de section ou qu'une adresse cesse d'être liée. Les délais (excuser jusqu'à X heures avant la réunion, retirer l'excuse jusqu'à son début, écrire le mot jusqu'à sa fin) sont appliqués par le serveur.

**Qui peut les voir** : la famille de l'animé, et les animateurs de la section et chefs d'unité qui voient déjà la feuille de présence. Le pointage du staff l'emporte toujours sur l'excuse de la famille, sans l'effacer ; la remarque du staff, elle, reste invisible pour la famille. Le staff lit le mot sur la feuille de la réunion et sur la page de l'animé ; l'export Excel de la section reprend l'état (« Excusé ») et, dans une colonne « Mot de la famille » distincte du commentaire du staff, le texte du mot. Une fois téléchargé, ce fichier quitte les protections du site, comme les commentaires du staff ; le journal de l'export compte les mots, sans jamais en reprendre un.

**Ce que la famille voit en retour** : passé le délai pour excuser en ligne, la page « Absences » donne à la famille de quoi prévenir le staff directement — l'adresse e-mail de la section, et elle seule : aucun numéro personnel d'un animateur ne lui est montré.

**Changement tardif** : une excuse, un retrait d'excuse ou un mot ajouté, modifié ou supprimé moins de `family_late_change_notify_hours` heures avant le début (0 : jamais) envoie une notification « Absence signalée par une famille » aux animateurs de la section qui ont un compte, et à eux seuls. Elle donne la section, la réunion et sa date, le nom de l'animé, l'action, son auteur et l'heure, avec un lien vers la feuille. **Le texte du mot n'y figure jamais** (« nouveau mot de la famille ») : une notification s'affiche sur un écran verrouillé et peut partir par e-mail. Un envoi qui échoue n'annule pas ce que la famille a enregistré ; le journal n'en garde que les identifiants.

**Limite** : un compte peut changer une excuse 10 fois par heure et le mot 30 fois, par enfant et par réunion. Le comptage (compte, réunion, enfant, heure) est effacé après 24 heures.

**Base légale** : intérêt légitime (organisation de la réunion et sécurité de l'encadrement).

**Conservation** : comme les présences — avec l'évènement s'il est supprimé du calendrier, et au plus tard avec la fiche du membre. Une copie des données remet l'excuse et le mot en entier : c'est la parole de la famille. L'effacement d'un animé supprime toutes les excuses et tous les mots qui le concernent. L'effacement du seul compte qui les a écrits garde l'excuse et le mot (ils concernent l'enfant), et n'en retire que l'auteur.

## Durées de conservation

- **Présences** : une présence est rattachée à l'**évènement** du calendrier qui l'a vue écrire et à l'identité persistante de l'animé, jamais à son inscription d'une année ; elle survit donc au changement d'année scoute, comme l'évènement lui-même. Elle disparaît avec la fiche du membre — donc au terme de la période d'archivage décrite en section 3.2 — ou avec l'évènement s'il est supprimé du calendrier — que le module Présences soit activé ou non à ce moment-là : un module désactivé garde ses tables, et l'effacement suit l'évènement tant qu'elles existent. Une demande d'effacement adressée à l'unité (section 7) retire les **commentaires** et laisse les états : qu'un animé ait participé à une activité n'est ni un récit ni une appréciation, tandis que ce qui était écrit à côté en était une. Comme les autres demandes décrites en section 7, celle-ci est traitée par l'unité dans le délai qui y est indiqué ; il n'existe pas d'écran qui l'effectue en un clic. Voir la sous-section « Module Présences » en section 2.4.
