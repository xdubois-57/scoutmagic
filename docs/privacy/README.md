# Protection des données — le détail, module par module

Ce document décrit le logiciel ScoutMagic, **tous modules confondus**. Il ne dit pas ce que fait un
site en particulier : chaque unité n'active qu'une partie des modules, avec ses propres prestataires,
et c'est la notice publiée sur son site, à l'adresse `/rgpd`, qui le dit. La notice renvoie ici, à
la version du logiciel installée, pour qui veut aller plus loin.

## Comment ces documents sont faits

- **La notice** est courte et se remplit d'elle-même : nom de l'unité, adresse de contact, modules
  actifs, prestataires réellement configurés, durées en vigueur. Elle est produite par
  `Core\Privacy\Notice\PrivacyNotice` à partir des déclarations ci-dessous.
- **Les faits structurés** — finalité, personnes concernées, données, base légale, durée de
  conservation — sont déclarés en code par chaque module (`Core\Privacy\ProcessingDeclarationProvider`,
  dans `src/Privacy/` du module) et par le cœur (`core/Privacy/CoreProvider/CoreProcessingDeclarations.php`).
  C'est la seule source de ces faits : la notice et, plus tard, le registre les lisent là.
- **Le récit** — le pourquoi et le comment, ce qui ne tient pas dans une déclaration — est dans les
  fichiers listés ici. Ils reprennent le contenu de l'ancienne page « Protection des données » par
  défaut, section par section.
- **L'inventaire** ([`inventory.md`](inventory.md)) est le relevé table par table qui a servi à
  écrire les déclarations, avec ses décisions (D1 à D8).

## Le cœur du site

- [Le cœur du site](core.md) — comptes, membres, photos, documents, connexion et sécurité,
  messagerie, sauvegardes, droits des personnes.

## Les modules

| Module | Identifiant | Détail |
|---|---|---|
| Actualités | `news` | [`modules/news/PRIVACY.md`](../../modules/news/PRIVACY.md) |
| Attestations | `attestations` | [`modules/attestations/PRIVACY.md`](../../modules/attestations/PRIVACY.md) |
| Bannière | `banner` | [`modules/banner/PRIVACY.md`](../../modules/banner/PRIVACY.md) |
| Calendrier | `calendar` | [`modules/calendar/PRIVACY.md`](../../modules/calendar/PRIVACY.md) |
| Camps | `camps` | [`modules/camps/PRIVACY.md`](../../modules/camps/PRIVACY.md) |
| Cotisations | `fees` | [`modules/fees/PRIVACY.md`](../../modules/fees/PRIVACY.md) |
| Courrier entrant | `inbound_mail` | [`modules/inbound_mail/PRIVACY.md`](../../modules/inbound_mail/PRIVACY.md) |
| Covoiturage | `covoiturage` | [`modules/covoiturage/PRIVACY.md`](../../modules/covoiturage/PRIVACY.md) |
| Discussions | `groups` | [`modules/groups/PRIVACY.md`](../../modules/groups/PRIVACY.md) |
| Documents officiels | `official_documents` | [`modules/official_documents/PRIVACY.md`](../../modules/official_documents/PRIVACY.md) |
| Encadrement | `leadership` | [`modules/leadership/PRIVACY.md`](../../modules/leadership/PRIVACY.md) |
| Envoi de mails | `mass_mail` | [`modules/mass_mail/PRIVACY.md`](../../modules/mass_mail/PRIVACY.md) |
| Finances | `finance` | [`modules/finance/PRIVACY.md`](../../modules/finance/PRIVACY.md) |
| Fréquentation | `usage_stats` | [`modules/usage_stats/PRIVACY.md`](../../modules/usage_stats/PRIVACY.md) |
| Inscriptions | `registration` | [`modules/registration/PRIVACY.md`](../../modules/registration/PRIVACY.md) |
| Intelligence artificielle | `llm_connector` | [`modules/llm_connector/PRIVACY.md`](../../modules/llm_connector/PRIVACY.md) |
| Locations | `rental` | [`modules/rental/PRIVACY.md`](../../modules/rental/PRIVACY.md) |
| Migration de données | `data_migration` | [`modules/data_migration/PRIVACY.md`](../../modules/data_migration/PRIVACY.md) |
| Photos et vidéos | `gallery` | [`modules/gallery/PRIVACY.md`](../../modules/gallery/PRIVACY.md) |
| Présences | `presences` | [`modules/presences/PRIVACY.md`](../../modules/presences/PRIVACY.md) |
| Réseaux sociaux | `social` | [`modules/social/PRIVACY.md`](../../modules/social/PRIVACY.md) |
| Rétrospectives | `retro` | [`modules/retro/PRIVACY.md`](../../modules/retro/PRIVACY.md) |
| Statistiques | `member_stats` | [`modules/member_stats/PRIVACY.md`](../../modules/member_stats/PRIVACY.md) |
| Téléphone d'urgence | `sos_staff` | [`modules/sos_staff/PRIVACY.md`](../../modules/sos_staff/PRIVACY.md) |
| Trombinoscope | `trombinoscope` | [`modules/trombinoscope/PRIVACY.md`](../../modules/trombinoscope/PRIVACY.md) |

Trois modules n'ont pas de fichier, parce que l'ancienne page n'en disait rien : `support_dashboard`
(le tableau de bord du support, utilisé sur l'installation de l'équipe ScoutMagic) et `test_tools`
(les outils d'une installation de test), dont la déclaration suffit, et `documents` (les documents
de l'unité à partager : règlement, charte, liste de matériel), qui ne déclare aucun traitement de
données personnelles.

## Tenir ces documents à jour

La règle est dans `AGENTS.md`, § « RGPD — documenting what the site processes » : la déclaration du
module est obligatoire et vérifiée par un test ; son fichier `PRIVACY.md` est complété quand il y a
quelque chose à expliquer ; la notice ne change que pour une nouvelle catégorie de données, de
finalité ou de destinataire.
