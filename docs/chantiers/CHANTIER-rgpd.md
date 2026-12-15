# Chantier — RGPD : notice, registre, demandes et effacement

Roadmap d'exécution en **12 itérations séquentielles**, issue **#1672**. Traite-les dans l'ordre.
N'entame pas la suivante avant que la précédente soit fusionnée sur `main`.

Elle remplace **#724** (RGPD Partie 1), **#740** (RGPD Partie 2), **#1471** (purge des anciens
membres) et l'ancienne roadmap `CHANTIER-rgpd-acceptations.md` (#626, jamais réalisée), dont elle
reprend le contenu utile. Elle ferme aussi **#616** en chemin. Voir « Clôture ».

Relevé sur `main` `3fb9002`.

**Limite.** L'analyse juridique de ce fichier vient d'une revue du code et des textes, pas d'un
juriste. Les « Points juridiques à faire valider » sont à confirmer, par exemple auprès de la
fédération, avant qu'une unité publie la notice en production ; ils ne bloquent pas les itérations.

---

## Le besoin

1. **Une page RGPD qu'on peut lire.** Celle d'aujourd'hui fait 32 500 mots et contient des mentions
   légales fausses ou manquantes.
2. **Tenir ce que la page promet.** Elle annonce une suppression des anciens membres que rien ne
   fait.
3. **Pouvoir répondre à une personne** qui demande ses données ou leur effacement, dans le mois.
4. **Savoir ce que le site traite**, module par module, sans le réécrire à la main à trois endroits.

## Ce que le code fait aujourd'hui

- **La page** est un fichier statique, `core/View/rgpd_default.html`, de 32 500 mots et 228 Ko.
  ARCHITECTURE.md §8.7ter la mesurait à 135 Ko. Les modules en font 55 % ; Locations pèse 4 100
  mots, Inscriptions 3 000, Courrier entrant 2 500.
- **Elle décrit tout, actif ou non.** `PageController::rgpd()` sert le fichier tel quel en mode
  `default`. Une unité sans Locations publie quand même sa section.
- **Trois modes** (`rgpd_generation_mode`) : `default`, `custom`, `ai`. Le texte des deux derniers
  vit dans l'entrée modifiable `rgpd.text`.
- **Le prompt de génération par IA** (`RgpdContentService::buildSystemPrompt()`) fait 18 000 mots
  et une soixantaine de règles numérotées. Il embarque en plus le fichier entier. Plusieurs règles
  imposent des mentions fautives : règle 2 « Acceptation par participation », règle 4 « Photos et
  consentement », règle 7 « Délai raisonnable bénévoles », règle 13 « Conservation 5 ans ».
- **Une trentaine de fichiers de test** épinglent environ 280 assertions sur la page et le prompt,
  dont les `*RgpdCoverageTest`. Trois tests d'architecture s'appuient sur le fichier :
  `EncryptedCoreColumnsAreAccountedForTest`, `ExternalSourcesAreRegisteredTest`
  (`DEFAULTS_READ_LIVE`), `CrossReferenceResolutionRatchetTest`.
- **AGENTS.md** impose de compléter la page à chaque donnée, module ou flux sortant (§ « RGPD page
  maintenance » et § « a new outbound flow is a documentation change »). C'est ce qui la fait
  grossir.
- **Les sous-traitants** sont déjà déclarés par les modules, depuis leur configuration réelle, par
  `Core\Module\SubProcessorProvider`. Aujourd'hui ce crochet ne nourrit que le prompt.
- **« J'accepte la politique »** est une case à trois endroits de `auth/login.html.twig`, lue par
  `AuthController::hasRgpdConsent()`, qui bloque la connexion sans rien enregistrer. Le formulaire
  public d'inscription a la sienne (`rgpd_accepted`).
- **Le texte n'est archivé nulle part**, et la date affichée en mode `default` est le `filemtime()`
  du fichier, donc la date du dernier déploiement.
- **La location hache un texte vide.** `RentalRequestController::privacyText()` lit une clé que
  rien n'écrit ; toutes les réservations portent `privacy_version = e3b0c44298fc`.
- **Rien n'efface une personne.** Aucun `DELETE` sur `members`, `member_years` ni `user_accounts` :
  même la fusion de doublons ne supprime rien, elle repointe les clés étrangères et marque la ligne
  absorbée (`merged_into_member_id`). Les purges existantes visent des objets (imports,
  notifications, groupes, réservations), jamais une personne.

### Où sont les données personnelles — point de départ de l'IT-01

Tables par zone, comptées par script sur les `schema.sql`. « Réf. membre » : la table porte
`member_id`, `member_year_id` ou `owner_member_id`. « Réf. compte » : une colonne de compte ou
d'auteur. Ce tableau amorce l'inventaire ; il ne le remplace pas.

| Zone | Tables | Réf. membre | Réf. compte | Avec colonnes chiffrées |
|---|---|---|---|---|
| cœur | 78 | 15 | 34 | 19 |
| rental | 30 | 1 | 5 | 8 |
| groups | 19 | 6 | 5 | 0 |
| mass_mail | 16 | 2 | 5 | 4 |
| finance | 15 | 2 | 9 | 5 |
| registration | 13 | 4 | 4 | 6 |
| inbound_mail | 9 | 0 | 3 | 4 |
| camps | 8 | 0 | 0 | 3 |
| support_dashboard | 8 | 0 | 0 | 4 |
| fees | 5 | 1 | 2 | 1 |
| news | 5 | 1 | 3 | 2 |
| calendar, covoiturage, retro, social, sos_staff | 4 chacun | 0 à 1 | 0 à 3 | 1 à 3 |
| attestations, gallery | 3 chacun | 0 à 2 | 1 à 2 | 0 à 1 |
| data_migration, documents, presences, llm_connector, test_tools | 2 chacun | 0 à 1 | 0 à 2 | 0 à 1 |
| official_documents, leadership, banner, trombinoscope, usage_stats | 1 chacun | 0 à 1 | 0 à 1 | 0 à 1 |

Plusieurs modules tiennent des données personnelles sans référence à un membre : le locataire
d'une réservation, l'expéditeur d'un courrier reçu, le demandeur d'une inscription, un contact
externe d'une liste de diffusion. L'inventaire doit les trouver par leur contenu, pas par leurs
clés.

---

## Analyse juridique

### Ce que les articles 13 et 14 exigent de la notice

| Exigence | État actuel |
|---|---|
| Identité et coordonnées du responsable | À corriger |
| Coordonnées du délégué à la protection des données, s'il y en a un | Absent |
| Finalités et base légale de chaque traitement | Présent ; bases à revoir |
| Intérêts légitimes poursuivis | Présent |
| Destinataires ou catégories de destinataires | Présent, trop détaillé |
| Transferts hors EEE et garanties | Présent ; manque le moyen d'en obtenir copie |
| Durée de conservation ou critères | Présent, en partie faux |
| Droits des personnes | Présent et correct |
| Retrait du consentement | Présent |
| Réclamation auprès de l'Autorité de protection des données | Présent ; ajouter les coordonnées |
| Caractère obligatoire ou facultatif des données | Absent |
| Existence de décisions automatisées | Absent |
| Source des données non collectées auprès de la personne | Présent, dispersé |
| Mineurs | Absent |

L'article 12 veut en plus une information « concise, transparente, compréhensible et aisément
accessible ». Le registre des traitements (article 30) est un autre document, détaillé et interne.
La page actuelle est un registre publié comme une notice.

### Ce qui sort de la notice sans risque

Aucun de ces éléments n'est exigé : formation des animateurs (1.4), logiciel et dépendances (1.5),
GitHub et contrôle de l'hébergement (1.6, 1.7), détail de la sécurité (6.1 à 6.5), paraphrase de
l'article 28 (4.3), détail champ par champ des modules, les 28 lignes de durées, les sections
techniques 2.9 à 2.15. Rien n'est jeté : ce contenu va dans les fichiers par module (IT-05).

---

## Les décisions — **Décidé**

| Sujet | Décision |
|---|---|
| Responsable du traitement | « L'unité scoute [nom], représentée par son Staff d'unité », avec l'adresse de contact écrite dans la page (`site_name`, `contact_email`). Jamais une personne physique, jamais ScoutMagic. |
| Photos | **Intérêt légitime** pour le partage dans les espaces réservés, avec droit d'opposition et retrait sur demande. **Accord** pour toute publication publique. La page ne promet aucune case que le site n'a pas. Une case obligatoire à l'inscription ne vaudrait pas consentement (articles 4.11 et 7.4). |
| Fiche santé | Consentement explicite (article 9.2.a). Déjà livré par #1671. |
| « Acceptation de la politique » | Supprimée. Une notice informe. Les cases deviennent « J'ai pris connaissance de la politique de protection des données ». |
| Délai de réponse | Un mois, prolongeable de deux mois si la demande est complexe, la personne en étant informée dans le premier mois. Plus de « dans la mesure de nos moyens ». |
| Violations de données | Une phrase dans la notice, sans module ni registre d'incidents : « En cas de violation de données devant être notifiée, l'unité en informe l'Autorité de protection des données dans les meilleurs délais et, si possible, dans les 72 heures après en avoir pris connaissance. » |
| Anciens membres | La purge est livrée **avant** la notice (IT-04), pour que la durée annoncée soit vraie dès la sortie. |
| Notice | **Vivante tant qu'elle n'est pas modifiée** : elle se remplit avec les modules actifs et les sous-traitants réels. Dès que l'unité la modifie, le texte devient le sien ; « Réinitialiser » revient à la notice vivante. |
| Modes | Les trois modes disparaissent. Un seul document courant, toujours modifiable. |
| Génération par IA | **Gardée et revue.** Une action « Personnaliser avec l'IA », jamais un mode ; son résultat est proposé à la relecture et reste modifiable. |
| Détail des traitements | **Dans le dépôt, pas dans le site** : un fichier Markdown par module, un pour le cœur, un sommaire. La notice y renvoie, à la version installée. |
| Une seule source par fait | Les faits structurés (finalité, données, base légale, durée, destinataires) vivent dans la **déclaration en code** de chaque module. Le fichier Markdown garde le récit : le pourquoi et le comment. |
| Accès | Tout l'espace Configuration › RGPD reste **`superadmin`**. Là où #724 écrivait « Staff d'unité », lire superadmin. |
| Prise de connaissance | Chaque connexion enregistre la version dont la personne a pris connaissance, visible sur la fiche du membre. **Ni liste filtrable, ni e-mail de rappel** : la case est présentée à chaque connexion. |
| Versions de la politique | Chaque texte publié est archivé et servi à `/rgpd/{version}`. Un changement de faits de la notice vivante crée une version. |
| Effacement | Jamais un bouton global. Assisté : le superadmin voit ce qui sera supprimé, anonymisé ou conservé, et pourquoi, avant d'exécuter. |
| Statistiques | Ce qui survit à un effacement est réellement anonymisé (agrégats), jamais une fiche pseudonymisée. |
| Règle de documentation | Obligatoire : la déclaration du module, vérifiée par un test. Le fichier du module est complété quand il y a quelque chose à expliquer. La notice ne change que pour une nouvelle catégorie de données, de finalité ou de destinataire. |

### Ce qui n'est pas demandé

- un bouton « supprimer toutes mes données » ;
- un module de gestion des violations de données ;
- une checklist qui déciderait si l'unité a besoin d'un délégué ou d'une analyse d'impact ;
- un nouveau système de rectification : Desk et les écrans existants le font ;
- un e-mail automatique à la modification du registre ou de la politique ;
- une nouvelle prise de connaissance forcée à chaque modification de la politique ;
- une entrée RGPD dans le menu de l'Espace chefs d'U ;
- une refonte de la page Paramètres : les réglages nouveaux s'y ajoutent par le mécanisme habituel ;
- une case de droit à l'image dans le formulaire d'inscription ;
- une demande créée par un membre ou un parent depuis son espace : le superadmin la saisit après
  l'avoir reçue.

---

## Conventions de travail

**Avant d'écrire la moindre ligne**, lis intégralement `README.md`, `ARCHITECTURE.md`,
`SECURITY.md`, `AGENTS.md`, `CONTRIBUTING.md`, `design.md` et `docs/module-development.md`. Ils
priment sur ce fichier sur toute règle générale ; si tu découvres qu'ils décrivent une réalité que
le code contredit, **mets-les à jour dans la même PR**.

- Une itération = une branche, une PR. **Corrige #1672** sur la dernière seulement ; les autres
  écrivent « Fait avancer #1672 (IT-nn) ».
- **Relis d'abord ce fichier contre le code.** Il a été relevé sur `3fb9002` ; une hypothèse qui ne
  tient plus se corrige ici, dans la PR de l'itération.
- Tests obligatoires : PHPUnit, PHPStan, et `npm run typecheck` + Vitest dès que tu touches
  `public/assets/js/`. Couverture RBAC explicite sur chaque nouvelle route de `/config/rgpd/*` :
  autorisée à `superadmin`, refusée à `admin`. Les routes publiques de la notice (`/rgpd`,
  `/rgpd/{version}`) restent accessibles sans connexion, ce qu'un test prouve aussi ; la carte de
  la fiche membre (IT-06) garde le rôle de sa page, `admin`.
- Toute requête qui repose sur le moteur (index unique rattrapé en 23000, suppression en cascade,
  longueur de colonne) a sa classe `…OnMysqlTest` sur `Tests\UsesProductionEngine`.
- **Ce chantier supprime des données.** Toute écriture destructrice est dans une transaction, a un
  aperçu qui compte ce qu'elle touchera, et un test qui prouve qu'elle ne touche rien d'autre.
- Code, commentaires, identifiants, tables et colonnes en anglais ; interface, commits et PR en
  français. Les fichiers `PRIVACY.md` sont lus par des familles : leur contenu est en français.
- Chaque page vue par un utilisateur livre son sujet d'aide dans la même PR (`docs/help/`).
- Aucun nom, aucune adresse dans le journal, les messages d'erreur ou les traces : identifiants
  internes seulement (ARCHITECTURE.md §8.6). Cela vaut d'autant plus pour une demande d'effacement.
- Un problème réel que tu décides de ne pas corriger devient une issue GitHub, jamais un
  commentaire de PR.
- Tu avances seul : les itérations s'enchaînent **sans attendre le mainteneur**. L'IT-01 et l'IT-05
  se terminent par un **compte rendu au mainteneur**, qui n'est pas bloquant. Seule une ambiguïté
  réelle (un choix que ni ce fichier ni le code ne tranche, et qui change ce que les familles voient
  ou ce qui est effacé) lui est posée ; elle porte une réponse par défaut, appliquée tant qu'il ne
  dit rien. Là où ce fichier propose une valeur, prends-la.

---

## IT-01 — Inventaire et analyse

**Aucun code.** Le livrable est un document, `docs/privacy/inventory.md`, et une mise à jour de ce
fichier. **Compte rendu au mainteneur**, non bloquant : l'IT-02 démarre sur les décisions de
l'inventaire, et les ambiguïtés de sa section 6 s'appliquent avec leur réponse par défaut.

### Résultat (livré)

`docs/privacy/inventory.md` tient l'inventaire table par table, les fichiers hors base, et les
décisions D1 à D8 que les itérations suivantes appliquent :

- **D1** — Un ancien membre n'a plus de ligne `member_years` dans une année scoute non terminée ; le
  délai part de la `end_date` de sa dernière année. Le marquage de départ n'est qu'une prévision.
- **D2** — 5 ans, réglage du cœur `privacy_former_member_retention_years`, retombée sur 5 si la
  valeur est illisible. Un compte vit tant qu'une fiche conservée porte son adresse (ou qu'il est
  superadmin), sinon 5 ans après sa dernière connexion.
- **D3** — Trois comptages agrégés par année scoute (effectifs, pyramide, ancienneté), seuil de 5,
  une case trop petite fusionnée dans son niveau supérieur.
- **D4** — Deux interfaces (décrire ; fournir et effacer), déclarées dans `module.json` et
  instanciées par le cœur.
- **D5** — Demandes closes gardées 3 ans.
- **D6** — Le journal n'est pas réécrit ; il s'éteint à sa propre durée.
- **D7** — Les sauvegardes se comptent en exemplaires ; l'IT-04 rejoue les effacements après une
  restauration.
- **D8** — Pas de durée nouvelle pour ce qui part avec la personne.

Hypothèses corrigées par l'inventaire : Finances conserve **5** ans et non 7 ; un compte n'est
**jamais** supprimé aujourd'hui ; les réponses de réinscription n'ont aucune durée ; la suppression
d'un créateur de groupe emporte tout le groupe (`modules/groups/schema.sql:99`).

### À faire

Pour le cœur et pour chaque module, table par table :

- quelles données personnelles sont détenues, et sur qui (membre, parent, animateur, locataire,
  expéditeur d'un courrier, contact externe) ;
- la finalité, la base légale, la source, les destinataires ;
- la durée de conservation réelle : la tâche ou le réglage qui l'applique, avec `fichier:ligne`.
  Une durée sans tâche est notée « non appliquée » ;
- le sort de chaque donnée à l'effacement : **supprimée**, **anonymisée**, ou **conservée** avec la
  raison (obligation comptable, preuve d'un contrat, sécurité) et la durée ;
- ce qui est utile aux statistiques, et sous quelle forme agrégée.

Et, en propre :

- **La définition d'un « ancien membre »** et le point de départ du délai : dernière année scoute
  active, marquage de départ (`Core\Member\DepartureService`), autre.
- **La durée par défaut** de conservation après le départ, et le réglage qui la porte. La page
  actuelle dit 5 ans ; à confirmer ou à changer.
- **Les statistiques à garder** : année scoute, section, tranche de naissance, ancienneté. Fixer le
  seuil sous lequel une combinaison n'est pas conservée, pour qu'une petite section ne permette pas
  de reconnaître quelqu'un.
- **La forme du contrat de l'IT-02**, confrontée à trois modules très différents : `presences`
  (simple), `finance` (obligations comptables), `inbound_mail` (données de tiers).
- **Les durées du tableau de la notice** (IT-05), recoupées une à une.
- **La durée de conservation des demandes closes** (IT-10) : assez pour prouver que l'unité a
  répondu, pas davantage.

### Pièges

- **Une fiche fusionnée.** Depuis #1462, chaque module suit la fusion par un
  `Core\Member\Duplicate\MemberMergeListener`, ou déclare ce qu'il laisse. Ce qui a été fusionné
  avant, et ce qu'un module déclare laisser, peut rester sous l'identifiant absorbé : effacer une
  personne, c'est effacer aussi cela. Ce crochet est un modèle pour le contrat de l'IT-02.
- **Le compte n'est pas le membre.** Un parent a un compte et aucun `member_id` ; un compte peut
  être lié à plusieurs enfants. L'inventaire distingue les deux.
- **Les sauvegardes** contiennent les données effacées jusqu'à leur propre expiration. La notice
  doit pouvoir le dire en une phrase.
- **La désinscription des envois groupés** est gardée sous forme d'empreinte, exprès : l'effacer
  ferait réécrire à quelqu'un qui a dit non.
- **Le journal** ne porte que des identifiants. Décider s'il est purgé, ou si l'identifiant d'une
  personne effacée y reste comme un numéro qui ne mène plus à rien.
- **Finances.** La purge des mouvements effaçait les imputations (#1442, corrigé). L'effacement
  d'une personne ne doit pas rejouer ce défaut.

---

## IT-02 — Le contrat RGPD des modules

### Résultat (livré)

Le contrat est dans `core/Privacy/`, tel que D4 l'a fixé :

- **Les deux interfaces** `ProcessingDeclarationProvider` et `PersonalDataProvider`, et leurs
  valeurs : `ProcessingDeclaration` (avec `RetentionRule`, qui retombe sur sa durée par défaut et
  jamais sur zéro, et dit `enforced: false` tant que rien ne purge), `PersonalDataExport`,
  `ErasurePreview` (lignes supprimer / anonymiser / conserver, compte `null` possible, raison
  obligatoire pour ce qui est conservé, échéance), `ErasurePlan` (n'exécute que les lignes montrées,
  jamais une ligne « conservé »), `ErasureContext` et `BusinessReference`.
- **Déclarées dans `module.json`** (`"privacy": {"declarations": …, "data_provider": …}`, classes
  de l'espace de noms du module, validées au chargement) et **instanciées par le cœur** avec le
  `TaskContext` : `ModuleManager` liste tous les modules du disque, cachés et éteints compris,
  `scheduler-bootstrap.php` le donne au seul `TaskContext` que partagent les deux racines, et
  `TaskContext::privacy()` rend l'orchestrateur. Rien à câbler par module.
- **L'orchestrateur** (`PrivacyOrchestrator`) : `processings()` pour les modules actifs,
  `export()` et `erasurePreview()` pour tous, l'aperçu par tours jusqu'à ce que les références
  métier cessent de grandir (le nombre de fournisseurs n'est pas une borne ; `MAX_ROUNDS` n'est
  qu'un arrêt de sûreté). Un fournisseur absent, mal typé, qui échoue à sa construction ou en
  répondant (déclarations vides ou mal typées comprises), un manifeste illisible, une année dont
  le nom et la naissance ne se déchiffrent pas : chacun devient un `ProviderFailure` dans le rapport, qui se dit
  alors incomplet — réponse au piège de `getOptional()`. Pas d'`erase()` orchestré : c'est le moteur
  de l'IT-04.
- **Le cœur répond par le même contrat** (`core/Privacy/CoreProvider/`) : huit déclarations, et
  fiche, années, adresses, fonctions, badges, totems de section, adresses ajoutées, notes, photos
  (anciennes comprises), documents, notifications, compte, préférences de notification, date de
  la signature (jamais son image, lisible par son seul titulaire), traces de connexion et d'envoi
  par adresse, traces de compte sans clé étrangère (`push_subscription_request_log`,
  `security_alert_slots`). Il garde, en le disant, les fichiers d'import Desk et le journal (D6),
  dont l'aperçu dit qu'il garde l'adresse IP. Un plan qui efface une fiche ou un compte sans ce
  qui en dépend par cascade est refusé. Il doit être effacé **en dernier**.
  Les notes internes du staff n'y figurent que par leur nombre et leurs dates, jamais par leur
  texte : la communication de ce texte sur demande d'accès reste à trancher à l'IT-11.
- **Le sujet** se résout depuis une fiche (fiches absorbées comprises, clés nom + naissance, sans
  adresse : celle d'un enfant est souvent celle d'un parent), un compte ou une adresse
  (`PrivacySubjectResolver`).
- Tests : `tests/Core/Privacy/`, `tests/Core/Module/ModulePrivacyManifestTest.php`,
  `tests/Architecture/PrivacyContractIsKeptTest.php`. Parité des racines :
  `PrivacyCompositionParityTest`. Documentation : `docs/module-development.md`, « Declaring your
  processing », et ARCHITECTURE.md §7.4.

**Écart à D4** : le sujet porte les **adresses** normalisées, pas l'index `email` du cœur. Chaque
module indexe sous sa propre finalité (`camp_contacts.email`, `registration_email`…) : un index du
cœur ne lui servirait à rien, et il dérive le sien par
`$subject->emailBlindIndexes($context->encryption, '<finalité>')`. Le sujet n'est jamais sérialisé
ni affiché.

**Pour l'IT-03** : l'effacement d'un compte par le cœur échouera tant que `gallery_albums.created_by`
et `news_articles.created_by` (`NOT NULL`, sans cascade) n'auront pas été traités par leurs modules —
c'est attendu, la transaction est annulée entière.

- Un contrat sur le modèle de `SubProcessorProvider` et de `MemberMergeListener`, avec trois
  capacités :
  1. **décrire ses traitements** : nom, finalité, personnes concernées, catégories de données,
     source, destinataires, base légale, règle de conservation, sous-traitants, et le chemin de son
     fichier `PRIVACY.md` ;
  2. **fournir les données d'une personne** : pour un sujet donné (membre, compte, ou adresse),
     des blocs lisibles et des données structurées, plus les fichiers concernés ;
  3. **effacer ou anonymiser** : d'abord un **aperçu** (ce qui sera supprimé, anonymisé, conservé,
     avec le nombre de lignes et la raison), puis l'exécution dans la transaction du cœur.
- **Forme retenue à l'IT-01 (inventaire, D4) : deux interfaces** dans `Core\Privacy` —
  `ProcessingDeclarationProvider` (capacité 1, modules actifs) et `PersonalDataProvider`
  (capacités 2 et 3 : `export()`, `erasurePreview()`, `erase()`, tous les modules du dépôt). Le
  sujet (`PrivacySubject` : membres, fiches absorbées comprises, comptes, index d'adresse, clé nom +
  naissance) est construit par le cœur. Une ligne d'aperçu peut avoir un compte `null` (« non
  dénombrable ») et une échéance. Les références métier qu'un module supprime circulent par
  `ErasureContext`, pour qu'`inbound_mail` efface le courrier rattaché même éteint.
- Un orchestrateur du cœur, `Core\Privacy\…`, qui interroge les fournisseurs et assemble les
  résultats. **Deux sélections distinctes** : la notice et le registre ne montrent que les modules
  **actifs** ; la copie des données et l'effacement interrogent **tous les modules installés**,
  actifs ou non, parce qu'un module éteint garde ses tables. Le cœur ne lit jamais les tables d'un
  module (ARCHITECTURE.md §7.4).
- L'implémentation du cœur lui-même : comptes, membres, adresses, photos, documents privés, notes
  internes, notifications, contacts.
- `docs/module-development.md` : une section « Déclarer ses traitements ».

### Décidé

- **Le contrat est enregistré dans les deux racines de composition.** La purge de l'IT-04 tourne
  par le cron : un fournisseur enregistré seulement dans `public/index.php` y serait absent, sans
  erreur. Précisé à l'IT-01 : le module **déclare** sa classe dans `module.json`, comme ses
  gestionnaires de tâches, et le cœur l'instancie dans les deux racines avec un contexte du type
  `TaskContext`. La liste est la même partout par construction, et un module désactivé, qui n'a pas
  de bloc dans la racine, répond quand même. Le test de parité vérifie que chaque classe déclarée
  implémente l'interface.
- La description des traitements est **statique** pour un module donné ; seuls les sous-traitants
  dépendent de la configuration, et ils restent déclarés par `SubProcessorProvider`.
- Un fournisseur ne rend jamais une donnée à un appelant qui n'est pas l'orchestrateur du cœur, et
  la copie et l'effacement ne sont appelés que depuis une route `superadmin` ou une tâche. La
  description des traitements, elle, ne porte aucune donnée de personne : la page publique `/rgpd`
  la lit sans connexion.

### Pièges

- `TaskContext::getOptional()` rend `null` pour une interface non enregistrée, en silence. C'est
  ainsi que les billets de rattrapage ont perdu leur `.ics` (#1476).
- La capacité 3 ne décide pas seule. Elle exécute ce que l'aperçu a montré, et rien de plus.

---

## IT-03 — Les modules répondent

### Résultat (livré) — premier groupe : les modules qui référencent un membre

Dix modules répondent au contrat, chacun par un bloc `"privacy"` de son `module.json`, une classe
de déclarations et un fournisseur dans son espace de noms, un dépôt dédié et trois ou quatre tests
sur MariaDB (`tests/Modules/<Module>/Privacy/`) :

- `presences`, `official_documents`, `sos_staff`, `attestations`, `fees` ;
- `camps` : les contacts d'un lieu, retrouvés par l'index de l'adresse, sont **anonymisés** comme
  le fait le bouton « Anonymiser » du module (et non supprimés comme le disait l'inventaire), leurs
  valeurs retirées de l'historique des séjours ; le réservant et l'auteur d'un avis ne sont plus
  nommés ;
- `finance` : **`finance_campaign_rows.member_id` devient nullable** (`schema.sql`, comparé par
  `SchemaComparator`) ; la ligne garde son montant et sa créance, perd le membre, les colonnes du
  fichier et la note ; les créances perdent membre et libellé, jamais une imputation ; mouvements et
  justificatifs restent (ligne « conservé », compte inconnu). Rappels, notifications et étiquettes
  ignorent une ligne sans membre, la vue de campagne l'affiche « Personne effacée » ;
- `mass_mail` : un message envoyé à l'adresse d'une famille qui suit aussi le mail d'un frère ou
  d'une sœur reste, sans le lien de la personne ; les désinscriptions sont gardées (ligne
  « conservé ») ;
- `registration` : une demande est retrouvée par `linked_member_id`, par l'index d'une adresse
  (principale ou secondaire) ou par la clé nom + naissance ; les vœux d'autres enfants qui nomment
  la personne sont anonymisés ;
- `groups` : `created_by_member_id` (en cascade) passe à NULL **avant** la suppression du membre ;
  les réponses des autres sous les messages de la personne, emportées par la cascade, ont leur ligne
  dans l'aperçu ; les photos jointes restent dans l'album du groupe (ligne « conservé »).

Outils communs : `Core\Privacy\PrivacyRows` (requêtes sur la liste des identifiants du sujet,
déchiffrement qui rend « (illisible) » plutôt que d'échouer) et
`Tests\Support\Privacy\ModulePrivacyTestCase` (fixtures, vérification d'une déclaration
complète, effacement tel que l'aperçu l'a montré). Les tests qui comptent vérifient aussi que le
fournisseur du cœur supprime ensuite le membre sans erreur de clé étrangère.

### Résultat (livré) — deuxième partie : `news`, `rental`, les comptes et les autres

Treize modules de plus répondent ; avec le premier groupe, **vingt et un modules** ont un
fournisseur, deux ne font que déclarer, et le test d'architecture est actif.

- `news` : **`news_articles.created_by` devient nullable** ; un article survit à son auteur et ne
  montre alors aucun auteur, comme un article importé (pas de mention « auteur effacé ») ; la
  publication programmée d'un article sans auteur ne notifie personne. Les réponses aux formulaires
  (par `member_year_id` de toutes les fiches, par compte, par l'index de l'adresse de contact) sont
  supprimées et la capacité des champs plafonnés recomptée ; l'adresse de synthèse d'un formulaire
  est retirée quand c'est celle de la personne.
- `rental` : une réservation (par l'index de l'adresse du locataire ou le compte demandeur) est
  supprimée avec ses pièces, photos et relevés — **sauf** si un contrat existe (confirmée ou close,
  conditions acceptées, créance ou caution) : ligne « conservé » avec l'échéance de
  `purge_retention_years` (7 ans par défaut) après la fin de l'année scoute du séjour. Les références
  supprimées (`BusinessReference('rental', <référence>)`) passent à `inbound_mail`. Gestionnaires
  retirés ; les quatorze colonnes `*_member_id` sans clé étrangère et les colonnes de compte des
  actions de gestion passent à NULL.
- `gallery` : **`gallery_albums.created_by` devient nullable** ; l'album et ses photos survivent à
  leur créateur (`Album`, `AlbumRepository`, `AlbumService`, `OgImageStore` acceptent un créateur
  absent). Les traces de téléchargement groupé du compte sont supprimées ; les photos, qui ne sont
  rattachées à personne, ont leur ligne « conservé » sans compte.
- `calendar` (lien d'abonnement personnel supprimé, jamais recopié ; évènements sans auteur),
  `covoiturage` (trajets et demandes supprimés ; les demandes d'autres familles sur ses trajets,
  emportées par la cascade, ont leur ligne), `retro` (tableaux sans créateur, adresse d'avis de
  clôture retirée), `social` (historique et communications sans auteur — colonnes sans clé
  étrangère ; ce qui est paru chez Meta : ligne « conservé »).
- `inbound_mail` (D4) : un message de la personne (index `email` de l'expéditeur) est supprimé, sauf
  s'il est classé dans un dossier qu'un autre module garde : ligne « conservé », il suit le dossier.
  Un message classé sous une référence supprimée perd ce classement et, classé nulle part, est
  supprimé quel que soit l'expéditeur. Les pièces jointes qu'aucun autre message ne partage sont
  rendues pour suppression ; une pièce partagée est confiée au message qui la garde. Les
  destinataires d'un message envoyé n'ont pas d'index : ils ne sont pas recherchés.
- `support_dashboard` (demandes par l'index de l'adresse de contact, avec leur archive ; un ticket
  GitHub ouvert depuis une demande : ligne « conservé »), `test_tools` (courriels capturés par
  l'index du destinataire, avec tous leurs fichiers).
- `trombinoscope` : aucune ligne, mais le **cache PDF** (`storage/temp/trombinoscope/`, sept jours,
  noms et portraits) est vidé entier à l'effacement d'un membre — le nom d'un fichier est une
  empreinte, on ne sait pas qui il montre.
- `llm_connector` (D4) et `usage_stats` : déclarations seulement, sans fournisseur.

**Les règles de la relecture de l'IT-02, appliquées aux modules** :

- **le texte libre du staff sur une personne n'est jamais recopié**, seulement son existence (et
  ses dates quand il y en a) : remarque d'une présence (`presences`), note du trésorier
  (`finance`), raison d'un foyer mis de côté (`fees`), notes internes d'une demande et notes de
  passage (`registration`), note de résolution du mainteneur (`support_dashboard`). Le dépôt ne
  lit même pas ce texte (sauf `registration`, dont la demande est relue par son propre dépôt).
  Sa communication sur demande d'accès reste à trancher à l'IT-11, comme pour les notes du cœur ;
- `rental` ne joint à la copie que les documents remis au locataire (`is_for_renter`) et les copies
  signées qu'il a renvoyées ; les documents de travail des gestionnaires (copies de relecture,
  photos d'incident et de relevé, preuves, feuille signée sur papier) n'y sont pas, mais sont
  effacés avec la réservation ;
- **une valeur illisible qu'il faudrait chercher fait échouer le module** plutôt que de passer en
  silence : `camps` retire de l'historique des séjours les valeurs du réservant et des contacts ;
  si l'une ne se déchiffre pas, son aperçu échoue, le rapport est incomplet et n'est pas exécuté ;
- **une ligne et les fichiers qu'elle possède partent ensemble** : `attestations` refuse, avant
  toute suppression, un plan qui efface les lignes sans leurs fichiers ou l'inverse.

**Fichiers hors base** : un fournisseur rend les fichiers à supprimer dans `ErasureResult` et
supprime lui-même leurs lignes `files` ; le moteur de l'IT-04 efface les octets après la validation.

**Test d'architecture** (`tests/Architecture/ModulesHoldingPersonalDataAnswerTheRgpdContractTest.php`) :
un module dont le `schema.sql` a une colonne chiffrée (`*_encrypted`, BLOB), une clé vers
`members`, `member_years` ou `user_accounts`, ou une colonne nommée comme une telle référence
(`*_member_id`, `*_account_id`, `created_by`…) a un fournisseur, ou figure dans une exception
commentée : `documents` et `data_migration` (auteurs détachés par leur clé `ON DELETE SET NULL`),
`llm_connector` (clé de fournisseur). Les modules sans personne sont nommés eux aussi (`banner`,
`leadership`, `member_stats`, `usage_stats`) : un module nouveau doit se placer. Une exception
devenue fausse fait échouer le test.

**Effacement d'un compte de bout en bout** (`tests/Core/Privacy/AccountErasureAcrossModulesOnMysqlTest.php`) :
un compte auteur dans chaque module est effacé sur MariaDB, par les fournisseurs lus dans les
manifestes et construits par le registre, le cœur en dernier ; aucun fournisseur n'échoue.

**Pour l'IT-04** :

- l'ordre : tous les modules, puis le cœur ; les aperçus refaits dans la transaction, avec le
  contexte final de l'orchestrateur (références de `rental` vers `inbound_mail`) ;
- les fichiers : `filesToDelete` de chaque résultat, après la validation seulement ;
- les réservations gardées ont une échéance (`keptUntil`) que la purge devra appliquer ;
- la réponse d'un formulaire de `news` peut avoir une créance dans `finance` : elle n'est pas
  touchée par `news` ;
- le cache de la liste de section du cœur (`SectionRosterPdfService`, `storage/temp`) n'est pas
  traité par le fournisseur du cœur.

### À faire

- Chaque module qui détient des données personnelles implémente le contrat, d'après l'inventaire
  établi à l'IT-01 (`docs/privacy/inventory.md`).
- Un test d'architecture : tout module dont le `schema.sql` contient une colonne chiffrée, ou une
  référence à un membre ou à un compte, a un fournisseur ; sinon il figure dans une liste
  d'exceptions commentées.
- Pour chaque module, trois tests : sa description est complète ; les données d'une personne sont
  rendues, et celles d'une autre ne le sont pas ; l'aperçu d'effacement compte juste.

### Décidé

- Si l'itération est trop grosse pour une PR, elle se découpe par groupes de modules, dans cet
  ordre : ceux qui référencent un membre, puis ceux qui référencent un compte, puis les autres. Le
  test d'architecture n'est activé qu'à la dernière.
- Un module **désactivé** garde ses données. Son fournisseur doit répondre quand même : une personne
  effacée ne reste pas dans les tables d'un module éteint.

### Pièges

- `inbound_mail`, `rental`, `registration`, `mass_mail` : les données d'un tiers qui n'est ni
  membre ni compte. Le sujet d'une demande peut n'être qu'une adresse. S'y ajoutent `camps`
  (contacts de propriétaires), `news` (répondants d'un formulaire) et, sur l'installation du
  mainteneur, `support_dashboard`.
- **Des clés sans cascade bloquent la suppression** d'un membre ou d'un compte ; l'inventaire
  (section 5) les liste. Trois demandent un changement de schéma dans cette itération :
  `finance_campaign_rows.member_id`, `gallery_albums.created_by`, `news_articles.created_by`, toutes
  `NOT NULL`.
- Un contenu libre (message d'un groupe, commentaire d'une rétro) peut nommer quelqu'un d'autre.
  Le fournisseur rend le contenu ; c'est la relecture de l'IT-11 qui protège les tiers.

---

## IT-04 — Effacement, anonymisation et purge des anciens membres

Reprend #1471 et le moteur de #740.

### Résultat (livré)

**Le moteur** (`PrivacyOrchestrator::erase()`, avec `Core\Privacy\Erasure\ErasureServices`, construit
par `TaskContext` seulement) : une transaction ; l'aperçu redemandé dedans, en rondes, et son
contexte final transmis aux fournisseurs (références de `rental` vers `inbound_mail`) ; **refus**
d'un aperçu incomplet, et d'un aperçu qui diffère de celui qu'on lui passe comme approuvé (mêmes
lignes, mêmes actions, mêmes nombres, module par module) ; la transaction est SERIALIZABLE, pour
qu'une écriture concurrente sur ce que l'aperçu a lu attende la validation au lieu d'être supprimée
sans avoir été vue ; la liste des effacements (D7) et les statistiques (D3) écrites **avant** toute
suppression, une fiche déjà disparue étant refusée plutôt qu'écrite sans son `created_at` ; les
modules, puis le cœur ; les fichiers et leurs miniatures notés dans `privacy_pending_file_deletions`
**dans** la transaction ; validation ; les fichiers supprimés ensuite seulement, chaque ligne partant
avec son fichier. Rien de ce qui suit la validation ne fait échouer l'effacement. Chaque fournisseur est appelé sous la clé du registre (l'identifiant
vérifié une fois à sa construction), jamais en lui redemandant `moduleId()` ; le registre rend le
cœur en premier, le moteur le place en dernier. Un fichier qui ne part pas — ou que l'arrêt du
processus juste après la validation a laissé — reste noté dans `privacy_pending_file_deletions`
(`ErasedFileDeleter`), journalisé, et réessayé à chaque passe de la purge. Un échec n'efface rien et lève `ErasureRefusedException` (raison fixe, aucun nom). Tests sur
MariaDB : `tests/Core/Privacy/Erasure/PrivacyErasureEngineOnMysqlTest.php` (un module qui échoue
après qu'un autre a supprimé : rien n'est perdu ; un fichier qui résiste : noté puis repris).

**Les statistiques** (D3) : table `privacy_statistics`, trois mesures — `headcount` (rôle, section),
`pyramid` (branche, genre, année dans la branche, placées exactement comme la page Statistiques du
module `member_stats`), `tenure` (tranche d'ancienneté, rôle ; une fois par personne, dans l'année
de son départ). `ErasedMemberStatisticsRepository::record()` dans la transaction, cases brutes
(`settled` = 0) ; `settle()` en fin de passe applique `AggregateSettler` : une case sous 5 monte d'un
niveau ; **tant que le reste fondu d'un niveau compte moins de 5 personnes à côté d'une case
détaillée, la plus petite des cases détaillées le rejoint** (20 / 10 / 2 donne « 20 » et un reste
fondu de 12 ; 30 / 2 / 1 ne garde que 33) ; un reste gardé d'une passe précédente compte donc au
moins 5 personnes. Une année dont le total reste sous 5 **n'est pas gardée** (D3 : « ce total-là
n'est gardé que s'il atteint 5 ») : `settle()` la supprime, rien n'en reste dans la table. `settle()`
ne remplace que les lignes qu'il a lues (par identifiant) : une case écrite par un effacement
concurrent attend la passe suivante. La page Statistiques (`member_stats`) ajoute les cases de la
pyramide aux comptages vivants, lus dans le même instantané de la base ; ce qui a été
fondu au-dessus de l'année dans la branche compte dans les totaux, sans être placé, et la page le
dit. `MemberYearService::genderBucket()` est désormais la règle unique du genre (déplacée du
module). Les effectifs par section (« Année scoute ») ne sont pas complétés : ils ne concernent que
l'année en cours ou préparée, où personne n'est effacé par la purge.

**La purge** (`Core\Privacy\Task\PurgeFormerMembersHandler`, clé `privacy_retention_purge`) :
déclarée dans `CoreTaskHandlers::all()`, amorcée par `public/scheduler-bootstrap.php` (donc par les
deux racines), réarmée dans `finally` — tous les jours, toutes les heures tant qu'il en reste. Une
passe (`RetentionPurge`) : rejoue la liste des effacements, réessaie les fichiers, puis — si un
superadmin a confirmé la durée — efface au plus 25 anciens membres puis 25 comptes, chacun dans sa
propre transaction, où son éligibilité est vérifiée à nouveau sous les verrous de l'effacement (une
connexion, un rôle superadmin, une année importée depuis la sélection le gardent) ; un refus est
journalisé par le moteur et passé ; chaque passe reprend après la dernière fiche et le dernier compte
examinés (réglage interne `privacy_retention_cursor`) et repart du début une fois au bout, pour qu'un
sujet toujours refusé ne bloque pas les suivants ; enfin les statistiques sont repliées, et le cache
des listes de section imprimables est vidé à nouveau si un effacement date de moins de deux jours. Sélection (`FormerMemberRetention`) :

- un **ancien membre** : une fiche non fusionnée dont la dernière année scoute (la sienne ou celle
  d'une fiche fusionnée dans elle) s'est terminée avant aujourd'hui moins la durée ; la fiche
  absorbée suit. Une fiche sans aucune année scoute n'est jamais sélectionnée ;
- un **compte** : ni superadmin, ni porté par une fiche gardée (`member_years.email_blind_index`,
  `member_emails.email_blind_index`), et inutilisé depuis la durée (`last_login_at`, à défaut
  `created_at`). Lu après les membres de la passe : le compte d'un parent part dans la même passe que
  la fiche de son dernier enfant.

Le réglage `privacy_former_member_retention_years` (nombre, 5, `^[1-9][0-9]*$`, page Paramètres) :
absent, 5 sans rien dire ; présent mais illisible, 5 et un avertissement au journal
(`privacy_retention_setting_invalid`). Jamais zéro. La valeur est lue comme toute règle déclarée
(`RetentionRule::amount()` : un entier strictement positif, sinon le défaut), puis plafonnée à
200 ans (`FormerMemberRetention::MAX_YEARS`) : PHP, sur un nombre d'années absurde, fait le tour et
rend une date **future**, qui sélectionnerait tout le monde.

**L'aperçu avant la première exécution** : `/config/rgpd/purge` (superadmin), lié depuis la page
RGPD. Des nombres seulement — anciens membres, comptes, et pour le premier lot les lignes
supprimées, anonymisées, gardées, à vérifier à la main — jamais un nom ; journalisé
(`privacy_erasure_previewed`). La confirmation (POST, CSRF) enregistre la durée montrée dans le
réglage interne `privacy_retention_confirmed_years` et journalise `privacy_retention_confirmed`
(`security`). Une durée raccourcie depuis remet la purge en pause jusqu'à une nouvelle
confirmation ; une durée allongée n'en demande pas. Tant que rien n'est confirmé et que quelqu'un
dépasse la durée, un point d'attention (`RetentionAttentionProvider`) invite à l'aperçu. Aide :
`docs/help/effacement-anciens-membres.md`.

**La liste des effacements** (D7) : `privacy_erasures` (type, identifiant interne, `created_at` de
la fiche effacée, origine, date). `RestoreStateSnapshot` la garde à travers une restauration, avec
les fichiers en attente ; la restauration avance la purge d'une minute. La passe suivante efface à
nouveau une fiche ou un compte revenu **avec le même `created_at`** — un identifiant réutilisé par
quelqu'un d'autre n'est jamais visé — confirmation ou non. Seulement pour une sauvegarde de cette
installation : une archive portable d'une autre installation garde sa propre liste et ne reçoit ni
la liste ni les fichiers en attente d'aujourd'hui (`restore_erasures_not_carried`), ses identifiants
et ses chemins désignant d'autres personnes ; les fichiers en attente sont réessayés une fois avant.

**Le cœur** : `member_records` et les deux traitements « avec la fiche du membre » sont appliqués
(`enforced`) ; `user_accounts` suit la règle de D2, sous le même réglage. Le cache des listes de
section imprimables (`storage/temp/section-roster/`) est vidé à l'effacement d'un membre, comme
celui du trombinoscope. Une liste dont le rendu a lu les sections juste avant l'effacement peut
être écrite juste après : son nom est le hachage de l'ancienne liste, aucune requête ne la sert
plus, et la passe suivante de la purge (au plus un jour après) vide le cache à nouveau.

**Les réservations gardées** (`keptUntil`) : l'échéance est celle de la purge du module `rental`
(`RentalRetentionService`), qui supprime la réservation ce jour-là ; un test le garde
(`RentalPrivacyTest::testTheKeptContractGoesOnTheDateThePreviewAnnounced`). La purge du cœur ne la
double pas.

**L'adresse de famille partagée** (décision du 5 décembre 2026) : une ligne retrouvée **seulement**
par une adresse e-mail ou postale que partagent d'autres membres n'est jamais effacée
automatiquement ; l'aperçu la montre « à vérifier à la main » (`ErasurePreviewLine::toCheckByHand()`,
action `keep`). Par fournisseur :

- `registration` : la demande d'inscription d'un autre enfant (liée à une autre fiche) envoyée
  depuis la même adresse ; une demande liée à personne reste supprimée par l'adresse ;
- `fees` : un foyer mis de côté où vit aussi un autre membre de la même année ;
- `news` : la réponse à un formulaire faite pour une autre fiche ; une réponse liée à personne
  reste supprimée par l'adresse ;
- `mass_mail` : un envoi à l'adresse de famille qui ne visait que d'autres membres ;
- inchangés, parce que l'adresse y est celle du titulaire et de personne d'autre : `rental`
  (locataire), `inbound_mail` (expéditeur), `camps`, `retro`, `support_dashboard`, `test_tools`,
  les contacts de listes de `mass_mail`, l'adresse de synthèse de `news`, et les lignes du cœur
  trouvées par l'adresse (liens de connexion, rebonds, reçus d'envoi). Ce qui est rattaché à un
  compte (`user_account_id`) est à la personne, et part.

**Pour l'IT-05 et la suite** : le moteur est prêt pour l'effacement sur demande (IT-11) —
`erase($subject, $context, $approvedReport, $actorUserId)`, avec `ErasureOrigin::Request`, puis
`ErasedMemberStatisticsRepository::settle()` ; la notice peut dire « appliqué » pour les fiches et les comptes.

### À faire

- Le moteur : pour un sujet, il demande l'aperçu à chaque fournisseur, puis exécute, dans une
  transaction, ce que l'aperçu a montré.
- Les **statistiques anonymisées** : une table d'agrégats du cœur, alimentée au moment de
  l'effacement, avec le seuil fixé à l'IT-01.
- La **purge automatique** : une tâche du cœur, déclarée dans `CoreTaskHandlers::all()`, amorcée
  par les deux racines de composition, réarmée dans un `finally`. Elle efface les anciens membres
  au-delà de la durée réglée, au sens de l'inventaire (D1) : plus aucune ligne `member_years` dans
  une année non terminée, délai compté depuis la `end_date` de la dernière année. Elle efface aussi
  les comptes selon D2.
- Le réglage de durée, `privacy_former_member_retention_years`, numérique, 5 par défaut, borné
  (jamais zéro), dans la page Paramètres.
- La **liste des effacements** (identifiants internes, date, origine, aucun nom), gardée à travers
  une restauration comme `RestoreStateSnapshot` garde le journal, et **rejouée après une
  restauration** (inventaire, D7).
- Un **aperçu avant la première exécution** : la purge ne tourne pas tant que le superadmin n'a pas
  vu et confirmé ce que le premier passage effacera. Un point d'attention l'y invite.
- L'aide, et ARCHITECTURE.md.

### Décidé

- La purge automatique et l'effacement sur demande (IT-11) passent par **le même moteur**.
- Lot borné par passage, reprise au suivant.
- Une personne dont une donnée doit être conservée (pièce comptable) est effacée partout ailleurs ;
  ce qui reste est noté avec sa raison et sa propre échéance.

### Journal

- `core` / `privacy_erasure_previewed`, `info` : `subjects`, `rows_to_delete`, `rows_to_anonymise`,
  `rows_kept`, avec le compte.
- `core` / `privacy_erasure_done`, `security` : `member_id` (ou `member_ids`, tous, pour une fiche qui en a absorbé d'autres) ou `user_account_id`, `origin`
  (`retention` ou `request`), les trois comptes, par module.
- `core` / `privacy_retention_pass`, `info` : `erased`, `skipped`, `remaining`. Une ligne par passe
  qui a effacé quelque chose.
- `core` / `privacy_erasure_failed`, `error` : `member_id`, `module_id`, `error_class`.

### Pièges

- **Une durée vide, nulle ou non numérique placerait la limite au jour même et effacerait tout au
  passage suivant.** Elle doit retomber sur la valeur par défaut, jamais sur zéro : c'est le défaut
  que #1442 a corrigé pour Finances.
- **`ON DELETE CASCADE`** peut emporter plus que prévu. Chaque cascade touchée a son test sur le
  moteur de production. Le cas relevé à l'IT-01 : `discussion_groups.created_by_member_id`
  (`modules/groups/schema.sql:99`) supprime tout un groupe, messages des autres compris, avec son
  créateur ; la colonne est mise à `NULL` avant.
- **Les cascades vers `files`** (`files.owner_member_id`, `user_account_photos`) suppriment la ligne
  et laissent le fichier sur le disque : les fichiers sont notés avant la suppression.
- **Les agrégats** (inventaire, D3) sont calculés avant la suppression : genre et date de naissance
  n'existent plus après. Les pages de statistiques d'une année passée les additionnent aux comptages
  vivants.
- **Les fichiers chiffrés ne se suppriment pas dans la transaction.** Un fichier supprimé avant un
  rollback laisserait une ligne restaurée qui pointe dans le vide. La transaction supprime les
  lignes et **note les fichiers à supprimer** ; ils le sont après le commit. Une suppression de
  fichier qui échoue reste notée, est reprise au passage suivant et journalisée : un fichier
  orphelin est une donnée personnelle encore sur le disque. Un test fait échouer la transaction
  (rien n'est perdu) et un autre la suppression du fichier (elle est reprise).
- **Un membre qui revient** après avoir été effacé est une nouvelle personne. Le dire dans l'aide.
- Ne jamais écrire un nom dans le journal pour dire qui a été effacé.

---

## IT-05 — La notice courte

**Compte rendu au mainteneur**, non bloquant : la PR rappelle les « Points juridiques à faire
valider » plus bas, qui restent à confirmer avant qu'une unité publie la notice en production.

### Résultat (livré)

**La notice** : `Core\Privacy\Notice\PrivacyNotice`, un rendu pur (aucune lecture de base ni de
réglage, tout échappé) des sections 1 à 13 du texte de départ, construit par
`RgpdContentService::notice()` à partir du nom de l'unité, de l'adresse de contact (à défaut, « l'adresse
indiquée sur la page de contact du site »), du délégué (réglage interne `privacy_dpo_contact`, carte
« Délégué à la protection des données » de Configuration › RGPD, route `POST /config/rgpd/dpo`,
`superadmin`, 500 caractères au plus ; vide, la notice n'en dit rien), de
`PrivacyOrchestrator::processings()` (cœur et modules actifs, construit par `TaskContext` dans les
deux racines) et des sous-traitants. Les durées du tableau de conservation sont lues par
`retentionText()` dans onze déclarations (`PrivacyNotice::RETENTION_ROWS`) ; aucune n'est écrite dans
le gabarit. Avec tous les modules actifs et tous les genres de prestataires : **1 158 mots**.

**Les sous-traitants du cœur** : `Core\Privacy\Notice\CoreSubProcessors` déclare l'hébergeur, chaque
relais d'envoi configuré et la copie distante des sauvegardes. `SubProcessorView` gagne
`transfersOutsideEea` (vrai par défaut) ; faux seulement pour Hetzner, Scaleway et OVHcloud (stockage,
`Core\Storage\Location\LocationProcessor`, partagé avec la galerie), Mistral et Scaleway (IA), un
relais sur un domaine européen connu, et l'hébergeur (présumé européen : point à confirmer par le
mainteneur). Le paragraphe des transferts s'en déduit ; la phrase des notifications push est
toujours ajoutée (le site les réactive de lui-même). Avec le téléphone d'urgence (`sos_staff`) actif,
`RgpdContentService` ajoute OVH Télécom à la liste.

**Le déménagement** : `docs/privacy/core.md`, `docs/privacy/README.md` et un `modules/<id>/PRIVACY.md`
par module que l'ancienne page décrivait (25), contenu déplacé à l'identique ; les déclarations
renvoient à leur fichier par `privacyDocument()`. `core/View/rgpd_default.html` est supprimé. Le lien
de la notice vise `docs/privacy/README.md` à l'étiquette `v{version}` installée, à défaut `main`, jamais
le commit (`PrivacyNotice::documentationUrl()`).

**Le prompt** part de la notice rendue et des sous-traitants déclarés, sous dix règles générales ;
les règles par module et les règles 2, 4, 7, 12, 13 et 16 ont disparu (#616). La page de
configuration signale la refonte quand un texte `custom` ou `ai` est enregistré, et ne le touche pas.

**Les tests** : `tests/Core/Privacy/Notice/` (taille, une assertion par mention obligatoire, lignes de
module, transferts avec et sans prestataire hors Europe, chaque durée vient d'une déclaration, lien
à l'étiquette ou à `main`, date et « versions précédentes » absentes), `RgpdConfigDpoTest` (route,
RBAC, enregistrement, encadré), `RgpdPageTest::testAStoredTextSurvivesTheNewNotice`. Les
`*RgpdCoverageTest` lisent le `PRIVACY.md` du module ou `docs/privacy/core.md` ; les assertions sur
une règle du prompt sont parties avec elle.

**Hypothèses corrigées** : le texte de départ prévoyait « traitées aux États-Unis » ; la notice dit
« hors de l'Espace économique européen » et nomme les prestataires, parce que le drapeau ne dit pas
le pays. La section 9 dit « Le site ne prend aucune décision automatisée vous concernant » quand ni
les inscriptions ni l'IA ne sont actives. Le journal de sécurité est affiché en jours (730 jours).

### À faire

- **La notice** devient un gabarit rempli par le site : nom de l'unité, adresse de contact, modules
  actifs, sous-traitants réels (`SubProcessorProvider`, plus l'hébergeur et le relais d'envoi
  déclarés par le cœur), durées lues dans les déclarations de l'IT-02, et, si l'unité en a
  désigné un, les coordonnées de son délégué à la protection des données : un champ facultatif de
  la page de configuration RGPD, vide par défaut ; vide, la notice n'en dit rien. Texte de départ
  en fin de fichier. `RgpdContentService::getDefaultContent()` la rend.
- **Elle se suffit à elle-même.** Toutes les durées obligatoires y figurent ; aucune n'est renvoyée
  à un fichier externe.
- **Le détail déménage dans le dépôt** : `modules/<id>/PRIVACY.md` pour chaque module,
  `docs/privacy/core.md` pour le cœur, `docs/privacy/README.md` comme sommaire. Premier temps :
  **déplacement à l'identique** du contenu de chaque section de la page actuelle. Seuls les
  passages qui contredisent une décision sont corrigés.
- **Le lien de la notice** vers le sommaire vise la version installée (l'étiquette de version du
  dépôt), avec une phrase qui dit que ce document décrit le logiciel, tous modules confondus.
- **Le prompt est réduit dans la même PR** : il ne peut pas survivre au fichier qu'il embarque. Il
  part de la notice et des faits déclarés, et tombe à une dizaine de règles : nommer l'unité comme
  responsable, garder chaque mention obligatoire, n'ajouter aucun détail d'implémentation, suivre
  les instructions de l'administrateur, produire du HTML propre. Les règles 2, 4, 7, 12, 13, 16 et
  les règles par module disparaissent. Ferme **#616**.
- **Les tests suivent le contenu.** Les assertions des `*RgpdCoverageTest` sur la page visent le
  `PRIVACY.md` du module ; celles sur une règle du prompt disparaissent avec la règle.
  `EncryptedCoreColumnsAreAccountedForTest` garde son fil, son message renvoie à la déclaration du
  module. `ExternalSourcesAreRegisteredTest` lit la notice et les fichiers.
  `CrossReferenceResolutionRatchetTest` : les renvois du code vers une section numérotée de la page sont mis à jour.
- **Les règles du dépôt** : les deux sections RGPD d'AGENTS.md, `docs/module-development.md`,
  ARCHITECTURE.md §8.7ter.

### Décidé

- La notice rendue avec **tous** les modules actifs reste sous **1 500 mots**. Un test le garde :
  c'est le garde-fou contre le regonflement.
- Une ligne propre à un module n'apparaît que si le module est actif.
- Le paragraphe des transferts hors Europe se déduit de la liste réelle des sous-traitants. La
  phrase sur les notifications n'apparaît que si elles sont actives, et la première variante ne
  dit jamais « aucun transfert » : avec des notifications actives, elle se contredirait.
- À la mise à jour, une installation en mode `default` voit la nouvelle notice ; un texte `custom`
  ou `ai` enregistré n'est pas touché, et la page de configuration signale la refonte.
- Les modes existent encore à cette itération ; ils disparaissent à l'IT-07.

### Tests à ajouter

- la taille ; une assertion par mention obligatoire du tableau des articles 13 et 14 ;
- un module inactif n'apparaît pas ; avec et sans sous-traitant hors Europe, le paragraphe dit vrai ;
- chaque durée affichée vient d'une déclaration ;
- le lien vise la version installée ;
- un texte `custom` existant survit à la mise à jour.

### Journal

- `core` / `rgpd_dpo_updated`, `info` : `designated` (oui ou non) — jamais le nom ni les
  coordonnées du délégué.

### Pièges

- **Un build de développement** n'a pas d'étiquette de version, et `/api/version` cache exprès son
  commit (#1271). Le lien vise alors la branche principale ; il n'expose jamais le commit.
- **La date de « dernière mise à jour »** est aujourd'hui la date du déploiement. Elle n'est
  corrigée qu'à l'IT-06 ; ne pas inventer ici un mécanisme intermédiaire.
- **« Les versions précédentes restent consultables »** n'est vrai qu'à partir de l'IT-06, qui
  les archive et crée `/rgpd/{version}`. Cette phrase n'entre dans la notice qu'à l'IT-06.
- Ne pas réécrire le contenu des `PRIVACY.md`. C'est un déplacement.

---

## IT-06 — Versions de la politique et prise de connaissance

Reprend les IT-01 à IT-03 de l'ancienne roadmap « acceptations », reformulées.

### Résultat (livré)

**Les versions** : table `privacy_policy_versions` (index unique sur `text_hash`, auteur à
`ON DELETE SET NULL`), `Core\Privacy\Policy\PrivacyPolicyVersion` (le nom est les douze premiers
caractères du SHA-256 du texte **sans** sa date ; `renderedHtml()` y injecte le `created_at`) et
`Core\Privacy\PrivacyPolicyService`, seule lecture du texte en vigueur (page `/rgpd`,
Configuration › RGPD, location, formulaire de connexion) : `currentHtml()` lit sans archiver (l'aperçu
de la configuration), `current()` cherche le hash, insère sinon, et sur le doublon (23000) relit la
ligne gagnante — un seul journal `privacy_policy_version_created` (`version`, `origin` `notice` /
`edit` / `ai`, auteur = dernier `editable_contents.modified_by` de `rgpd.text`, retiré si le compte a
disparu entre-temps), au mieux : un journal qui échoue après l'insertion laisse la version servie et le
dit au journal PHP. Le mode et le texte s'écrivent dans une seule transaction
(`SettingService::transactionally()`, configuration et rédaction par IA).
`RgpdContentService::getDefaultContentLastModified()` (le `filemtime()`) est supprimé.

**Les pages** : `GET /rgpd` et `GET /rgpd/{version}` (publique, 404 pour un nom mal formé ou
inconnu) ; seule une version qui n'est plus en vigueur — comparée au hash du texte vivant, sans rien
archiver — affiche « Cette version n'est plus celle en vigueur. » et « Consulter la version
actuelle ». Un texte sans l'emplacement de la date affiche la date de sa version sur une ligne à part.
La notice dit désormais « Les versions précédentes restent consultables tant qu'elles sont
conservées. »

**Les cases** : « J'ai pris connaissance de la politique de protection des données » aux trois
onglets de connexion (valeur = version affichée, lien vers `/rgpd/{version}`, `/rgpd` si elle n'a pas
pu être lue) et une phrase équivalente sur l'inscription
publique ; `rgpd_consent` / `hasRgpdConsent()` / `rgpd_accepted` deviennent `policy_acknowledged` /
`acknowledgedPolicy()` / `$policyAcknowledged`. Les cases restent obligatoires.

**La prise de connaissance** : table `privacy_policy_acknowledgements` (adresse chiffrée, index
aveugle `email`), écrite par `AuthController::admit()` quand la session s'ouvre, pour les trois
méthodes, au mieux (un échec va au journal PHP, la connexion tient), sans ligne de journal. La
version cochée n'est gardée que si elle a la forme d'une version **et** existe ; sinon c'est la
version en vigueur. Pour le lien par e-mail, elle voyage dans `magic_links.policy_version`. La fiche
d'un membre a une carte « Protection des données » (dernière prise de connaissance parmi ses
adresses Desk et ses adresses secondaires confirmées, lien vers `/rgpd/{version}`).

**La location** : le formulaire porte la version en vigueur (champ `privacy_version`, lien vers
`/rgpd/{version}`) ; à l'envoi, `acknowledgedPrivacy()` garde la version envoyée si elle a la forme
d'une version et existe, la version en vigueur sinon (la règle de la case de connexion), et la
réservation cite son texte et son hash ; une politique changée entre-temps ne refuse rien. Les
anciennes réservations gardent `e3b0c44298fc`, dit dans le docblock.

**Rétention et effacement** : déclaration `core` / `privacy_policy` (trois ans,
`PrivacyPolicyService::RETENTION_YEARS`), ligne du tableau de conservation de la notice ; tâche
quotidienne `Core\Privacy\Task\PurgePolicyAcknowledgementsHandler` (ligne
`privacy_policy_acknowledgements_purged` avec les deux comptes quand elle a supprimé quelque chose) ;
« l'année en cours » est l'année publique (`ScoutYearResolver`), jamais `scout_years.is_current`, et la
suppression d'une dernière prise de connaissance revérifie le rattachement dans la même requête ;
une version de plus de trois ans n'est supprimée que si aucune prise de connaissance, aucun lien de
connexion encore valable, aucune réservation (`Core\Privacy\CitesPolicyVersions`) ne la cite et
qu'elle n'est ni la version en vigueur (réglage `privacy_policy_version_in_force`, tenu par
`current()`) ni l'une des dernières archivées (toutes celles du `created_at` le plus récent) — et
aucune si un module n'a pas pu répondre. Le fournisseur du cœur copie et efface les prises de
connaissance avec l'adresse, et retire l'auteur des versions publiées par un compte effacé.

**Les tests** : `PrivacyPolicyVersionsOnMysqlTest` (course sur l'index unique, auteur disparu, clés
étrangères, purges, tâche de bout en bout, sur MariaDB), `PrivacyPolicyServiceTest`,
`RgpdPageTest` (archivage à la lecture, origines, mention de version périmée, 404, routes publiques),
`LoginJournalTest` (trois méthodes, version périmée, forgée, lien magique, échec d'écriture),
`LoginPageTest`, `AdminMemberPageServiceTest`, `CorePersonalDataOnMysqlTest`,
`PrivacyOrchestratorTest`, `RentalPrivacyTest`, `RentalRequestControllerTest`,
`SchedulerBootstrapTest`, `PrivacyNoticeTest` (deux rendus identiques).

**Lectures retenues** : une valeur de case inconnue (formulaire d'avant l'IT-06) enregistre la version
en vigueur ; l'inscription publique n'enregistre rien (aucune session ne s'ouvre) ; aucune page ne
liste les versions, chacune se lit à son adresse ; l'URL de la documentation contient la version
installée, donc une mise à jour du logiciel crée une nouvelle version de la notice par défaut.

### À faire

- Table `privacy_policy_versions` : `version CHAR(12)`, `text_hash CHAR(64)` unique,
  `body_html MEDIUMTEXT`, `created_at`, `created_by_user_account_id` nullable. Insertion seule.
- `Core\Privacy\PrivacyPolicyService` :
  - `currentHtml()` : **la seule** lecture du texte en vigueur. Remplace les copies de
    `PageController::rgpd()` et `RgpdConfigController::index()`.
  - `current()` : archive si besoin et rend la version en vigueur. **Archivée à la lecture** : le
    texte arrive par plusieurs portes (notice vivante, enregistrement, IA), une seule passe par un
    contrôleur.
  - `find(string $version)`.
- `GET /rgpd` affiche la version en vigueur ; `GET /rgpd/{version}` affiche la version demandée,
  404 si elle n'existe pas. La mention « Cette version n'est plus celle en vigueur. » et le lien
  vers l'actuelle n'apparaissent **que si la version demandée n'est pas la version en vigueur** :
  celle-ci est archivée elle aussi, et la fiche d'un membre y renvoie.
- Le hash porte sur le texte **avant** l'injection de la date. La date affichée devient le
  `created_at` de la version.
- **La location** : `RentalRequestController::privacyText()` et `privacyVersion()` passent par
  `PrivacyPolicyService::current()`. Les réservations déjà enregistrées gardent leur hash vide : le
  dire dans le docblock, ne rien inventer.
- **Les cases** : « J'ai pris connaissance de la [politique de protection des données] » aux trois
  endroits de `auth/login.html.twig`, et une formulation équivalente dans le formulaire public
  d'inscription. Les cases restent obligatoires là où elles le sont.
- **Le vocabulaire technique** : `rgpd_consent`, `hasRgpdConsent()`, `rgpd_accepted` deviennent
  des noms de prise de connaissance (`policy_acknowledged`…).
- Table `privacy_policy_acknowledgements` : `user_account_id` nullable, `email_encrypted`,
  `email_blind_index` (domaine `email`), `policy_version`, `acknowledged_at`.
- **Enregistrée quand la session s'ouvre**, pour les trois méthodes. Pour le lien par e-mail, la
  version cochée voyage dans la ligne `magic_links` jusqu'à l'ouverture de la session.
- Carte « Protection des données » sur la fiche d'un membre (`admin/members/show.html.twig`) :
  dernière prise de connaissance, version, lien vers `/rgpd/{version}`.

### Décidé

- **Une version périmée ne bloque pas la connexion.** La case porte la version affichée ; c'est
  celle-là qui est enregistrée.
- **Ni liste filtrable, ni e-mail de rappel, ni état « à jour / en retard ».**
- Un changement de faits de la notice vivante crée une version, et ne demande rien à personne.
- Rétention : la dernière prise de connaissance de chaque adresse est gardée tant qu'un membre de
  l'année en cours y est rattaché ; l'historique au-delà de trois ans est purgé. Les versions de la
  politique sont gardées tant qu'une prise de connaissance ou une réservation les cite.
- Ces deux tables entrent dans les déclarations de l'IT-02 et dans l'effacement de l'IT-04.

### Journal

- `core` / `privacy_policy_version_created`, `info` : `version`, `origin` (`notice`, `edit`, `ai`).
- Pas de ligne par prise de connaissance : ce serait une ligne par connexion, et la table la porte.

### Pièges

- **La notice vivante change quand un module est activé.** Archiver à la lecture suffit, mais deux
  requêtes simultanées peuvent archiver le même texte : insérer sur l'index unique, rattraper le
  23000, relire la ligne gagnante. Test sur le moteur de production.
- Le rendu de la notice ne doit rien contenir de variable d'une requête à l'autre (date, jeton),
  sinon chaque lecture crée une version.

---

## IT-07 — L'espace Configuration › RGPD et la personnalisation par IA

### Résultat (livré)

**Un seul document** : Configuration › RGPD a un rail (`core/View/templates/config/rgpd/_nav.html.twig`,
`partials/page_picker.html.twig`) avec une sous-page, « Politique », à l'adresse `/config/rgpd`. Le
réglage `rgpd_generation_mode` disparaît. Le texte en vigueur est **une seule lecture d'une seule
ligne** (`EditableContentService::getWithAuthor()`) : le texte de l'unité, clé `privacy.policy_text`,
s'il n'est pas vide, la notice vivante sinon — aucun réglage n'est lu, et le docblock de
`PrivacyPolicyService` le dit. La page indique l'état (« Texte de l'unité » ou « Notice remplie par le
site ») ; « Modifier » enregistre le texte de l'unité, « Réinitialiser » le vide en une seule écriture
(la ligne reste) et la notice vivante revient.

**Une écriture par changement** (point repris de la revue de l'IT-06) : `saveUnitText()` écrit le
texte, archive sa version avec sa vraie origine (`edit` à la main, `ai` pour un brouillon enregistré),
note la version en vigueur et les faits du jour dans une seule `SettingService::transactionally()` ;
une version qui ne peut pas être archivée ne laisse aucun texte. Le journal suit la validation.
L'origine n'est plus devinée à la lecture : un texte de l'unité que rien n'a archivé (cas de
secours) est `edit`, la notice est `notice`. `privacy_policy_version_in_force` est tenu par la même
transaction et par `current()`. Les autres usages de `transactionally()` (rédaction par IA) ont été
revus : la tâche de fond n'écrit plus que son brouillon et ses instructions.

**La reprise** : un bloc unique de `public/index.php` (marqueur `rgpd_generation_mode_retired`) lance
`Core\Privacy\Policy\GenerationModeRetirement`. `custom` et `ai` avec un texte non vide : le texte
passe tel quel sous la nouvelle clé, avec son auteur et sa date, et est archivé avec l'origine `edit`
ou `ai` ; `default`, ou un texte vide : la nouvelle clé reste vide, la notice vivante est en vigueur
(un ancien texte laissé derrière le mode `default` n'est pas repris). L'ancienne ligne `rgpd.text` est
supprimée, puis le réglage. Le déplacement est une insertion qui cède à l'index unique
(`EditableContentRepository::insertIfAbsent()`) : deux premières requêtes ne déplacent pas deux fois, et
un texte enregistré entre-temps n'est jamais écrasé.

**La clé est réservée** : `EditableContentService::RESERVED_KEYS` réserve `privacy.policy_text` et
`rgpd.text` au `superadmin`, par l'orthographe et par la ligne, donc les routes génériques
`/api/editable-content` et `/api/rich-text-content` (ouvertes au chef d'unité) répondent 403.

**Les faits qui changent** : `RgpdContentService::factsFingerprint()` (déclarations des modules actifs
avec la durée en vigueur, sous-traitants et lieu de traitement, délégué désigné — pas la notice rendue,
dont le texte change à chaque mise à jour) est noté à chaque enregistrement dans
`privacy_policy_reviewed_facts`. Tant qu'un texte de l'unité est en vigueur et que l'empreinte diffère
(ou n'a jamais été notée), `Core\Privacy\PolicyReviewAttentionProvider` lève « La politique de
protection des données est à revoir » et la page affiche un encadré avec « Confirmer la relecture ». Le
texte n'est jamais modifié par le site. Des faits illisibles (un module qui n'a pas répondu) ne sont pas
un changement.

**Personnaliser avec l'IA** : « Vos instructions », puis « Proposer un brouillon » ; la tâche de fond
(`RgpdGenerationRunner`, garde `hasClearControllerDesignation()` conservé) nettoie la réponse
(`HtmlSanitizer`, vide une fois nettoyée = échec) et la garde comme **brouillon**, affiché à côté du
texte publié avec son nombre de mots, signalé au-delà de `DRAFT_WORD_CEILING` (1 500 mots, le plafond de
la notice). La page dit avant l'enregistrement que le brouillon deviendra le texte de l'unité.
« Enregistrer » publie le brouillon désigné par son jeton (hash de ce que le serveur a gardé) et le
consomme dans la même transaction ; « Abandonner le brouillon » le retire. La règle 8 du prompt dit
« pas plus long que la notice de référence » ; la règle 6 fait primer les instructions sur la notice,
sauf sur les règles 1 à 4.

**L'aide** : `docs/help/config-rgpd.md` réécrite (un seul document, réinitialiser, faits qui changent,
brouillon de l'IA, délégué).

**Les tests** : `PrivacyPolicySingleReadTest` (aucun code ne lit un mode, une lecture d'une ligne sans
réglage, une transaction pour le texte et sa version), `GenerationModeRetirementOnMysqlTest` (reprise
des trois modes, origines honnêtes, texte plus récent gagnant, idempotence, clé réservée sous toutes
ses orthographes, brouillon IA enregistré une fois, sur MariaDB), `PolicyReviewTest`,
`RgpdConfigSaveTest` (atomicité, réinitialisation en une écriture, brouillon périmé, abandon,
relecture), `RgpdConfigControllerRbacTest` (toutes les routes `superadmin`, chef d'unité refusé),
`EditableContentControllerTest` (403 sur les clés réservées), `RgpdGenerationRunnerTest` (brouillon
nettoyé, consommé une fois par son jeton), `RgpdContentServiceTest` (le cadre du prompt ne dépasse pas
377 mots hors notice et instructions ; priorité des instructions ; empreinte des faits),
`RgpdPageTest`, `tests/js/rgpd-config.test.js` et le scénario `tests/e2e/specs/rgpd-config.spec.js`
(notice, texte de l'unité publié sur `/rgpd`, « Réinitialiser »).

**Lectures retenues** : la sous-page « Politique » garde l'adresse `/config/rgpd` ; le texte de
l'unité change de clé (`privacy.policy_text`) pour que la reprise soit sans course ; une route
`POST /config/rgpd/review` (« Confirmer la relecture ») permet d'éteindre le point d'attention sans
réécrire le texte ; un brouillon s'enregistre tel quel et se modifie ensuite avec « Modifier » ; le
plafond du brouillon est celui de la notice.

**Revue de #1715** : la réservation de la clé se décide par la ligne que la base renvoie (la même
que pour la clé réservée, quelle que soit l'orthographe qui la porte : accent, casse, forme pleine
chasse, espace final) ; la reprise ne publie jamais une ligne `privacy.policy_text` antérieure à la mise
à jour (un texte non vide, ni celui que le mode désignait ni une version archivée, est remplacé par
compare-and-swap sur ses octets, et la ligne prend l'orthographe de la clé) et vide le dernier résultat
de l'IA d'avant IT-07, non nettoyé ; l'empreinte des faits porte l'identité du délégué (hachée) — sans
coût, aucune empreinte n'ayant encore été enregistrée par une version publiée ; la page montrait la notice
vivante en lecture seule sous un texte de l'unité (retiré par l'issue #1838, voir plus bas) ; une relecture refusée faute de faits lisibles le
dit ; un journal en échec après l'enregistrement du brouillon ne le transforme plus en échec ; le
compare-and-swap des réglages compare des octets ; l'archivage ne réessaie sans auteur que sur le refus
de la clé étrangère et relit la version gagnante par une lecture verrouillante ; seul le refus du
brouillon (`RgpdDraftChangedException`) est présenté comme un brouillon changé.

### Journal

- `core` / `rgpd_content_updated` (`origin` : `edit` ou `ai`), `rgpd_content_reset`,
  `rgpd_policy_reviewed`, `rgpd_draft_discarded`, `rgpd_content_generated` (`prompt_length`, `words`,
  `over_ceiling`) ; `privacy_policy_version_created` inchangé.

**Évolution après IT-07 (issue #1756).** Le brouillon de l'IA et la modification à la main sont
devenus **un seul brouillon** (`Core\Privacy\PrivacyPolicyDraftService`, réglage
`privacy_policy_draft`, origine `edit`, `ai` ou `ai_edited`) : « Enregistrer le brouillon » dans
l'éditeur n'écrit plus la politique, « Publier » (`POST /config/rgpd/draft/publish`) la remplace
après confirmation, « Abandonner » le supprime. L'IA écrit ce même brouillon ; par-dessus un brouillon
existant, elle demande une confirmation explicite et n'écrase jamais un brouillon modifié pendant sa
rédaction. La version archivée garde l'origine `ai` pour un brouillon de l'IA publié sans
retouche, `edit` sinon. « Réinitialiser » reste une publication immédiate de la notice, et ne touche
pas au brouillon. Les tableaux sont conservés par `HtmlSanitizer` (attributs `scope`, `colspan`,
`rowspan` seulement) et défilent horizontalement sur un téléphone. Ce qui précède décrit IT-07 tel
qu'il a été livré ; le journal gagne `rgpd_draft_saved` (`origin`), et `rgpd_content_updated` porte
aussi `draft_origin`.

**Évolution après #1756 (issue #1838).** La page ne montre plus la notice vivante en lecture seule sous
un texte de l'unité : le bloc « Comparer avec la notice remplie par le site » (`rgpd-notice-preview`) et
la variable `notice_content` du contrôleur sont retirés, et les deux points d'attention de revue
(`facts_changed`, faits non enregistrés) ne le citent plus — ils demandent toujours de relire le texte
publié, et « Confirmer la relecture » reste. La notice, elle, est toujours générée
(`RgpdContentService::getDefaultContent()`) : politique par défaut, « Réinitialiser » et point de départ
de l'IA. Les cartes « Politique publiée » (`rgpd-policy-state`) et « Personnaliser avec l'IA »
(`ai-prompt-card`) sont deux `<details>` natifs indépendants, repliés par défaut, sans réglage mémorisé :
le badge de la carte repliée dit quel texte est en vigueur, et une pastille `ai-prompt-busy` garde une
rédaction en cours visible ; `rgpd-config.js` rouvre la carte de l'IA quand la rédaction échoue.

### À faire

- Rail `partials/page_picker.html.twig`, comme `modules/finance/views/_nav.html.twig`. Une sous-page
  à cette itération, **Politique** ; les suivantes s'y ajoutent (Registre à l'IT-08, Demandes à
  l'IT-10). Toutes les routes `/config/rgpd/*` restent `superadmin`.
- **Suppression des modes.** `rgpd_generation_mode` disparaît. La page affiche le document courant :
  la notice vivante, ou le texte de l'unité si elle l'a modifiée, avec une mention claire de l'état.
- **Réinitialiser** supprime le texte de l'unité et revient à la notice vivante.
- **Personnaliser avec l'IA**, quand l'IA est disponible : part de la notice vivante, des faits
  déclarés et des instructions de l'administrateur ; produit un brouillon présenté **à côté** du
  texte courant ; rien n'est publié avant « Enregistrer ».
- La génération reste une tâche de fond (`RgpdGenerationRunner`, ARCHITECTURE.md §8.7ter), et le
  garde `hasClearControllerDesignation()` est conservé.
- Reprise des installations : `default` devient « notice vivante » ; `custom` et `ai` deviennent
  « texte de l'unité », inchangé.
- L'aide de la sous-page.

### Décidé

- Sans IA, la page reste pleinement utilisable : notice vivante, puis édition à la main.
- Le résultat de l'IA est un texte comme un autre : il devient le texte de l'unité, et cesse donc
  d'être vivant. La page le dit avant l'enregistrement.
- **Quand les faits changent sous un texte modifié** (module activé, nouveau sous-traitant), un
  point d'attention invite à revoir la politique. Le texte n'est jamais modifié automatiquement.
- Une génération vise la taille de la notice ; au-delà d'un plafond, le brouillon est signalé.

### Pièges

- Le prompt réduit à l'IT-05 ne doit pas regrossir ici. Un test compte ses mots.
- Les instructions de l'administrateur priment sur le texte de départ, pas sur les mentions
  obligatoires.

---

## IT-08 — Le registre

### Résultat (livré)

**La sous-page** : Configuration › RGPD › **Registre**, à l'adresse `/config/rgpd/registre`
(`Core\Http\Controller\PrivacyRegisterController`, gabarit `config/rgpd/register.html.twig`), ajoutée
au rail. Toutes ses routes sont `superadmin`. Elle montre le responsable (la désignation de la
politique), l'adresse de contact et le délégué, puis, module par module (cœur d'abord), chaque
traitement que `PrivacyOrchestrator::processings()` déclare pour le cœur et les modules actifs :
finalité, personnes concernées, données, source, base légale, destinataires, durée **en vigueur**
(`retentionText()`) et si le site l'applique lui-même, avec le lien vers la documentation du module.
Un module qui n'a pas répondu est signalé, et le registre se dit incomplet. Les sous-traitants sont
ceux que la configuration engage (`RgpdContentService::subProcessors()`, la même source que la
notice).

**Ce que le site sait ne se modifie pas.** Sous chaque traitement déclaré, « Compléter » ouvre le
**complément** de l'unité (`privacy_register_complements`, un par traitement, clé unique
`module_id` + `processing_key`) : données ajoutées, destinataires ajoutés, transferts hors de l'EEE,
précisions sur la conservation, remarques et mesures de sécurité. Il s'affiche **à côté** de la
déclaration, jamais à sa place. Un complément vidé est supprimé ; un complément à un traitement que le
site ne déclare plus est refusé ; celui d'un module désactivé reste en base et réapparaît avec lui.

**Les traitements propres à l'unité** (`privacy_register_processings`) : nom, finalité et base légale
obligatoires ; personnes concernées, données, support ou outil, destinataires, transferts, durée,
mesures de sécurité facultatifs. La base légale est une liste fermée (`LegalBasis`) ; une valeur
inconnue relue en base s'affiche « Inconnue », jamais une autre base. « Ajouter un traitement »,
« Modifier », « Supprimer ».

**Le texte de l'unité** : chaque champ libre des deux tables est chiffré
(`EncryptionService`, contexte `table.colonne`), longueur bornée (200 caractères pour un nom, 2 000
pour un texte), un texte illisible (UTF-8 invalide) est refusé et le message ne le répète pas. Le
journal ne reçoit que des **clés** : quel traitement, quels champs ont changé
(`Core\Privacy\Register\RegisterChange`) — c'est ce que l'IT-09 lira pour détecter un changement de
finalité, de données, de destinataire, de transfert ou de durée. Aucune colonne d'auteur : le journal
porte le compte, et l'effacement d'un compte n'a rien à retirer du registre.

**Les exports** : « Exporter en Excel » (`PrivacyRegisterSpreadsheet`, par `TabularSpreadsheet`, toutes
les cellules en texte explicite — SECURITY.md §23) en trois feuilles, *Responsable* (avec la date
d'export, l'état complet ou incomplet et la mention « Seul le registre tenu dans le site fait foi »),
*Traitements* (une ligne par traitement, le complément de l'unité dans ses propres colonnes),
*Prestataires* ; « Photographie en PDF » (`DocumentPdfService`, gabarit `config/rgpd/pdf/register.html.twig`, daté,
pied de page « document interne, non public »). Les deux réponses sont `private, no-store`, en pièce
jointe, et journalisées.

**L'aide** : `docs/help/config-rgpd-registre.md`. **Le registre du cœur** : `docs/privacy/core.md`
section 2.16 déclare le registre lui-même (obligation légale, article 30).

**Les tests** : `PrivacyRegisterOnMysqlTest` (déclarations, complément à côté sans rien corriger,
complément vidé supprimé, traitement disparu refusé, champs obligatoires, base légale fermée, texte
chiffré au repos, changement réduit aux clés, sur MariaDB), `PrivacyRegisterControllerOnMysqlTest`
(page, texte échappé, journal sans texte, jeton CSRF, exports privés, chef d'unité refusé par le vrai
routeur), `PrivacyRegisterControllerRbacTest`, `PrivacyRegisterSpreadsheetTest` (trois feuilles, toute
cellule texte, `=SOMME(A1)` reste un texte), `TabularSpreadsheetTest` (feuille ajoutée), inventaires
des exceptions et des colonnes chiffrées, scénario `tests/e2e/specs/rgpd-register.spec.js`.

**Lectures retenues** : adresse française `/config/rgpd/registre` ; identifiants dans le corps des
`POST` ; un complément par traitement déclaré, cinq champs libres ; les transferts hors EEE d'un
traitement déclaré viennent du complément de l'unité (les déclarations n'en portent pas) ; les
sous-traitants sont listés pour l'ensemble du site, pas par traitement ; la base légale du registre
lui-même est l'obligation légale.

### Journal

- `core` / `privacy_register_complement_saved` (`module_id`, `processing_key`, `fields`),
  `privacy_register_complement_removed` (mêmes clés, quand le complément est vidé de tous ses champs),
  `privacy_register_processing_created` et `privacy_register_processing_updated` (`processing_id`,
  `fields`), `privacy_register_processing_deleted` (`processing_id`), `privacy_register_exported`
  (`format` : `xlsx` ou `pdf`, `complete`).

### À faire

- Sous-page **Registre** : les traitements déclarés par le cœur et les modules actifs (IT-02), plus
  ceux de l'unité.
- Tables du cœur pour les **compléments** de l'unité à un traitement déclaré, et pour les
  **traitements propres à l'unité** (un stockage partagé, un fichier papier, un service externe).
- Exports : **Excel** (format principal, par `TabularSpreadsheet`) et **PDF** (photographie datée).

### Décidé

- Ce que le site sait n'est pas modifiable ; l'unité ajoute, elle ne corrige pas une déclaration.
- Le registre vivant dans le site est la source de vérité ; le PDF ne l'est pas.
- Le registre n'est pas public.

### Pièges

- Un texte saisi par l'unité peut nommer une personne. Il est chiffré au repos et n'entre jamais
  dans le journal.
- Export Excel : SECURITY.md §23 (injection de formules).

---

## IT-09 — Revue annuelle et lien registre → politique

### Résultat (livré)

**La sous-page** : Configuration › RGPD › **Revue**, à l'adresse `/config/rgpd/revue`
(`Core\Http\Controller\PrivacyReviewController`, gabarit `config/rgpd/review.html.twig`), troisième onglet
du rail ; ses deux routes sont `superadmin`. Elle montre la dernière revue (année, date, auteur), si celle
de l'année est à faire, le mois réglé, les changements du registre depuis, et la confirmation explicite :
une case « Le registre des activités de traitement et la politique RGPD ont été revus et, si nécessaire,
mis à jour. » (obligatoire, vérifiée aussi par le serveur) et « Confirmer la revue ».

**La revue annuelle** (`Core\Privacy\Review\PrivacyReviewService`) : le réglage ordinaire
`privacy_review_month` (Paramètres, « Mois de la revue RGPD annuelle », 1 à 12, janvier par défaut ; une
autre valeur se lit janvier). À partir de ce mois, la revue de l'année est due jusqu'à sa confirmation ;
une revue manquée l'an dernier reste due. La confirmation garde son année, sa date et le compte qui l'a
faite (`privacy_review_confirmed_year`, `_at`, `_by`, écrits ensemble) ; une fois ce compte effacé, la page
dit « un compte supprimé ». L'année ne recule jamais : une confirmation dont la revue est antérieure à
l'année déjà confirmée (mois passé de janvier à juin, puis changement confirmé en février) garde cette
année, mais enregistre sa date et son auteur — ceux de la dernière confirmation, comme la page le dit.
Ces quatre réglages sont des traces, pas de la configuration : la réinitialisation « Paramètres par
défaut » les laisse (`ResetSettingsHandler::KEPT_ON_RESET`) et remet le mois à janvier.

**Le lien registre → politique** : `RegisterChange::policyFields()` garde, des champs modifiés, ceux que
la politique peut devoir suivre ; `PrivacyRegisterService` les note avec la référence du traitement
(`declared:<module>/<clé>` ou `unit:<id>`), et la suppression d'un traitement de l'unité, dans le réglage
`privacy_register_policy_changes` (`RegisterPolicyChanges`, du JSON sans aucun texte de l'unité, borné à
cent entrées, avec une marque aléatoire tirée à chaque note pour qu'un même champ modifié deux fois
change quand même le jeton), **dans la transaction de l'écriture du registre**, derrière une lecture verrouillante de
cette seule ligne ; la confirmation verrouille la même ligne, est refusée si les changements ont bougé
depuis l'affichage de la page (jeton), et les vide.

**Les points d'attention** (`Core\Privacy\Review\PrivacyReviewAttentionProvider`) : « Revoir le
registre et la politique RGPD » tant que la revue est due ; « Le registre a changé : la politique RGPD est
peut-être à revoir » tant qu'un changement attend, en citant les champs et les traitements déclarés par
leur nom — un traitement de l'unité seulement comme tel, la page des points d'attention étant ouverte au
chef d'unité. Les deux mènent à la page Revue.

**L'aide** : `docs/help/config-rgpd-revue.md`. **Le registre du cœur** : la déclaration
`processing_register` et `docs/privacy/core.md` section 2.16 disent la date et le compte de la revue.

**Les tests** : `RegisterPolicyChangesTest`, `PrivacyReviewScheduleTest` (mois, année due, revue
manquée), `PrivacyReviewOnMysqlTest` (note dans la transaction du registre, remarque ignorée, note
impossible = écriture annulée, verrou d'une seule ligne prouvé par une seconde connexion, confirmation et
jeton, même champ modifié deux fois, année jamais abaissée, réinitialisation des paramètres, points d'attention sans texte de l'unité, sur MariaDB), `PrivacyReviewControllerOnMysqlTest`
(page, texte échappé, journal avec l'année seule, case obligatoire, jeton CSRF, chef d'unité refusé par le
vrai routeur), `PrivacyReviewControllerRbacTest`, scénario `tests/e2e/specs/rgpd-review.spec.js`.

**Lectures retenues** : une sous-page plutôt qu'un encadré, parce que la revue porte sur le registre et
la politique à la fois ; la **base légale** compte parmi les changements à suivre, en plus des cinq de la
liste (la notice dit la base de chaque finalité), et la suppression d'un traitement de l'unité aussi ; les
personnes concernées, le nom, le support, les mesures de sécurité et les remarques ne comptent pas ;
l'année d'une revue court de son mois à celui de l'année suivante ; la confirmation annuelle vide aussi
les changements du registre (une seule confirmation, aux mots de la feuille de route) ; la relecture face
aux faits de l'IT-07 (« Confirmer la relecture ») reste distincte ; une installation neuve voit la revue
due tout de suite.

### À faire

- Point d'attention annuel « Revoir le registre et la politique RGPD », par
  `Core\Attention\AttentionPointProvider`. Janvier par défaut ; le mois est un réglage ordinaire de
  la page Paramètres. Il reste affiché jusqu'à la confirmation de l'année.
- Dans l'espace RGPD : la date de la dernière revue, et une confirmation explicite, « Le registre
  des activités de traitement et la politique RGPD ont été revus et, si nécessaire, mis à jour. »
- Quand un ajout ou une modification du registre touche une finalité, une catégorie de données, un
  destinataire, un transfert ou une durée, un point d'attention invite à revoir la politique, en
  citant ce qui a changé.

### Décidé

- Aucune modification ni publication automatique de la politique. Aucun e-mail.
- La confirmation garde sa date et son auteur.

### Journal

- `core` / `privacy_review_confirmed`, `info` : `year`, avec le compte.

---

## IT-10 — Les demandes

### Résultat (livré)

**La sous-page** : Configuration › RGPD › **Demandes**, à l'adresse `/config/rgpd/demandes`
(`Core\Http\Controller\PrivacyRequestController`, gabarits `config/rgpd/requests.html.twig` et
`config/rgpd/request.html.twig`), quatrième onglet du rail ; ses six routes sont `superadmin` (la liste,
la recherche de membre du formulaire, la page d'une demande, l'enregistrement, le suivi, la note). La
liste montre d'abord les demandes ouvertes, l'échéance la plus proche en tête, avec « En retard »,
« Échéance proche » et « Prolongée », puis les demandes clôturées, la plus récemment clôturée en tête.
La page d'une demande montre la personne, le demandeur, le statut, les dates et l'échéance, le formulaire
de suivi et les notes.

**Les données** (`Core\Privacy\Request`) : deux tables du cœur, `privacy_requests` et
`privacy_request_notes`, lues et écrites par `PrivacyRequestRepository` seul. En clair : le type, le
statut, le genre de personne concernée, les dates, les identifiants de la fiche ou du compte, et
l'empreinte `email` partagée du cœur pour une adresse. Chiffrés, chacun sous son contexte
`table.colonne` : la personne telle qu'elle a été notée à la réception, le demandeur, le contenu et
chaque note. La personne concernée est **un membre** (choisi par une recherche sur toutes les années,
anciens compris, à partir de deux lettres et vingt résultats au plus ; une fiche absorbée par une fusion
est remplacée par celle qui l'a reçue), **un compte** (trouvé par son adresse de connexion) ou **une
adresse** (toute adresse valable). Elle est à la fois pointée (clés étrangères `ON DELETE SET NULL` ;
la fusion la repointe, `MemberMergeRepository::MEMBER_REFERENCES`) et nommée par son libellé chiffré, si
bien qu'une demande prouve encore la réponse une fois la fiche effacée.

**L'échéance** (`PrivacyRequestDeadline`) : un mois civil après la réception, ramené au dernier jour du
mois quand le jour n'existe pas (31 janvier → 28 ou 29 février) ; la prolongation ajoute deux mois à
cette première échéance (31 janvier → 28 février → 28 avril). Ni week-end ni jour férié ne la déplace.
Une prolongation n'est acceptée qu'annoncée entre la réception et la première échéance, et pas dans le
futur. Une demande est « proche » de son échéance pendant les **7 jours** qui la précèdent, jour même
compris (`APPROACHING_DAYS`, documenté dans la classe et sur la page), « en retard » dès le lendemain.

**Le suivi** : statuts « Reçue » et « En cours » (ouverts), « Traitée », « Refusée » et « Retirée par la
personne » (clos). La clôture note l'heure du serveur dans `closed_at`, gardée d'un statut clos à
l'autre, effacée à la réouverture. Le formulaire porte la `revision` affichée ; `PrivacyRequestService::
update()` lit la ligne sous `FOR UPDATE` dans `TransactionScope`, refuse une autre révision même pour un
enregistrement qui ne change rien (deux envois de la même page : le second est refusé), compare, et
n'écrit ni ne journalise un enregistrement inchangé. Un refus re-rend la page en 422 sur ce qui a été
saisi ; une page périmée montre la demande telle qu'elle est maintenant, avec « Ce que vous aviez
saisi » à côté. Les notes s'ajoutent seulement. La rectification n'a pas d'outil : la page renvoie à la
fiche du membre et à Desk.

**Le point d'attention** (`PrivacyRequestAttentionProvider`) : « N demandes RGPD ont dépassé leur
échéance » (urgent, la plus ancienne échéance) et « N demandes RGPD arrivent à échéance » (la plus
proche) — des nombres et des dates seulement, lus sans rien déchiffrer, car un chef d'unité voit la page
des points d'attention.

**Journal** (`core`, `info`, avec le compte) : `privacy_request_created`,
`privacy_request_status_changed` (`request_id`, `type`, `status`), et deux de plus :
`privacy_request_updated` (avec les CLÉS des champs modifiés) et `privacy_request_note_added`. La purge
journalise `privacy_requests_purged` avec le nombre seul.

**La conservation** : `RetentionPurge` efface à chaque passe, notes comprises, les demandes clôturées
depuis plus de `PrivacyRequest::RETENTION_YEARS` (3) ans, que la durée des anciens membres soit
confirmée ou non ; une demande ouverte n'est jamais effacée. **Déclaré** : la déclaration
`privacy_requests` du cœur (obligation légale, durée fixe), une ligne de la notice (« Vos demandes
d'exercice de vos droits »), `docs/privacy/core.md` sections 2.17 et 3.1. Le fournisseur du cœur reprend
les demandes d'une personne dans sa copie (type, dates, statut — ni contenu, ni demandeur, ni notes) et
les **garde** à l'effacement, en le disant dans l'aperçu.

**L'aide** : `docs/help/config-rgpd-demandes.md`.

**Les tests** : `PrivacyRequestDeadlineTest` (fins de mois, année bissextile, prolongation chaînée,
seuils), `PrivacyRequestOnMysqlTest` (personne pointée et fusion, chiffrement au repos, empreinte
d'adresse, seize refus sans écriture, clôture et réouverture, page périmée y compris inchangée, deux
envois de suite, notes, ordre de la liste, point d'attention sans nom, purge, recherche, copie et
aperçu d'effacement, sur MariaDB), `PrivacyRequestControllerOnMysqlTest` (journal sans nom, 422 sur ce qui
a été saisi sans journal, page périmée, note, 404, chef d'unité refusé par le vrai routeur),
`PrivacyRequestControllerRbacTest`, la purge dans `RetentionPurgeOnMysqlTest`, scénario
`tests/e2e/specs/rgpd-requests.spec.js`.

**Lectures retenues** : la personne concernée ne se change plus après l'enregistrement, et une demande
ne se supprime pas à la main (une erreur se clôture « Retirée par la personne » — lecture amendée à
l'IT-12 : une demande « Reçue », sans note ni copie, peut être supprimée par un superadmin) ; un compte se désigne
par son adresse de connexion ; la prolongation se compte depuis la première échéance, la lecture la plus
prudente ; la réouverture d'une demande close est permise ; les notes sont chiffrées comme le contenu ;
le point d'attention n'existe que pour les demandes ouvertes. **Reste** : l'exécution d'une demande
d'accès ou d'effacement depuis cette page (IT-11).

### À faire

- Sous-page **Demandes** : créer et suivre une demande reçue par un autre canal.
- Pour chaque demande : la personne concernée (un membre, un compte, ou une adresse), le demandeur
  s'il diffère, le type (accès, effacement, rectification, opposition, limitation, portabilité), la
  date de réception, l'échéance à un mois, la prolongation éventuelle de deux mois avec sa date
  d'information, le statut, des notes de suivi.
- Un point d'attention quand une échéance approche ou est dépassée.

### Décidé

- Le contenu d'une demande est chiffré au repos.
- Une demande de rectification renvoie aux écrans existants et à Desk ; elle n'a pas d'outil propre.
- Rétention des demandes closes : **3 ans après la clôture**, sans réglage (inventaire, D5), pour
  pouvoir prouver qu'on a répondu.

### Journal

- `core` / `privacy_request_created`, `privacy_request_status_changed`, `info` : `request_id`,
  `type`, `status`, avec le compte. Ni nom, ni adresse, ni note.

---

## IT-11 — Copie des données et effacement sur demande

### Résultat (livré)

**Deux pages accrochées à une demande**, toutes deux `superadmin` : « Copie des données »
(`/config/rgpd/demandes/{id}/copie`, `Core\Http\Controller\PrivacyRequestCopyController`, gabarit
`config/rgpd/request_copy.html.twig`) pour une demande d'accès ou de portabilité, « Effacement »
(`/config/rgpd/demandes/{id}/effacement`, `PrivacyRequestErasureController`, gabarit
`config/rgpd/request_erasure.html.twig`) pour une demande d'effacement. La page d'une demande ouverte
porte le lien qui correspond à son type. **Qui** : `PrivacyRequestSubjects::subjectOf()` résout
exactement ce que la demande désigne, par le `PrivacySubjectResolver` de l'IT-04 — une fiche (et celles
qu'une fusion y a versées), un compte (et son adresse), une adresse (et ses comptes). Un compte ou une
adresse n'apporte aucune fiche de membre : la copie d'un parent ne contient pas les données de ses
enfants ; il faut une demande faite pour l'enfant.

**La relecture** : la page lit la capacité 2 (`PrivacyOrchestrator::export()`) et montre chaque partie
du site, chaque bloc, chaque ligne et chaque fichier, chacun avec une case pour l'écarter, et un champ
« Passages à masquer » (un par ligne, de 2 à 200 caractères, 50 au plus) : chaque occurrence, dans
chaque valeur, sans égard à la casse, devient « [passage masqué] » (`PrivacyExportReview`). Une pièce
jointe ne se masque pas, elle s'écarte. Le formulaire porte l'empreinte des données affichées
(`PersonalDataFingerprint`, SHA-256 sur le numéro de la demande et tout ce que la page montre) ;
l'affichage est journalisé `privacy_export_reviewed` (`info`, des nombres).

**La préparation** (`PrivacyExportService::prepare()`) refuse, sans rien garder, un hébergeur dont
libzip ne sait pas chiffrer (message en français, aucun repli en clair), une autre préparation de la
même demande en cours (`AdvisoryLock` `privacy_export:{id}`, délai 0), des données qui n'ont plus
l'empreinte affichée (la page les remontre), une position qui n'existe pas, et — dans
`TransactionScope`, la demande et sa copie lues `FOR UPDATE` — une demande close ou d'un autre type, ou
une copie déjà en préparation. Sinon elle applique la relecture **tout de suite** aux données qu'elle
vient de vérifier (`ReviewedCopy` : ce qui a été écarté ou masqué en est absent, pas caché), génère le
mot de passe (`BackupPasswords::generate()`), remplace la copie précédente et enregistre dans
`privacy_exports` (une par demande) la copie relue et le mot de passe, **chiffrés**
(`privacy_exports.copy`, `privacy_exports.password`), puis programme `core`/`privacy_export_build`
avec le seul `export_id`, dans la même transaction. Le mot de passe est affiché dans la réponse à ce
POST (`no-store`), une seule fois, nulle part ailleurs.

**Le téléchargement ne consomme la copie qu'une fois le transfert accepté** (#1748). `PrivacyExportService::beginDownload()` vérifie
que la copie se télécharge et date l'archive, sans rien réclamer ; la réponse du contrôleur porte la réclamation
(`PrivacyExportDownload::claim()`, à usage unique) dans `Response::whenAccepted()`. Elle s'exécute à `Response::settle()` :
quand `InstalledAppFileInterceptor` accepte le fichier, ou en fin de `public/index.php` pour tout autre transfert. Un refus
de l'application installée (plus de 64 Mio, 20 documents déjà gardés) ne règle rien : la copie reste prête. Le mécanisme sert
à toute réponse à usage unique.

**La génération** en tâche de fond (`Task\BuildPrivacyExportHandler` → `build()`) réserve la ligne,
vérifie que la demande est toujours ouverte et du bon type et que la personne existe encore, relit la
copie relue — **jamais les données à nouveau** : ce qui arrive entre-temps (une notification, une
connexion, un e-mail envoyé) n'est ni envoyé sans relecture, ni une raison d'échouer — et écrit le ZIP
(`PrivacyExportArchive`) : `copie-des-donnees.html` (une page autonome, tout échappé),
`donnees.json` (le même contenu, clés en français) et `pieces/001.pdf`…, noms d'entrée toujours ceux
du site. Chaque entrée est AES-256, chaque réponse de `setEncryptionName()` vérifiée, l'archive relue
une fois fermée pour prouver qu'aucune entrée n'est en clair ; le contenu passe à libzip depuis la
mémoire, les fichiers chiffrés déchiffrés au vol, si bien qu'aucun fichier en clair ne touche le disque.
Les pièces sont lues à ce moment, par leur chemin de stockage et seulement sous la racine : une pièce
disparue ou illisible est dite dans le document. L'archive, nommée par 128 bits aléatoires, vit dans
`storage/temp/privacy-exports/` (0700, hors du web et de toute sauvegarde). La copie passe « Prête à
télécharger », la copie relue et le mot de passe sont effacés de la ligne et une note de suivi (des
nombres) s'ajoute à la demande, dans une transaction ; un échec est noté par un code
(`PrivacyExport::FAILURES`, une phrase française chacun), sans rien garder.

**Le téléchargement** : la page interroge `GET …/copie/etat` (un état et un libellé, rien d'autre,
`public/assets/js/privacy-export-status.js`) et met à jour le libellé. La page qui montre le mot de passe
n'est **jamais quittée d'elle-même** (`data-password-shown="1"`) : le site oublie le mot de passe dès
l'archive écrite, la quitter le perdrait. La copie prête, le script fait seulement apparaître le lien
« J'ai noté le mot de passe — voir la copie », rendu masqué par le serveur, que la personne suit
elle-même. Sans mot de passe à l'écran, la page se rouvre par son adresse, construite à partir du
numéro de la demande — jamais un rechargement, qui renverrait la préparation. `POST …/copie/telecharger` (CSRF) ne sert la copie
qu'une fois, au seul compte qui l'a préparée, tant que la demande est ouverte et avant son expiration
(une réservation atomique) ; le fichier est mis de côté sous un nouveau nom, envoyé par PHP puis
supprimé, et une note s'ajoute. `POST …/copie/supprimer` supprime la copie dans tout état. La copie et
son archive disparaissent aussi à la clôture de la demande ou au changement de son type
(`PrivacyRequestService::update()`), et **24 heures** après la préparation au plus tard
(`core`/`privacy_export_purge`, semée chaque jour et avancée à la première expiration, qui balaie aussi
tout fichier que plus aucune copie ne nomme).

**L'effacement** (`PrivacyRequestErasureService`) : la page montre l'aperçu du moteur de l'IT-04
(`ErasureContext` d'origine `request`, avec `request_id`), journalisé `privacy_erasure_previewed` avec
des nombres, dit quand le membre est inscrit dans une année scoute pas encore finie (le prochain import
Desk le recréera ; l'effacer reste possible), et demande une **confirmation renforcée** : une case dont
la phrase cite les comptes de l'aperçu (« N donnée(s) supprimée(s), N anonymisée(s) et N gardée(s), dans
N partie(s) du site ») et « EFFACER N » à taper, N étant le nombre de données supprimées. Le formulaire
porte la révision de la demande et un jeton (SHA-256 du numéro, de la révision et de
`ErasurePreviewReport::fingerprint()`). L'exécution prend `AdvisoryLock` `privacy_request_erasure:{id}`
(délai 0), vérifie la révision, recalcule l'aperçu et compare le jeton, puis appelle
`PrivacyOrchestrator::erase()` avec cet aperçu comme aperçu approuvé, une fermeture qui relit la demande
`FOR UPDATE` dans la transaction SERIALIZABLE du moteur (même révision, ouverte, toujours un effacement)
et une fermeture `$alongside` — nouveau dernier argument du moteur, appelé après tous les modules et
avant la validation — qui ajoute la note de suivi (des nombres) et avance la révision : une seconde
confirmation de la même page, à la suite ou en même temps, est refusée. Le statut reste au
superadministrateur, qui répond encore à la personne.

**Journal** : `core`/`privacy_export_prepared` et `privacy_export_downloaded` en `security`, avec
`request_id`, `export_id` et le compte ; `privacy_export_failed` (un code, la classe d'erreur au plus),
`privacy_export_discarded`, `privacy_exports_purged` (des nombres), `privacy_export_reviewed` et
`privacy_erasure_previewed` (des nombres). L'effacement écrit les lignes de l'IT-04
(`privacy_erasure_done`, `_failed`, `_files_pending`) avec `origin: request` et `request_id`
(`ErasureContext::$requestId`). Jamais un nom, une adresse, un passage, un contenu ni le mot de passe.

**Déclaré** : la déclaration `privacy_requests` du cœur (finalité, données, durée, avec
`PrivacyExport::LIFETIME_HOURS`), `docs/privacy/core.md` sections 2.17 et 3.1 et le paragraphe des
notes internes, `SECURITY.md`, `ARCHITECTURE.md` (§ 8.7ter). **L'aide** :
`docs/help/config-rgpd-demandes-copie.md`, `docs/help/config-rgpd-demandes-effacement.md`, et
`config-rgpd-demandes.md` qui renvoie aux deux.

**Les tests** : `PrivacyExportReviewTest` (positions, masques, empreinte, la copie relue et son JSON,
une copie stockée d'une autre forme refusée entière), `PrivacyExportArchiveTest` (chaque entrée
AES-256, rien en clair sur le disque, ce qui est écarté ou masqué absent, un hébergeur sans
chiffrement, une pièce hors de la racine, les noms de fichier forgés, le balayage),
`PrivacyRequestAnswerOnMysqlTest` (copie de bout en bout, un seul téléchargement, par le seul compte
préparateur, une relecture d'autres données refusée, l'archive qui ne contient que ce qui a été relu,
la copie d'un parent sans les fiches de ses enfants, clôture, purge, effacement confirmé, aperçu périmé,
deux confirmations à la suite ou en même temps, membre actif signalé, sur MariaDB),
`PrivacyRequestAnswerControllersOnMysqlTest`, `PrivacyRequestAnswerControllersRbacTest`,
`CorePersonalDataOnMysqlTest` (les notes internes avec leur texte), `tests/js/privacy-export-status.test.js`,
et le scénario `tests/e2e/specs/rgpd-request-answer.spec.js` (relecture, mot de passe, vraie tâche de
fond, téléchargement unique ; effacement sur la seule confirmation qui cite les comptes).

**Lectures retenues** :

- Une table `privacy_exports`, une copie par demande, plutôt qu'une ligne de `scheduled_actions` ou un
  fichier seul : son état, son compte et son expiration doivent se lire sans déchiffrer.
- L'archive est écrite à partir de **la copie relue, figée au moment où la relecture est envoyée**, et
  non des données relues par la tâche : sur le compte d'un superadministrateur, une notification ou un
  e-mail arrive à chaque passage du cron, et une copie qui échoue dès que la fiche bouge ne pourrait
  jamais être préparée. Les pièces jointes, elles, sont lues à la génération.
- Le mot de passe est affiché une fois, dans la réponse à la préparation, et gardé chiffré jusqu'à la
  génération seulement ; il n'est ni journalisé ni redonné.
- Durée de vie : **24 heures** après la préparation, téléchargée ou non.
- Données structurées en **JSON** seulement (la feuille de route disait « CSV ou JSON ») : des blocs de
  colonnes différentes tiennent dans un seul fichier.
- Un passage masqué l'est partout dans la copie, sans égard à la casse, et non à un endroit précis.
- Les notes internes du Staff sur une fiche (cœur) sont dans la copie avec leur texte et leur date,
  jamais leur auteur (décidé) ; les textes libres du Staff des modules (inscriptions, présences) restent
  annoncés sans être copiés, comme avant.
- Le parent sans l'enfant découle de la résolution : une demande faite pour un compte ou une adresse
  reprend ce que les modules rattachent à ce compte ou à cette adresse, jamais une fiche de membre.
- L'effacement ne change pas le statut de la demande : une note et une nouvelle révision.
- La confirmation renforcée : la case qui cite les comptes et « EFFACER N » tapé.
- Seul le compte qui a préparé la copie peut la télécharger.

**Le scénario** recule d'un jour la sauvegarde automatique qu'une instance neuve a d'échéance
(`scripts/e2e-support.php defer-auto-backup`) avant de lancer le planificateur : sans cela, le premier
passage archive toute l'instance et tient la file plusieurs minutes. La sauvegarde reste testée là où
elle est le sujet.

**Reste** : les règles de conduite et la clôture du chantier (IT-12).

### À faire

- Depuis une demande d'accès : préparer le dossier par la capacité 2 du contrat. Un écran de
  **relecture** montre chaque bloc et permet d'en écarter un ou de masquer un passage qui concerne
  un tiers.
- Le dossier final : un **ZIP chiffré**, avec un document lisible, les données structurées (CSV ou
  JSON) et les pièces. Le mot de passe est affiché à part, pour être transmis par un autre canal.
- Génération en tâche de fond ; archive temporaire, supprimée après téléchargement ou après un
  délai court.
- Depuis une demande d'effacement : l'aperçu puis l'exécution, par le moteur de l'IT-04.

### Décidé

- Les notes internes sur un membre ne sont pas exclues d'office d'une demande d'accès.
- L'effacement sur demande exige une confirmation renforcée, qui cite les comptes de l'aperçu.
- Une demande d'effacement d'un membre encore actif est possible, et l'écran dit ce qu'elle
  implique : le prochain import Desk le recréera s'il y figure toujours.

### Journal

- `core` / `privacy_export_prepared`, `privacy_export_downloaded`, `security` : `request_id`, avec
  le compte.
- L'effacement écrit les lignes de l'IT-04, avec `origin: request` et `request_id`.

### Pièges

- **Le chiffrement du ZIP dépend de l'hébergeur.** `Core\Maintenance\BackupPasswords` connaît le
  cas d'un libzip qui ne sait pas chiffrer. Ici il n'y a pas de repli en clair : sans chiffrement,
  l'export est refusé avec un message.
- L'archive ne doit jamais être servie depuis une adresse publique, ni survivre à la demande.
- Le dossier d'un parent ne contient pas les données de ses enfants, sauf demande faite pour eux.

---

## IT-12 — Règles, documentation et clôture

### À faire

- AGENTS.md : la règle finale. Obligatoire, la déclaration du module ; le `PRIVACY.md` quand il y a
  quelque chose à expliquer ; la notice seulement pour une nouvelle catégorie. Dire que la notice
  ne doit pas regrossir, et nommer le test qui la garde.
- `docs/module-development.md`, ARCHITECTURE.md, SECURITY.md, l'aide.
- Relire la notice contre le registre : chaque durée, chaque destinataire, chaque base légale.
- Supprimer ce qui ne sert plus : l'ancien fichier `rgpd_default.html` s'il en reste une trace, les
  réglages des modes.

### Ajouts décidés par le mainteneur

- « Paramètres par défaut » ne touche plus aux réglages internes (non modifiables sur Réglages), avec
  des tests. Lecture corrigée à la revue de la PR : `editable` faux ne veut pas dire « interne » (voir
  le résultat).
- La suppression limitée d'une demande : superadmin, seulement « Reçue » et sans note ; journal sans
  donnée personnelle ; POST destructif avec CSRF et confirmation ; tout autre état refusé en français.
- Une section qui rappelle les points juridiques ouverts et renvoie au ticket public #1738.

### Résultat (livré)

**La règle finale** est dans `AGENTS.md`, § « RGPD — documenting what the site processes », en trois
lignes : la déclaration est obligatoire, le `PRIVACY.md` vient quand il y a quelque chose à expliquer,
la notice ne change que pour une nouvelle catégorie (de données, de finalité, de base légale ou de
destinataire). La déclaration est gardée par un nouveau test,
`ModulesHoldingPersonalDataAnswerTheRgpdContractTest::testEveryModuleWithADataProviderDeclaresItsProcessings()` :
un module qui répond pour une personne déclare aussi ce qu'il en fait. La notice ne doit pas regrossir :
`PrivacyNoticeTest::testTheNoticeStaysUnder1500WordsWithEveryModuleActive()` la garde, et la règle
interdit d'en relever le seuil. Repris dans `docs/module-development.md`, ARCHITECTURE.md §8.7ter et
`docs/privacy/README.md`.

**La notice relue contre le registre.** Les durées venaient déjà toutes d'une déclaration (test de
l'IT-05). Deux nouveaux tests lisent chaque module activé seul : chaque base légale déclarée figure
sur la ligne de finalité qui couvre sa déclaration (`PURPOSE_OF`), chaque destinataire déclaré entre dans une des catégories de
destinataires de la notice (`RECIPIENT_KINDS`). Ils ont trouvé trois manques, comblés : la finalité
« Répondre à vos demandes sur vos données » (obligation légale : les demandes et le registre du
cœur), la finalité des inscriptions à un évènement d'Actualités (contrat), et les destinataires autres
que le Staff — les autres membres et leurs familles (`PrivacyNotice::OTHER_RECIPIENTS` : Discussions,
Covoiturage, Photos, Trombinoscope, Calendrier, Rétrospectives), le public (Actualités, Réseaux
sociaux) et le locataire (Locations), chacun seulement tant qu'un module concerné est actif. La notice
passe de 1 299 à 1 390 mots, tous modules actifs.

**Ce qui ne servait plus.** Le paragraphe de provenance qui nommait `core/View/rgpd_default.html` est
retiré des 25 `PRIVACY.md` et de `docs/privacy/core.md`. Les réglages des modes avaient disparu à
l'IT-07 ; le bloc `GenerationModeRetirement` et son marqueur `rgpd_generation_mode_retired` restent,
pour les installations qui se mettent à jour depuis une version antérieure. Les mentions dans
`inventory.md` et dans ce fichier sont de l'histoire et restent.

**« Paramètres par défaut »** (`SettingRepository::resetAllToDefaults()`) remet tous les réglages à
leur défaut, comme avant, qu'ils soient sur la page Réglages ou non : `editable` faux dit qu'un
réglage s'écrit depuis un écran à lui (décisions automatiques des inscriptions, année du barème des
cotisations, destination des sauvegardes hors site, délégué…), pas qu'il n'est pas de la
configuration. Seules restent les clés du cœur que `ResetSettingsHandler::KEPT_ON_RESET` nomme, chacune
avec ce que son défaut casserait : les traces de la revue annuelle (l'historique réécrit) et le
marqueur du retrait des modes, `GenerationModeRetirement::DONE_SETTING` (remis à « pas fait », le
retrait se rejouerait et viderait le texte publié de l'unité, `GenerationModeRetirementOnMysqlTest`).
Dans le doute, une clé est remise. Tests : `SettingServiceTest`, `SettingResetMysqlTest` (moteur de
production, sur les vrais manifestes ; il fige la liste des clés gardées).

**La suppression d'une demande enregistrée par erreur** : `POST /config/rgpd/demandes/supprimer`
(`superadmin`, CSRF, `data-confirm` en français), `PrivacyRequestService::delete()` — sous la lecture
verrouillée de la demande, dans la transaction du `DELETE` : la révision affichée, le statut « Reçue »,
aucune note, aucune copie des données. Tout autre état est refusé par une phrase française (422, la page
de la demande). Journal `privacy_request_deleted` (`security`) : `request_id` et le compte, rien
d'autre. Tests : `PrivacyRequestOnMysqlTest`, `PrivacyRequestControllerOnMysqlTest`,
`PrivacyRequestControllerRbacTest`, scénario `rgpd-requests.spec.js`.

**Les points juridiques ouverts** sont rappelés dans `docs/privacy/README.md`, § « Points juridiques à
faire valider », avec un renvoi au ticket #1738, et signalés dans l'aide de Configuration › RGPD ›
Revue (la revue annuelle est le moment de voir s'ils ont été tranchés).

**Lectures retenues** : une demande qui a une copie des données
est refusée plutôt que supprimée avec elle ; une demande rouverte revenue à « Reçue » sans note est
supprimable ; le journal de la suppression est au niveau `security` ; le bloc de retrait des modes est
gardé ; les destinataires sont classés en quatre catégories (Staff — y compris le mainteneur du
tableau de bord du support —, membres et familles, public, locataire).

---

## Récapitulatif

| # | Itération | Schéma | Risque |
|---|---|---|---|
| IT-01 | Inventaire et analyse | — | décisions ; compte rendu au mainteneur |
| IT-02 | Contrat RGPD des modules | — | moyen : la forme engage 28 modules |
| IT-03 | Les modules répondent | trois clés `NOT NULL` sans cascade | volume |
| IT-04 | Effacement et purge | agrégats, réglage | **élevé : suppression de données** |
| IT-05 | Notice courte | — | moyen : 280 assertions à déplacer ; compte rendu au mainteneur |
| IT-06 | Versions et prise de connaissance | deux tables, `magic_links` | moyen : touche la connexion de tous |
| IT-07 | Espace RGPD et IA | réglages | faible |
| IT-08 | Registre | deux tables | faible |
| IT-09 | Revue annuelle | réglages | faible |
| IT-10 | Demandes | une table | faible |
| IT-11 | Copie et effacement sur demande | une table | **élevé : données d'une personne hors du site** |
| IT-12 | Règles et clôture | — | faible |

**Le prix de cet ordre.** La page actuelle, avec ses mentions fausses, reste en ligne jusqu'à
l'IT-05, donc pendant une analyse et un passage sur chaque module. C'est accepté parce que les
installations sont en test. Si une unité entre en production avant l'IT-05, livrer d'abord la
notice, avec pour les anciens membres la phrase « conservées tant que l'unité ne les supprime
pas ; effacées sur demande ».

---

## Points juridiques à faire valider

Suivis publiquement dans le ticket #1738 et rappelés dans `docs/privacy/README.md`.
Rappelés dans le compte rendu de l'IT-05. Ils ne bloquent pas les itérations ; ils sont à confirmer
avant qu'une unité publie la notice en production.

1. Le statut de l'unité (association de fait ou ASBL) et son rapport à la fédération pour les
   données venues de Desk : responsables distincts, ou conjoints au sens de l'article 26. Il décide
   aussi de la durée des pièces comptables (5 ans par défaut pour Finances, 7 pour Locations).
2. La base légale des photos, au regard de ce que la fédération fait signer.
3. Qu'aucun refus d'inscription n'est automatique (`AutomaticAcceptancePolicy` n'accepte que).
4. L'âge de 13 ans pour la création d'un compte par un enfant (loi du 30 juillet 2018, article 7).
5. Une relecture d'ensemble par un juriste ou par la fédération, qui a peut-être un modèle pour
   ses unités.
6. La base du traitement du handicap reçu de Desk (`member_years.handicap_encrypted`), donnée de
   santé au sens de l'article 9, reçue sans consentement recueilli par le site.
7. La justification des 5 ans après le départ : la page actuelle invoque la prescription en
   responsabilité civile, qui pour un mineur ne court en principe qu'à sa majorité.

---

## Texte de départ de la notice

Les passages entre crochets sont remplis par le site. Une ligne marquée « si actif » n'apparaît que
si le module l'est. Les durées ont été recoupées une à une à l'IT-01 (`docs/privacy/inventory.md`,
section 8) ; le tableau de la section 8 ci-dessous en tient compte.

> **Protection de vos données personnelles**
> *Dernière mise à jour : [date de la version]*
>
> **1. Qui est responsable de vos données**
> L'unité scoute [nom de l'unité], affiliée à la fédération Les Scouts ASBL et représentée par son
> Staff d'unité, est responsable du traitement de vos données sur ce site.
> Pour toute question ou pour exercer vos droits : [adresse de contact].
> [si l'unité a désigné un délégué à la protection des données : ses coordonnées. Sinon, la
> notice n'en dit rien : la mention n'est due que s'il y en a un.]
>
> **2. D'où viennent vos données**
> - De Desk, la plateforme de la fédération, où l'unité inscrit ses membres : identité,
>   coordonnées, section, fonction. La fédération les traite selon [sa propre politique].
> - De vous, quand vous créez un compte, remplissez un formulaire ou complétez votre espace
>   personnel.
> - De l'usage du site : connexions et actions sensibles, pour la sécurité.
>
> **3. Pourquoi nous les utilisons**
>
> | Finalité | Données | Base légale |
> |---|---|---|
> | Gérer l'unité : membres, sections, présences | Identité, coordonnées, date de naissance, section, fonction | Intérêt légitime de l'unité à organiser ses activités |
> | Vous donner accès au site | Adresse e-mail, mot de passe ou clé d'accès | Intérêt légitime |
> | Communiquer avec les familles | Adresse e-mail, téléphone | Intérêt légitime ; vous pouvez vous désinscrire des envois groupés |
> | Traiter une demande d'inscription (si actif) | Identité de l'enfant et des parents, coordonnées | Mesures prises à votre demande avant l'inscription |
> | Percevoir les cotisations et les paiements (si actif) | Identité, montants, références de paiement | Intérêt légitime ; obligations comptables |
> | Louer nos locaux (si actif) | Identité et coordonnées du locataire, contrat, paiements | Exécution du contrat ; obligations comptables |
> | Conserver une fiche santé (si actif) | Allergies, traitements, personnes à prévenir, médecin | Votre consentement explicite |
> | Partager les photos des activités dans des espaces réservés (si actif) | Photos et vidéos | Intérêt légitime ; vous pouvez vous y opposer ou demander un retrait |
> | Publier une photo publiquement | Photos | Votre accord |
> | Protéger le site | Adresse IP, journal des actions sensibles | Intérêt légitime |
>
> **4. Ce qui est obligatoire**
> L'identité et les coordonnées sont nécessaires pour inscrire un membre. La fiche santé, la photo
> de compte, la signature enregistrée et les notifications sont facultatives : le site fonctionne
> sans elles.
>
> **5. Enfants**
> La plupart des membres sont mineurs. Leurs données sont fournies par leurs parents ou
> représentants légaux, qui exercent leurs droits pour eux. À partir de 13 ans, un enfant peut
> créer son propre compte.
>
> **6. Qui reçoit vos données**
> - Les animateurs et le Staff d'unité, selon leur rôle : un animateur voit sa section, un
>   trésorier les comptes dont il a la charge.
> - La fédération Les Scouts, pour l'affiliation et l'assurance.
> - Nos prestataires techniques, qui agissent sur nos instructions : [liste réelle des
>   sous-traitants configurés].
>
> Vos données ne sont ni vendues ni utilisées à des fins publicitaires.
>
> **7. Hors de l'Union européenne**
> [Nos prestataires traitent vos données dans l'Espace économique européen.]
> [ou : Certaines données sont traitées aux États-Unis par [prestataire]. Ces transferts sont
> encadrés par les clauses contractuelles types de la Commission européenne ou par le cadre de
> protection des données UE–États-Unis. Vous pouvez en demander une copie à l'adresse ci-dessus.]
> [si les notifications sont actives : Si vous activez les notifications sur votre appareil,
> elles transitent, chiffrées, par le service de votre navigateur (Google, Apple ou Mozilla), qui
> peut se trouver hors d'Europe.]
>
> **8. Combien de temps**
>
> | Données | Durée |
> |---|---|
> | Fiche d'un membre | Tant qu'il est membre, puis [durée réglée] après la fin de sa dernière année scoute ; elle est alors effacée, et seules des statistiques anonymes sont gardées, hors les pièces comptables citées plus bas |
> | Compte | Tant qu'une fiche de membre conservée porte son adresse ; sinon [durée réglée] après la dernière connexion ; supprimé sur demande. Le compte d'un administrateur du site est gardé tant qu'il a ce rôle |
> | Demande d'inscription (si actif) | [durée réglée] après sa clôture |
> | Fiche santé (si actif) | [durée réglée] sans usage, ou dès que vous l'effacez |
> | Comptes et justificatifs (si actif) | [durée réglée] après la clôture de l'exercice |
> | Locations (si actif) | [durée réglée] après la clôture de l'exercice du séjour |
> | Messages des groupes de discussion (si actif) | [durée réglée] après la dernière activité, sauf message épinglé |
> | Photos des activités (si actif) | Tant que l'unité ne les supprime pas ; retirées sur demande |
> | Journal de sécurité | [durée réglée] ; il contient l'adresse IP |
> | Liens de connexion | Valables 15 minutes ; leur trace est supprimée par la purge quotidienne, au plus tard le surlendemain |
> | Sauvegardes | Quelques exemplaires, remplacés au fil des nouvelles sauvegardes ; une donnée effacée peut y subsister jusqu'au remplacement de la dernière qui la contient |
>
> Valeurs par défaut aujourd'hui : fiche d'un membre et compte, 5 ans ; demande d'inscription,
> 2 ans ; fiche santé, 18 mois ; comptes et justificatifs, 5 ans ; locations, 7 ans ; messages des
> groupes, 24 mois ; journal de sécurité, 2 ans. Aucune « [durée réglée] » n'est recopiée : celles
> du cœur (fiche, compte, journal) sont lues dans les réglages du cœur, celles d'un module dans sa
> déclaration (IT-02) et son réglage.
>
> **9. Décisions automatisées**
> Si l'unité l'active, le site peut accepter automatiquement une demande d'inscription qui remplit
> les critères. Il ne refuse jamais automatiquement : un refus est toujours décidé par une
> personne. Quand une intelligence artificielle est utilisée, elle propose et une personne décide.
>
> **10. Sécurité**
> Les données personnelles sont chiffrées dans la base de données, les échanges avec le site sont
> chiffrés, et l'accès dépend du rôle de chacun. En cas de violation de données devant être
> notifiée, l'unité en informe l'Autorité de protection des données dans les meilleurs délais et,
> si possible, dans les 72 heures après en avoir pris connaissance.
>
> **11. Vos droits**
> Vous pouvez à tout moment obtenir une copie de vos données, les faire corriger ou effacer, en
> limiter l'usage ou vous y opposer, les recevoir dans un format réutilisable, et retirer un
> consentement que vous avez donné.
> Écrivez à [adresse de contact]. Nous répondons dans un délai d'un mois, qui peut être prolongé de
> deux mois si la demande est complexe ; nous vous en informons alors.
> Si vous estimez que vos droits ne sont pas respectés, vous pouvez introduire une réclamation
> auprès de l'Autorité de protection des données, rue de la Presse 35, 1000 Bruxelles,
> www.autoriteprotectiondonnees.be.
>
> **12. Cookies**
> Le site utilise des cookies nécessaires à son fonctionnement. Les autres ne sont déposés qu'avec
> votre accord. La liste et vos choix se trouvent sur [la page des préférences cookies].
>
> **13. Pour aller plus loin**
> Le fonctionnement détaillé du logiciel, tous modules confondus, est documenté publiquement :
> [lien vers le sommaire, à la version installée]. Cette page est mise à jour quand nos pratiques
> changent. [à partir de l'IT-06 : Les versions précédentes restent consultables.]

---

## Clôture

**Dès que ce fichier est fusionné sur `main` et que #1672 y renvoie** :

- Fermer **#724**, **#740** et **#1471** comme remplacés par #1672. Leur contenu est repris ici :
  #724 dans les IT-05 à IT-11, #740 dans les IT-01, IT-04 et IT-11, #1471 dans l'IT-04.
- L'ancienne roadmap `CHANTIER-rgpd-acceptations.md` et sa maquette sont supprimées par la PR qui
  ajoute ce fichier. #626 est déjà fermé.

**À la fin de l'IT-05** : fermer **#616**.

**À la fin de l'IT-12, et pas avant** : fermer **#1672**.

Ce chantier écarte délibérément deux choses que les tickets remplacés demandaient ou supposaient,
et qui deviennent des tickets à part si elles sont souhaitées : le suivi par membre des prises de
connaissance sous forme de liste filtrable avec rappel par e-mail (#626), et une case de droit à
l'image dans le formulaire d'inscription.
