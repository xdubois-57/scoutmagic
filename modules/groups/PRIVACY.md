# Discussions — protection des données

Le détail du traitement des données personnelles par le module `groups`, pour qui veut aller plus loin que la notice publiée par chaque site. Ce document décrit le logiciel : ce qu'une unité en active, et avec quels prestataires, c'est sa notice qui le dit.

Les faits structurés — finalité, données, base légale, durée — sont déclarés dans `modules/groups/src/Privacy/GroupsProcessingDeclarations.php` : c'est là que la notice les lit. Ce fichier garde le récit, le pourquoi et le comment.

Le texte ci-dessous vient de l'ancienne page « Protection des données » par défaut (`core/View/rgpd_default.html`), déplacé tel quel à l'IT-05 du chantier RGPD (#1672) ; seuls les passages qui contredisaient une décision du chantier ont été corrigés.

## Ce que le module traite

**Finalité** : Permettre aux membres d'une section, et aux membres invités d'un groupe créé par un chef, d'échanger entre eux dans un espace privé propre à l'unité — messages, réponses, photos, vidéos et réactions.

**Données traitées** :

- Le texte des messages et des réponses, rédigé librement par les membres. Il n'est pas chiffré au repos (il ne s'agit pas de données importées mais d'un contenu créé par les membres eux-mêmes) et **peut contenir tout ce qu'un membre choisit d'y écrire**, y compris des informations personnelles le concernant ou concernant quelqu'un d'autre
- L'identité de l'auteur de chaque message et de chaque réponse : le membre au nom duquel il est publié *et* le compte qui l'a réellement écrit (un parent publiant au nom de son enfant apparaît sous les deux) — jamais son adresse email ni son téléphone
- Photos et vidéos jointes aux messages et aux réponses (le droit à l'image s'applique, voir section 2.3), stockées dans un album de galerie propre au groupe et soumis aux mêmes règles de stockage que le module Galerie
- Lien partagé dans un message : l'adresse elle-même, ainsi que le titre, la description et l'image d'aperçu récupérés automatiquement depuis les métadonnées publiques (Open Graph) de la page liée
- Réactions (un emoji parmi six) : le membre et le message concernés
- Signalements : quel membre a signalé quel message ou quelle réponse. **Un signalement n'est jamais révélé à qui que ce soit** — ni à l'auteur du message, ni aux autres membres, ni dans le journal d'audit, qui n'enregistre que des identifiants et jamais le texte concerné

**Qui peut voir quoi** : un groupe est **privé et invisible aux non-membres** — il n'existe ni annuaire, ni groupe public, ni demande d'adhésion. Ses membres sont les membres de la ou des sections liées au groupe pour l'année scoute concernée, plus les membres explicitement invités par un chef. Cette liste est recalculée à chaque consultation : un membre qui quitte une section perd immédiatement l'accès au groupe de cette section, sans qu'aucune suppression n'ait à être faite. Les photos et vidéos du groupe suivent exactement la même règle : elles ne sont accessibles qu'aux membres de ce groupe, jamais depuis la galerie générale de l'unité.

**Modération** : tout membre peut signaler un message ou une réponse. Au-delà d'un seuil configurable de signalements, le contenu est automatiquement masqué pour tout le monde sauf pour les modérateurs du groupe, qui décident ensuite de le rétablir ou de le supprimer. **Le masquage est la seule conséquence automatique : rien n'est jamais supprimé sans décision humaine.** Ces décisions sont journalisées, avec des identifiants uniquement — jamais le texte concerné.

**Vérification automatique par IA (optionnelle, activable par l'administrateur)** : si le module *Connecteur Intelligence Artificielle* est actif, le texte d'un message ou d'une réponse peut être analysé *avant* sa publication pour détecter une attaque personnelle ou un propos irrespectueux, avec une reformulation proposée à son auteur. Seul le texte du message est transmis, jamais l'identité de son auteur ni le contenu du groupe. Un texte refusé n'est jamais enregistré, ni journalisé, ni conservé où que ce soit : il n'est rendu qu'à la personne qui l'a écrit, dans sa propre session, le temps d'un affichage. En cas d'indisponibilité, de dépassement de délai ou d'erreur du service, le message est publié sans vérification — la vérification est un filet de courtoisie, jamais un contrôle bloquant. Voir la section « Module Connecteur Intelligence Artificielle » pour le fournisseur et les transferts concernés.

**Notifications** : un membre est prévenu (dans le site et, s'il l'a autorisé, par notification push) d'un nouveau message dans un de ses groupes, d'une réponse à son message, ou d'une réaction à son message ; un modérateur est prévenu d'un signalement. Ces notifications ne contiennent jamais plus que ce que leur destinataire peut déjà voir dans le groupe, et jamais le texte d'un contenu masqué ou refusé. Aucun email n'est envoyé pour ces évènements.

**Conservation** : trois durées, toutes configurables par l'administrateur et appliquées automatiquement chaque nuit. (1) Un groupe sans aucune activité depuis un certain nombre de mois (12 par défaut) est **archivé**, comme le sont les groupes d'une année scoute terminée et ceux qu'un modérateur archive lui-même : il reste entièrement visible et consultable par ses membres, mais n'accepte plus de nouvelle publication. (2) Un message est **supprimé définitivement** un certain nombre de mois après sa dernière activité (24 par défaut), avec ses réponses, ses réactions, ses signalements, ses photos et l'image de son lien — les fichiers eux-mêmes, pas seulement les données. Un message épinglé n'est jamais supprimé automatiquement. (3) Un groupe archivé est **supprimé intégralement** un certain nombre de mois après la date de son archivage (12 par défaut), quelle qu'en soit la cause, sa galerie comprise ; un groupe de l'année scoute en cours ou d'une année à venir n'est jamais supprimé automatiquement. Aucune de ces durées n'est modifiable groupe par groupe.

**Base légale** : Intérêt légitime (communication interne de l'unité entre ses membres, nécessaire à son organisation et à la vie de ses sections).

## Durées de conservation

- **Discussions** : trois durées distinctes, toutes configurables par l'administrateur — archivage d'un groupe inactif (12 mois par défaut), suppression définitive d'un message après sa dernière activité (24 mois par défaut, un message épinglé étant exempté), et suppression intégrale d'un groupe archivé (12 mois après son archivage par défaut). Voir la sous-section « Module Discussions » en section 2.4 pour le détail.
