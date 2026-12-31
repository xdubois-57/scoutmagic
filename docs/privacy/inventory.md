# Inventaire des données personnelles — IT-01 du chantier RGPD

Livrable de l'IT-01 de `docs/chantiers/CHANTIER-rgpd.md` (issue #1672). Relevé sur `main`
`3fb9002` plus la roadmap (`53c0901`). Aucun code n'a changé pour l'écrire.

**À quoi il sert.** L'IT-02 y lit la forme du contrat ; l'IT-03 la liste des tables que chaque
fournisseur doit couvrir ; l'IT-04 la définition d'un ancien membre, les réglages, les agrégats et
les pièges de l'effacement ; l'IT-05 les durées vraies de la notice ; l'IT-10 la durée des
demandes closes.

**Comment le lire.**

- Chaque durée a sa preuve `fichier:ligne`. « **non appliquée** » : rien dans le code ne supprime
  la donnée, quelle que soit la promesse de la page actuelle. « non vérifié » : je ne l'ai pas lu.
- Personnes : **M** membre (animé ou animateur, une fiche Desk), **C** titulaire d'un compte (un
  parent, un membre, un animateur : une adresse e-mail), **A** animateur ou staff agissant (auteur,
  décideur), **T** tiers sans fiche ni compte (locataire, expéditeur d'un courrier, contact
  externe, demandeur d'inscription, propriétaire d'un lieu de camp).
- Bases légales, notées en abrégé : **IL** intérêt légitime (art. 6.1.f), **PC** contrat ou
  mesures précontractuelles (6.1.b), **OL** obligation légale (6.1.c), **CE** consentement
  explicite (9.2.a), **AC** accord (6.1.a). Elles sont proposées par une revue du code ; les
  points fragiles sont repris dans « Points juridiques » plus bas.
- Sort à l'effacement d'une personne : **supprimée**, **anonymisée** (le lien vers la personne
  disparaît, le reste demeure), **conservée** (avec la raison et sa propre échéance).
- « Membre » désigne la personne persistante (`members.id`) **et toutes les fiches absorbées par
  une fusion** (`members.merged_into_member_id`, ARCHITECTURE.md §8.80) : une donnée restée sous
  l'identifiant absorbé appartient à la même personne.

---

## 1. Décisions

Prises ici, comme la roadmap le demande. Chacune s'applique par défaut ; seules les questions de la
section 6 restent ouvertes.

### D1 — Ancien membre et point de départ du délai

**Un ancien membre est une personne (`members`, fiches absorbées comprises) dont aucune ligne
`member_years` n'appartient à une année scoute qui n'est pas encore terminée.** Le délai de
conservation part de **la date de fin (`scout_years.end_date`) de la dernière année scoute où la
personne a une ligne `member_years`**, active ou non.

Pourquoi ce critère et pas un autre :

- **Le marquage de départ ne convient pas.** `member_years.leaving` est une prévision posée par le
  staff ou par la réponse de la famille, propre à une année et remise à zéro à l'import suivant
  (`core/Member/DepartureService.php:13-24`, `schema/core.sql:418-428`). Un membre marqué peut
  revenir ; un membre parti sans marquage est la règle.
- **Le départ réel, le site le constate par l'absence.** Un membre qui ne revient pas n'a
  simplement pas de ligne pour l'année suivante. Un membre retiré de Desk en cours d'année garde sa
  ligne avec `is_active = 0` (`core/Import/MemberYearRepository.php:601-605`, appelé par
  `core/Import/DeskImportService.php:151`) : compter depuis la fin de cette année-là, et non de la
  précédente, garde un peu plus longtemps, jamais moins. C'est le sens sûr.
- **`end_date` est toujours renseignée** (`schema/core.sql:6-13`, `NOT NULL`), et c'est déjà le
  repère de la purge des locations (`modules/rental/src/Service/RentalRetentionService.php:100-113`).
- **Une année préparée compte.** Un membre déjà importé dans l'année suivante (année du staff) n'est
  pas ancien, puisque cette année n'est pas terminée.
- Une unité qui cesse d'importer voit tous ses membres devenir anciens à la fin de la dernière année
  importée : c'est le comportement attendu.

Conséquence pour l'IT-04 : la sélection est une seule requête sur `member_years` ⨝ `scout_years`,
regroupée par personne, sans lire aucune table de module.

**Une fiche absorbée par une fusion n'a plus aucune ligne `member_years`** : la fusion les a
repointées vers la fiche gardée (`core/Member/Duplicate/MemberMergeRepository.php:43`). Cette
requête ne la trouve donc pas. Elle **suit la fiche qui l'a absorbée** (`merged_into_member_id`)
et est effacée dans la même passe ; l'IT-04 l'écrit comme une seconde sélection, et un test le
garde.

### D2 — Durée par défaut : 5 ans, réglage `privacy_former_member_retention_years`

**5 ans après la fin de la dernière année scoute**, comme le propose la roadmap. Le code ne donne
pas de raison d'en changer : c'est déjà la durée par défaut de Finances
(`modules/finance/src/Task/PurgeOldMovementsHandler.php:67`), et rien d'autre ne s'appuie sur une
autre durée pour les membres.

Le réglage est un réglage du cœur, `privacy_former_member_retention_years`, type `number`,
validation `^[1-9][0-9]*$` comme `journal_retention_days` (`public/index.php:920-932`). **Une
valeur absente, vide ou illisible retombe sur 5, jamais sur zéro.** Une valeur présente mais
invalide (vide, « 0 », texte) est signalée au journal, comme Finances le fait depuis #1442
(`modules/finance/src/Task/PurgeOldMovementsHandler.php:139-172`) ; un réglage absent prend la
valeur par défaut sans entrée de journal, comme là-bas.

Le compte (personne **C**) suit une règle à part, qui dérive de la même durée :

- un compte est conservé tant qu'une fiche de membre **non effacée** porte son adresse
  (`member_years.email_blind_index`, `member_emails.email_blind_index`), ou tant qu'il est
  superadmin ;
- sinon, il est effacé par la même purge, **[durée réglée] après sa dernière connexion**
  (`user_accounts.last_login_at`, à défaut `created_at`).

Raison : les comptes sont créés par l'import Desk, un par adresse
(`core/Import/DeskImportService.php:527`, `:688-693`), et rien ne les supprime jamais (aucun
`DELETE FROM user_accounts` ; `core/Security/UserAccountRepository.php:396-410` raconte pourquoi le
seul qui existait a été retiré). Le compte d'un parent vit donc aussi longtemps que la fiche de son
dernier enfant, et un compte orphelin (adresse changée dans Desk) ne survit pas indéfiniment.

### D3 — Statistiques qui survivent à un effacement, seuil de 5

Ce qui est gardé est un **agrégat**, jamais une ligne par personne. Une table du cœur (IT-04),
incrémentée au moment de l'effacement, avant que les données nécessaires ne disparaissent. Les
effectifs et la pyramide comptent **une fois par ligne `member_years` de la personne** (sa présence
dans chaque année) ; l'ancienneté compte **une seule fois par personne**, dans l'année de son
départ. Trois comptages
indépendants par année scoute — des marges, pas un tableau croisé, pour que les cases restent
grandes :

| Comptage | Dimensions | Ce qui le lit aujourd'hui |
|---|---|---|
| Effectifs | année scoute × section × rôle (animé, animateur, autre) | effectifs par section (`core/Member/SectionService.php:321`) |
| Pyramide | année scoute × branche × année dans la branche (déduite de l'année de naissance) × genre (garçon, fille, autre ou inconnu) | `modules/member_stats/src/Service/MemberStatsService.php:51-101` |
| Ancienneté | année scoute de départ × nombre d'années dans l'unité (1, 2-3, 4-6, 7 et plus) × rôle | rien encore ; c'est la question « combien de temps restent-ils » |

**Seuil : 5.** À la fin de chaque passe d'effacement, une case qui compte moins de 5 personnes est
**fusionnée dans son niveau supérieur** au lieu d'être gardée : section → unité, année dans la
branche × genre → branche × genre → branche, tranche d'ancienneté → tout. Le total annuel de l'unité par
rôle suit la même règle : sous 5, il est fondu dans le total annuel de l'unité tous rôles
confondus, pour qu'un animateur seul dans son rôle ne soit pas reconnaissable ; et ce total-là
n'est gardé que s'il atteint 5. Un effacement isolé (une demande) ne crée donc qu'un +1 sur un
total déjà grand, ou rien.

**Pas de déduction par soustraction.** Le total d'un niveau et ses cases sont lisibles ensemble :
si une seule case est fondue, elle se retrouve en soustrayant les autres du total. À chaque niveau,
quand une seule case est fondue, la plus petite des cases restantes l'est donc aussi ; pour les
rôles, qui ne sont que trois, il reste donc au plus un rôle détaillé à côté du total dès qu'un
rôle est sous 5 (20 / 10 / 2 donne « 20 » et un reste fondu de 12). Un test de l'IT-04 le garde : aucune case
fondue ne se recalcule à partir de ce qui est conservé. 5 plutôt que 3 parce qu'une section scoute compte souvent moins de
trente membres : la case « louvettes de 2e année en 2019 » y désigne vite quelqu'un.

Ni date de naissance, ni code postal, ni nom de section d'une seule personne : rien de ce qui est
gardé ne se recoupe avec une fiche. La précédente du code est
`rental_booking_aggregates` (`modules/rental/schema.sql:1530`), une ligne anonyme par location qui
garde les totaux annuels justes après la purge.

L'IT-04 additionne ces agrégats aux comptages vivants des pages de statistiques pour les années
concernées ; sinon l'effectif de 2019 baisse chaque fois qu'un ancien de 2019 est effacé.

**Livré à l'IT-04** : table `privacy_statistics`, règle dans `Core\Privacy\Statistics\AggregateSettler`
(une case sous 5 monte d'un niveau ; tant que le reste fondu d'un niveau compte moins de 5
personnes à côté d'une case détaillée, la plus petite des cases détaillées le rejoint — 20 / 10 / 2
donne « 20 » et un reste de 12 ; 30 / 2 / 1 ne garde que le total de 33). Une année dont le total
reste sous 5 n'est **pas gardée** : `ErasedMemberStatisticsRepository::settle()` la supprime, rien
n'en reste dans la table, ni lisible ni en attente. Aucune ligne de la table ne compte donc moins de
5 personnes après une passe. Ces personnes manquent aux statistiques de leur année : c'est le prix
du « ou rien » ci-dessus. La page Statistiques (`member_stats`) additionne la pyramide, en lisant
les comptages vivants et les agrégats dans un même instantané de la base.

### D4 — Le contrat de l'IT-02 : deux interfaces, déclarées dans `module.json`

**Deux interfaces, pas une ni trois** :

1. `Core\Privacy\ProcessingDeclarationProvider` — **décrire** (capacité 1). Statique, en français,
   avec le chemin du `PRIVACY.md`. Lue seulement pour les modules **actifs** (notice, registre).
2. `Core\Privacy\PersonalDataProvider` — **fournir** et **effacer** (capacités 2 et 3), avec
   `moduleId()`, `export(PrivacySubject)`, `erasurePreview(PrivacySubject, ErasureContext)` et
   `erase(PrivacySubject, ErasurePlan, ErasureContext)`. Lue pour **tous les modules du dépôt**,
   actifs ou non.

Pourquoi deux :

- **Les deux sélections de la roadmap sont deux interfaces.** La notice ne montre que les modules
  actifs ; la copie et l'effacement interrogent aussi les modules éteints, dont les tables existent
  toujours puisque tout le schéma déclaré est migré, actif ou non (AGENTS.md § Database). Une seule
  interface forcerait l'orchestrateur à trier lui-même ; trois sépareraient ce qui doit rester
  ensemble.
- **Fournir et effacer vont ensemble.** Mêmes tables, même résolution du sujet, et un module qui
  peut montrer une donnée doit pouvoir l'effacer : séparées, l'une serait implémentée et l'autre
  oubliée, et le test d'architecture de l'IT-03 ne pourrait vérifier qu'une moitié.
- **L'aperçu et l'exécution dans la même interface**, comme `mergePreview()` et
  `onMembersMerged()` dans `core/Member/Duplicate/MemberMergeListener.php:39-62` : l'aperçu est ce
  que l'exécution fait, et rien de plus.
- **Certains modules décrivent sans rien détenir** : `llm_connector` envoie du texte à un fournisseur
  d'IA et ne garde aucune donnée de personne ; `usage_stats` compte des pages sans sujet
  (SECURITY.md, section 5). Ils implémentent la première interface seulement.

**Enregistrement : déclaré dans `module.json`, instancié par le cœur.** Un module nomme sa classe
(`"privacy": {"data_provider": "Modules\\X\\Privacy\\…"}`), comme il nomme ses gestionnaires de
tâches (`scheduled_tasks[].handler`, par exemple `modules/covoiturage/module.json`), et le cœur
l'instancie avec un contexte du type `TaskContext` (`core/Scheduler/TaskContext.php:21-46` :
connexion, chiffrement, réglages, chemin de stockage). Raisons :

- la purge tourne dans `public/cron.php` et la page dans `public/index.php` ; une liste lue dans les
  manifestes est **la même dans les deux racines par construction**, ce qui tient la décision de
  l'IT-02 (« enregistré dans les deux racines ») sans dépendre d'un bloc conditionnel oublié ;
- un module **désactivé** n'a pas de bloc dans la racine de composition : `MemberMergeListener` ne
  suit une fusion que module actif, et rattrape plus tard
  (`core/Member/Duplicate/MemberMergeListenerRegistrar.php:15-35`). Pour un effacement, rattraper
  plus tard ne suffit pas.

Le test de parité de l'IT-02 reste : il devient « chaque manifeste qui déclare un fournisseur
désigne une classe qui implémente l'interface ».

**Le sujet** (`PrivacySubject`) est construit par le cœur, jamais par un module : la liste des
`members.id` (fiches absorbées comprises), la liste des `user_accounts.id`, la liste des index
aveugles d'adresse (toutes les adresses connues de la personne, ou la seule adresse fournie pour un
tiers), et la clé nom + date de naissance (`Core\Member\NameDobKey`) quand elle est connue. Un
module ne résout jamais une identité lui-même.

**L'aperçu** est une liste de lignes : libellé français, action (`delete`, `anonymise`, `keep`),
nombre de lignes **ou `null` quand le module ne peut pas compter** (un libellé bancaire qui nomme un
payeur ne se retrouve pas par une clé), raison, échéance de ce qui est gardé, et les fichiers à
supprimer après le commit.

**Confrontation aux trois modules demandés :**

| | `presences` | `finance` | `inbound_mail` |
|---|---|---|---|
| Sujet utile | `members.id` | `members.id` ; rien pour l'adresse | index aveugle d'adresse |
| Fournir | état et commentaire par évènement (`presences_records`) | créances, lignes de campagne, notes | messages envoyés depuis l'adresse, pièces jointes |
| Effacer | `delete` tout (`modules/presences/schema.sql:36-66`) | `anonymise` créances (`member_id` → NULL, libellé effacé) ; `keep` mouvements et justificatifs jusqu'à la purge de l'exercice, échéance calculée ; compte `null` pour les libellés bancaires | `delete` les messages non rattachés ; `keep` les messages rattachés à un dossier gardé, « suit le dossier » |
| Ce que la forme doit permettre | rien de plus | une échéance par ligne, un compte inconnu | dépendre de ce qu'un autre module garde |

`inbound_mail` impose une dernière pièce : **les références métier supprimées circulent par le
contexte.** Un module qui supprime un dossier (une réservation) inscrit dans son aperçu les
références (`consumer_id`, `business_reference`) qu'il supprime ; l'orchestrateur fait un second
tour d'aperçu où `ErasureContext` porte leur union, et `inbound_mail` supprime alors aussi les
messages rattachés à ces références. C'est le rôle que joue aujourd'hui
`InboundMailInterface::purgeReference()` (`modules/inbound_mail/src/Api/InboundMailInterface.php:373`,
appelé par `modules/rental/src/Service/RentalRetentionService.php:177`) — mais par l'Api, donc **rien
quand `inbound_mail` est désactivé** (`?->`). Le contrat ne doit pas répéter cette faiblesse.

### D5 — Demandes RGPD closes (IT-10) : 3 ans après la clôture

Une demande close est gardée **3 ans** après sa clôture, puis supprimée, sans réglage. Assez pour
répondre à une réclamation auprès de l'Autorité de protection des données sur la façon dont on a
répondu ; aligné sur les 3 ans d'historique des prises de connaissance que l'IT-06 a déjà décidés.
Plus long reviendrait à garder durablement l'identité d'une personne qu'on a effacée ailleurs. Ce
qui est gardé : le type, les dates, le statut, les comptes de l'aperçu exécuté, et l'identité du
demandeur chiffrée ; les notes de suivi aussi, chiffrées, puisqu'elles prouvent la réponse.

### D6 — Journal (`event_log`) et historiques d'audit après un effacement

**Le journal n'est pas réécrit.** Il garde ses lignes jusqu'à sa propre purge, 730 jours par défaut
(`public/cron.php:577-578`, `public/index.php:920-932`,
`core/Journal/JournalRepository.php:232-238`). Ce qui y reste d'une personne effacée :

- `event_log.user_account_id` devient `NULL` tout seul quand le compte est supprimé
  (`schema/core.sql:920`, `ON DELETE SET NULL`) ;
- les identifiants dans `context` (`member_id`, `member_year_id`…) restent, comme des numéros qui ne
  mènent plus à rien : `members.id` est un `AUTO_INCREMENT` jamais réattribué ;
- `event_log.ip_address`, en clair (`schema/core.sql:892`), reste jusqu'à la purge du journal.

Raison : le journal est la trace des actions sensibles, effacement compris
(`privacy_erasure_done`, IT-04) ; ses appelants n'y écrivent ni nom ni adresse e-mail
(ARCHITECTURE.md §8.6, SECURITY.md section 11), à deux exceptions près : l'adresse IP ci-dessus,
et l'adresse de la boîte de réception de l'unité dans les entrées `inbound_mailbox_sync_failed` et
`inbound_mailbox_sync_recovered` (#1335), qui n'est pas celle d'une personne effacée. Sa durée est
bornée. Le réécrire ferait disparaître la preuve de
l'effacement lui-même.

**`entity_changes` (historique d'une réservation ou d'un lieu de camp) n'est pas un journal :** ses
valeurs chiffrées peuvent porter un nom (`schema/core.sql:1720-1764`). Il suit l'entité : supprimé
avec elle (`core/Audit/AuditRepository.php:93`), et effacé par le fournisseur du module propriétaire
de l'entité (`rental`, `camps`).

### D7 — Ce que la notice peut dire des sauvegardes

La durée des sauvegardes est **un nombre d'exemplaires, pas un délai** :

- sur le serveur, 3 sauvegardes par famille par défaut (manuelles, planifiées, avant opération),
  la plus ancienne supprimée à la création de la suivante (`public/index.php:1138-1176`) ; une
  sauvegarde manuelle n'a donc **aucune échéance** tant qu'on n'en refait pas d'autres ;
- à distance, si une destination est configurée, au plus 30 archives et 10 Gio, éclaircies pour
  couvrir environ un an (`core/Maintenance/Remote/RemoteRetention.php:46-54`, `:90-102`) ; l'archive
  locale envoyée est supprimée dès l'envoi réussi
  (`core/Maintenance/Task/SendRemoteBackupHandler.php:63-68`).

Phrase vraie dès aujourd'hui : « Le site garde quelques sauvegardes, remplacées au fil des
nouvelles ; une donnée effacée peut y subsister jusqu'au remplacement de la dernière sauvegarde qui
la contient. Elles ne servent qu'à restaurer le site. »

**Décision pour l'IT-04 :** une restauration ne doit pas ressusciter une personne effacée. L'IT-04
tient la liste des effacements (identifiants internes, date, origine — aucun nom) et la rejoue après
une restauration. Cette liste doit traverser la restauration comme le journal la traverse déjà
(`core/Maintenance/Restore/RestoreStateSnapshot.php:14-38`). La notice ne dit « les effacements sont
rejoués après une restauration » qu'une fois cela livré.

### D8 — Ce qui n'est attaché à personne reste à sa propre règle

Tout ce qui est rattaché à un membre ou à un compte part avec lui (D1, D2), y compris ce qui n'a
aujourd'hui aucune durée (présences, réponses de réinscription, envois groupés reçus, notifications
non lues). L'IT-04 n'invente pas de durée nouvelle pour ces tables. Ce qui n'est rattaché à aucune
fiche (un courrier de tiers, un contact externe, une photo de groupe, un message d'un groupe de
discussion) garde la règle de son module, décrite ci-dessous, et s'efface sur demande par
l'adresse.

---

## 2. Le cœur

**Finalité générale** : gérer l'unité (membres, sections, comptes, communication) et protéger le
site. **Source** : l'import Desk pour l'identité des membres ; la personne elle-même pour son compte
et ses compléments ; le site pour les traces. **Destinataires** : le staff selon son rôle ; la
fédération est la source, pas un destinataire du site ; les sous-traitants déclarés.

### Identité des membres

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `members` | M · `desk_id` (identifiant fédéral), fusion | **appliquée depuis l'IT-04** : purge des anciens membres (D1, D2), après confirmation de la première exécution | supprimée, après les fiches absorbées (clé `fk_members_merged_into`, `schema/core.sql:31`, sans cascade) |
| `member_years`, `member_addresses`, `member_functions`, `member_badges`, `member_section_totems` | M · nom, prénom, genre, naissance, téléphones, e-mail, totem, quali, patrouille, **handicap (santé)**, assurance, consentements d'envoi, départ et son commentaire ; adresse ; fonctions ; badges ; totem de section. Base : IL ; handicap : voir « Points juridiques » | **non appliquée** ; adresses et fonctions d'une même année remplacées à chaque import (`core/Import/MemberYearRepository.php:539`, `:574`) ; marquage de départ propre à l'année | supprimées ; agrégats D3 calculés avant. `member_years` n'a pas de cascade vers `members` (`schema/core.sql:442`) |
| `member_section_periods` | M · périodes de section | non appliquée | supprimée (cascade `schema/core.sql:528`) |
| `member_desk_id_aliases`, `member_duplicate_candidates` | M · anciens codes Desk ; paires de doublons, décideur (A) | non appliquée | supprimées (cascades `schema/core.sql:739`, `:783-784`) |
| `fees_roster_snapshots`, `fees_roster_snapshot_members` | M · section, fonction, catégorie de cotisation, départ, par import | 2 années scoutes : `import_retention_scout_years` (`core/Import/ImportRetentionService.php:44-45`), tâche `purge_desk_imports` | supprimée ; clé sans cascade (`schema/core.sql:714`) : à supprimer avant `members` |
| `import_journal` + fichier CSV Desk | M, A · le CSV complet de l'unité, chiffré ; le différentiel ne porte que des clés | 2 années scoutes, même service | **conservée** jusqu'à sa purge : un CSV ne se retouche pas, et la page actuelle prévoit la suppression du fichier entier sur demande. Échéance : la sortie de l'année de la fenêtre |

Statistiques : D3.

### Coordonnées, notes, photos, documents

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `member_emails`, `member_email_alert_log` | M, C · adresses secondaires et leur confirmation ; trace des alertes | non appliquée ; le journal des alertes oublie au fil de l'eau (`core/Member/MemberEmailAlertLogRepository.php:40-45`) | supprimées (cascade `schema/core.sql:1107`) |
| `member_notes` | M · notes internes du chef d'unité, chiffrées — le texte le plus sensible du site (SECURITY.md section 5) | non appliquée | supprimée (cascade `schema/core.sql:1812`) |
| `member_photos`, `files` (`owner_member_id`) | M · photo de l'année. | non appliquée | supprimée, fichier compris — voir le piège des fichiers en section 5 |
| `member_documents`, `files` | M · documents privés (attestations), chiffrés (`core/Member/MemberDocument.php` via `EncryptedFileStorageService`) | non appliquée | supprimée, fichier compris |
| `section_staff_photos`, `section_documents` | A (photo de staff) ; documents de section | non appliquée | photo de staff : **conservée** (photo de groupe, non rattachée à une fiche), retrait sur demande ; documents : hors périmètre d'une personne |
| `notifications` | C, M · titre et texte chiffrés, empreinte à sens unique de l'auteur du geste (`sender_key`) | lues : 90 jours, `notifications_retention_days` (`core/Notification/Task/PurgeNotificationsHandler.php:43-45`, `core/Notification/NotificationRepository.php:246-248`) ; **non lues : jamais** | supprimées (cascades `schema/core.sql:1387-1388`) |

### Comptes

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `user_accounts` | C · e-mail, nom, prénom chiffrés, mot de passe haché, préférences, dernière connexion | **appliquée depuis l'IT-04** (D2) : effacé quand aucune fiche gardée ne porte son adresse, la durée après la dernière connexion ; jamais un superadmin | supprimée (D2) ; bloquée par `gallery_albums.created_by` et `news_articles.created_by` (`NOT NULL`, sans cascade, `modules/gallery/schema.sql:104,114`, `modules/news/schema.sql:81,102`) |
| `webauthn_credentials`, `device_credentials`, `push_subscriptions`, `notification_preferences`, `help_topics_seen`, `getting_started_settled_steps` | C · clés d'accès, appareils, abonnements push, préférences | tant que le compte ; clés, appareils et mot de passe retirés après 30 jours sans membre portant l'adresse (`core/Security/DetachedCredentialsService.php`, #2043) ; push effacés à la désactivation (`SuperAdminService.php:217`) | supprimées (cascades `schema/core.sql:799`, `:847`, `:1297`, `:1413`, `:1705`, `:1722`) |
| `push_subscription_request_log`, `security_alert_slots` | C · id du compte, horodatage, sans adresse | journal des demandes push : purgé à chaque requête, lu sur une heure (`core/Notification/PushSubscriptionRequestLogRepository.php:47`) ; créneaux d'alerte : quelques lignes par compte, **non appliquée** | **aucune clé étrangère** (`schema/core.sql:1308-1313`, `:1327-1333`) : rien ne les emporte avec le compte, l'effacement les supprime explicitement (section 5) — fait par le fournisseur du cœur depuis l'IT-02 |
| `account_action_log` | C · id du compte, geste limité, horodatage, sans adresse ni contenu | 24 heures : purgé à chaque nouveau geste (`core/Security/AccountActionLog.php`) | supprimées (cascade), et comptées par le fournisseur |
| `user_account_photos`, `user_account_signatures` | C · photo du compte, signature chiffrée | tant que le compte ; signature effacée à la désactivation (SECURITY.md section 5) | supprimées ; la cascade de `user_account_photos` (`schema/core.sql:943`) laisse le fichier |

### Connexion et sécurité

Base : IL (protéger le site). Rien de lisible : des index aveugles et des empreintes.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `magic_links`, `password_reset_tokens` | C · index de l'adresse, jeton haché | lien valable 15 min (`core/Security/AuthService.php:21`), ligne supprimée par la passe quotidienne une fois expirée et vieille d'une heure (`core/Security/MagicLinkRepository.php:169-178`) | supprimées par l'index de l'adresse |
| `privacy_policy_acknowledgements` | C · adresse chiffrée et son index, compte, version de la politique cochée, date (IT-06) | **appliquée depuis l'IT-06** : 3 ans, la dernière de chaque adresse gardée tant qu'un membre de l'année en cours y est rattaché (tâche quotidienne `privacy_policy_acknowledgement_purge`, `core/Privacy/Task/PurgePolicyAcknowledgementsHandler.php`) | supprimées par l'index de l'adresse ; le compte passe à `NULL` par sa clé étrangère |
| `privacy_policy_versions` | texte de la politique archivé ; C · compte de l'auteur d'un texte de l'unité (IT-06) | tant qu'une prise de connaissance ou une réservation la cite, la dernière toujours ; sinon 3 ans (même tâche) | gardée, l'auteur est retiré (anonymisée) |
| `login_attempts` | index de l'adresse et de l'IP | 7 jours (`core/Security/LoginThrottler.php:112`, `:121-128`, appelé par `public/cron.php:583`) | laissées à leur purge |
| `login_request_throttle_notices`, `human_check_rate_limits`, `link_label_fetch_log`, `help_assistant_rate_limits`, `geocoding_lookups` | index ou id, horodatage | de quelques minutes à un jour (tâches `purge_expired_magic_links`, `purge_human_check_rate_limits`, `purge_help_assistant`, `purge_geocoding`, `core/Scheduler/CoreTaskHandlers.php:62-76`) | laissées à leur purge |
| `firewall_sources`, `firewall_used_puzzles` | T · index de l'IP (IPv6 par /64), score, palier et règle reconnue, présence dans la liste CrowdSec, score du service de réputation et nom de qui a confirmé l'infraction (liste ou service, sans score) ; empreintes de calculs déjà utilisés | 1 heure à 7 jours, 30 jours après une infraction ; 24 heures pour le score de réputation ; le temps du blocage (24 heures ou 7 jours) pour le nom de qui l'a confirmé ; 5 minutes pour les calculs (tâche horaire `purge_firewall`, `core/Security/Firewall/Task/PurgeFirewallHandler.php`) | laissées à leur purge (sans lien avec un compte) |
| `firewall_daily_counts` | aucune personne : une date, un détecteur ou un service, un nombre | 62 jours (même tâche) | — |
| `firewall_credentials` + fichier `storage/core/firewall/` | aucune personne de l'unité : accès CrowdSec et clés de réputation, chiffrés ; liste d'adresses signalées par CrowdSec | jusqu'à leur retrait ; la liste est remplacée chaque nuit et n'est plus crue après 30 jours | — |
| `held_documents` + fichier | C · document mis de côté pour l'application installée, chiffré | au plus une heure et demie (tâche horaire `purge_held_documents`, `core/File/Held/Task/PurgeHeldDocumentsHandler.php:35-53`) | laissée à sa purge |
| fichiers de session (`storage/`) | C · session | la session finit 30 jours après la connexion ; dans l'application installée, 90 jours après la dernière prolongation (`core/Security/SessionManager.php`). Le fichier, compté depuis sa dernière écriture, est effacé par la purge quotidienne au-delà de 30 jours sans écriture, ou de 90 jours pour une session prolongée : il peut donc rester après la fin de la session, jusqu'à ce délai compté depuis sa dernière écriture (`core/Security/Task/PurgeSessionFilesHandler.php`) | laissés à leur purge |
| `event_log` | C (id), M (id en contexte), **IP en clair** | 730 jours (D6) | conservée (D6) |
| `entity_changes` | valeurs chiffrées d'un historique d'entité | avec l'entité (`core/Audit/AuditRepository.php:93`) | suit l'entité (D6) |

### Messagerie du cœur

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `mail_deferred_messages` | C, T · message entier chiffré (destinataire, contenu) | parti : supprimé aussitôt ; abandonné : 30 jours (`core/Mail/Transport/DeferredMailQueue.php:42-43`, `core/Mail/Transport/Task/DrainDeferredMailHandler.php:518-519`) | laissée à sa règle (non recherchable sans déchiffrer) |
| `mail_bounce_states` | C, T · adresse chiffrée + index, état de rebond | effacée par un envoi réussi au moins 2 jours après le premier envoi qui suit le rebond (`core/Mail/Feedback/Bounce/BounceStateRepository.php:308-326`, `BounceState.php:28`) ; jamais pour une adresse bloquée, qu'un envoi ne débloque pas ; sinon **non appliquée** | supprimée par l'index |
| `mail_send_receipts` | index d'adresse, date du dernier envoi | **non appliquée** | supprimée par l'index |
| `sent_email_claims` | ids de membre ou de réponse, jamais d'adresse | 180 jours (`core/Mail/Task/PurgeSentEmailClaimsHandler.php:41`) | laissée à sa purge |
| `creation_claims` | id du compte, ou empreinte de la session pour l'inscription publique ; ce qui a été créé et quand | un jour (tâche `purge_creation_claims`, `core/Creation/Task/PurgeCreationClaimsHandler.php`) | laissée à sa purge |
| `mail_probes`, `mail_return_probes`, `mail_seed_copies`, `mail_domain_providers` | adresses saisies par un administrateur (boîtes de test), domaines | sondes : **non appliquée** ; témoins : 90 jours (`core/Mail/Feedback/Seed/Task/PurgeSeedCopiesHandler.php:68`) ; domaines : 180 jours après le dernier envoi (rgpd_default, non vérifié) | hors périmètre d'un membre |
| `mail_dmarc_reports`, `mail_dmarc_sources` | aucune personne (serveurs) | 90 jours (`core/Mail/Feedback/Dmarc/Task/PurgeDmarcReportsHandler.php:42`) | — |

### Divers du cœur

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `scheduled_actions` | A (`requested_by_user_account_id`), charge utile | non vérifié (charge utile attendue : des ids) | id du compte → NULL par la clé |
| `short_urls` | adresse cible chiffrée, auteur | non appliquée | auteur → NULL par la clé |
| `url_redirects` | ancienne adresse, paramètres exigés et destination, saisis par un superadmin et en clair : ils peuvent désigner quelqu'un (`/members/42`, `email=…`) ; le nombre d'utilisations et le jour de la dernière ne disent rien du visiteur | jusqu'à la suppression de la redirection à l'écran | laissés : aucun lien vers la personne, la redirection se supprime à l'écran |
| `geocoding_cache` | empreinte d'une adresse et ses coordonnées | 90 jours trouvée, 6 h non trouvée (`core/Geo/AddressLocator.php:76-77`) | laissée à sa purge |
| `editable_contents`, `text_pages`, `settings`, `email_template_overrides`, `module_registry`, `scout_year_transition_steps`, `backups`, `update_history`, `import_journal.user_account_id` | A · auteur d'une action (id) ; un texte libre peut nommer quelqu'un | non appliquée | auteur → NULL par les clés `ON DELETE SET NULL` |
| `operational_alerts`, `help_assistant_cache`, `gallery_link_preview_cache`, `storage_locations`, `storage_protections`, `mail_providers`, `mail_lane_*`, `mail_send_counters`, `mail_provider_health` | aucune donnée de personne (non vérifié pour `operational_alerts.notified_subjects`) | — | — |
| `privacy_erasures` (IT-04, D7) | type et identifiant interne d'une fiche ou d'un compte effacé, son `created_at`, l'origine, la date — aucun nom | gardée sans échéance, comme une sauvegarde manuelle ; traverse une restauration (`RestoreStateSnapshot`) et est rejouée par la purge | — |
| `privacy_statistics` (IT-04, D3) | des comptes par année scoute, jamais une ligne par personne ; une case sous 5 fondue au niveau supérieur, une année sous 5 non gardée | avec l'année scoute (cascade) | — |
| `privacy_pending_file_deletions` (IT-04) | chemin d'un fichier à supprimer après un effacement (miniatures comprises), noté dans la transaction de l'effacement, retiré une fois le fichier supprimé | jusqu'à ce que la purge le supprime ; traverse une restauration | — |

---

## 3. Les modules

Ordre alphabétique des 28 modules. Les modules sans donnée de personne sont regroupés à la fin.

### attestations

Remettre aux familles les attestations fiscales de la fédération. IL. Source : PDF de la fédération
déposé par un chef. Destinataires : la famille du membre.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `attestation_batches` | A · auteur | non appliquée | auteur → NULL |
| `attestation_batch_lines`, `attestation_line_candidates` | M · nom lu dans le PDF (chiffré), appariement, code de la section citée | non appliquée ; lignes supprimées à la reprise d'un lot (`modules/attestations/src/Repository/BatchLineRepository.php:560`) | supprimées (cascades `modules/attestations/schema.sql:180`, `:204`) |
| documents produits | M · deviennent des `member_documents` du cœur | voir le cœur | voir le cœur |

### calendar

Agenda de l'unité. IL. Source : le staff.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `calendar_events` | A (auteur) ; titre, lieu, description peuvent nommer quelqu'un | non appliquée | auteur → NULL ; texte : non recherchable |
| `calendar_personal_tokens` | C · jeton d'abonnement chiffré ; dates de la première et de la dernière consultation observées (#1867), effacées à la régénération | tant que le compte | supprimée par le fournisseur (la cascade `modules/calendar/schema.sql:102` le ferait aussi) ; la copie dit qu'il existe, jamais sa valeur |
| `calendar_calendars`, `calendar_unit_feed_token`, `calendar_feed_labels` | aucune personne | — | — |

### camps

Répertoire des lieux de camp. IL. Source : le staff, le courrier reçu (`camp_field_proposals`).

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `camp_contacts` | **T** · nom, rôle, e-mail, téléphone d'un propriétaire, chiffrés + index | non appliquée | anonymisée par l'index de l'adresse, comme le bouton « Anonymiser » du module (IT-03 ; le rôle reste) |
| `camp_places` | nom et adresse d'un lieu, chiffrés — l'adresse peut être le domicile d'un particulier, le nom porter celui de sa famille | non appliquée | non recherchable par personne |
| `camp_camps` | M · réservé par (`booked_by_member_id`), nom chiffré | non appliquée | anonymisée (`ON DELETE SET NULL`, `modules/camps/schema.sql:135`) ; nom chiffré à effacer par le fournisseur |
| `camp_reviews` | M · avis | non appliquée | anonymisée (`modules/camps/schema.sql:290`) |
| `camp_field_proposals`, `camp_documents`, `camp_links`, `entity_changes` (`camp_place`, `camp_camp`) | valeurs proposées chiffrées ; documents | non appliquée | suivent le lieu |

### covoiturage

Organiser les trajets. IL. Source : les familles.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `carpools`, `carpool_events` | A (créateur) · lieu de l'activité (`carpools.address`, `modules/covoiturage/schema.sql:22`, un lieu de sortie, jamais celui d'une personne), dates ; `carpool_events` : titre de l'évènement et section, sans lieu | **30 jours** après la dernière date, `covoiturage_retention_days` réglable (`modules/covoiturage/src/Service/CarpoolBoard.php:38-39`, `modules/covoiturage/src/Task/PurgeCarpoolsHandler.php:41-51`, `modules/covoiturage/src/Repository/CarpoolRepository.php:179-181`) | créateur → NULL (`modules/covoiturage/schema.sql:52-53`) |
| `carpool_offers`, `carpool_requests` | C · conducteur, demandeur, noms des passagers (souvent des enfants), téléphones, note, chiffrés | même règle (cascades) | supprimées (cascades sur le compte, `modules/covoiturage/schema.sql:106-107`, `:140-141`) ; les demandes **d'autres familles** sur les trajets de la personne partent avec eux : ligne à part dans l'aperçu (IT-03) |

### data_migration

Reprendre l'ancien site. IL. Source : l'archive de l'ancien site.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| fichier déposé (`storage/temp/data_migration/`) | toutes les familles de l'ancien site, **en clair** | 24 h après le dernier mouvement, deux purges (SECURITY.md section 5 ; `core/File/Task/PurgeDataMigrationDepositsHandler.php`, `modules/data_migration/src/Task/PurgeUploadsHandler.php:30-46`) | laissé à sa purge |
| `data_migration_runs` | A · paramètres chiffrés (adresse et jeton d'une source), rapport | non appliquée | auteur → NULL par la clé ; le rapport ne cite que des identifiants de la source ou des numéros de ligne (`SourceItem::shownReference()`). Pas de fournisseur : exception du test d'architecture (IT-03) |
| `data_migration_items` | correspondance d'identifiants, sans donnée de personne | non appliquée | — |

### fees

Vérifier la facture de cotisations de la fédération. IL. Source : PDF de la fédération, roster.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `fees_invoices`, `fees_invoice_lines` | A (importateur) ; lignes sans nom | non appliquée | — |
| `fees_invoice_people` | M · id du membre facturé | non appliquée | **anonymisée** : `member_id` → NULL, à faire par le fournisseur (clé sans cascade, `modules/fees/schema.sql:180-184`) |
| `fees_ignored_households` | foyer : index d'adresse, raison chiffrée | non appliquée | supprimée par l'index de l'adresse |
| `fees_household_tariffs` | aucune personne | — | — |

### finance

Comptes de l'unité, justificatifs, sommes attendues des familles. OL si l'unité y est tenue, sinon
IL (voir le point 1 des « Points juridiques à faire valider » de la roadmap). Source : relevés bancaires, reçus, fichier de campagne. Destinataires :
trésoriers selon leurs comptes ; le fournisseur d'IA pour la lecture des reçus et la catégorisation,
s'il est configuré.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `finance_transactions` | T, C · libellé, contrepartie (nom, IBAN), communication, commentaire, chiffrés | **5 ans** après la fin de l'exercice (année scoute), `finance_retention_years` (2 au minimum), un exercice par mois (`modules/finance/src/Task/PurgeOldMovementsHandler.php:65-67`, `:110-114`, `:139-172`) | **conservée** (comptabilité) jusqu'à la purge de son exercice ; non recherchable par personne (compte `null` dans l'aperçu) |
| `finance_movement_communications` | T, C · communications structurées d'un mouvement, en index aveugle | avec leur mouvement (clé étrangère) | conservée, même échéance |
| `finance_issued_communications` | pas de personne : une communication structurée attribuée et sa date | sans limite, voulu : une communication ne sert jamais deux fois (#2201) | — |
| `finance_attachments` + fichiers | justificatifs chiffrés, montants et libellés suggérés | supprimés quand plus aucun mouvement ne s'y rattache après la purge (même handler) ; un échec de suppression marque le reçu (`purge_failed_at`) et la suppression est retentée à chaque purge mensuelle (#1875) | conservée, même échéance |
| `finance_receipt_mail_sources`, `finance_receipt_match_proposals`, `finance_transaction_attachments` | liens | avec leurs mouvements | conservés |
| `finance_accounts` | titulaire et IBAN d'un compte de l'unité, chiffrés | non appliquée | hors périmètre (compte de l'unité) |
| `finance_expected_receivables`, `finance_receivable_allocations` | M · id, libellé chiffré, montants | **non appliquée** : une créance est un historique qui reste (même handler, `:46-50`) | **anonymisée** : `member_id` → NULL (`modules/finance/schema.sql:496`), libellé effacé ; montants et imputations gardés — ne jamais supprimer une imputation (#1442) |
| `finance_campaigns`, `finance_campaign_rows` | M · id, montant, colonnes du fichier (nom, adresse), note chiffrées ; fichier source chiffré | fichier et colonnes : 2 années scoutes, comme l'import Desk (`modules/finance/src/Task/PurgeCampaignFilesHandler.php:100-125`) ; ligne et note : **non appliquée** | **anonymisée** ; `member_id` est `NOT NULL` sans cascade (`modules/finance/schema.sql:684`, `:695`) : le schéma doit changer à l'IT-03 |
| `finance_ai_category_suggestions`, `finance_categories`, `finance_category_rules`, `finance_balance_checkpoints`, `finance_statement_imports` | pas de personne (le nom de fichier d'un relevé : non vérifié) | — | — |

### gallery

Photos et vidéos des activités. IL pour les espaces réservés (décision de la roadmap). Source : le
staff. Destinataires : selon la visibilité de l'album.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `gallery_albums`, `gallery_media` + fichiers (variantes) | M, A visibles sur les photos ; auteur de l'album (C) | **non appliquée** ; un album de groupe de discussion part avec le groupe | photos **conservées** (non rattachées à une fiche, ligne « conservé » sans compte) ; retrait sur demande à la main ; `gallery_albums.created_by` est **nullable depuis l'IT-03** (`modules/gallery/schema.sql`) : le fournisseur le passe à NULL, l'album reste ; `gallery_media` n'a pas de colonne d'auteur |
| `gallery_zip_downloads` | C · id, horodatage | 2 heures (`modules/gallery/src/Task/PurgeZipDownloadsHandler.php:34`) | supprimée par le fournisseur (et par la cascade `modules/gallery/schema.sql:182`) |

### groups

Groupes de discussion. IL. Source : les membres et familles.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `discussion_group_posts`, `_replies`, `_post_media`, `_post_links`, `_polls`, `_poll_options` | C, M · textes libres (peuvent nommer un tiers), médias | message : **24 mois** après sa dernière activité, épinglé exempté (`modules/groups/src/Service/GroupLifecycleService.php:60`, `:66`, `:163-194`) | supprimés : messages et réponses de la personne (cascades `modules/groups/schema.sql:242-243`, `:351-352`) — **les réponses des autres à ses messages partent aussi** |
| `discussion_groups`, `discussion_group_sections` | M (créateur) | groupe archivé après 12 mois d'inactivité, supprimé 12 mois après l'archivage ; jamais un groupe de l'année publique ou suivante (`GroupLifecycleService.php:59-67`, `:196-232`) | **piège** : `created_by_member_id` est `ON DELETE CASCADE` (`modules/groups/schema.sql:99`) — supprimer le créateur supprime **tout le groupe et les messages des autres**. Anonymiser (→ NULL, colonne déjà nullable) avant de supprimer le membre |
| `discussion_group_members`, `_reads`, `_post_reactions`, `_reply_reactions`, `_post_reports`, `_reply_reports`, `_poll_ballots` | M, C | avec le groupe ou le message | supprimées (cascades `modules/groups/schema.sql:153`, `:386-640`) |
| `discussion_group_rate_limits`, `_link_fetch_log`, `_reaction_notices` | M · id | 6 heures (`modules/groups/src/Task/PurgeRateLimitHandler.php:53`) | supprimées |

### inbound_mail

Lire le courrier reçu et le rattacher aux dossiers (locations, reçus, camps, support). IL. Source :
**des tiers** (expéditeurs) et les familles. Destinataires : le chef d'unité, les gestionnaires du
dossier rattaché ; le fournisseur d'IA pour l'analyse, s'il est configuré.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `inbound_messages` | **T**, C · expéditeur (index + chiffré), destinataires, objet, corps, en-têtes chiffrés | non rattaché : **90 jours** depuis la réception, `inbound_mail_unlinked_retention_days` (`modules/inbound_mail/src/Task/PurgeUnlinkedMessagesHandler.php:50-51`, `:160-167`), plafond de stockage en plus ; rattaché : aussi longtemps que le dossier | non rattaché : supprimé par l'index de l'expéditeur ; rattaché : **suit le dossier** (D4) — ligne « conservé » si le dossier reste ; classé sous une référence qu'un autre module supprime : le classement part, et le message aussi s'il n'est plus classé nulle part, quel que soit l'expéditeur (IT-03). Les destinataires (`to_emails_encrypted`) n'ont pas d'index : non recherchables |
| `inbound_message_attachments` + fichiers chiffrés | pièces jointes | avec le message (`modules/inbound_mail/src/Repository/InboundMessageRepository.php:1147-1156`) | avec le message |
| `inbound_message_links`, `_candidates`, `_dismissals`, `_exclusions` | A (décideur), raisons chiffrées | avec le message | avec le message |
| `inbound_outbound_message_ids` | empreinte d'identifiant de message par dossier | non vérifié | avec le dossier |
| `inbound_mailboxes`, `inbound_mailbox_cursors` | identifiants de la boîte de l'unité, chiffrés | — | hors périmètre |

### mass_mail

Envois groupés aux membres et à des contacts externes. IL, désinscription possible. Source : la
liste des membres ; un fichier Excel pour les contacts et les publipostages ; l'ancien site.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `mass_mail_emails`, `mass_mail_email_scout_years`, `mass_mail_attachments` | A · sujet, corps ; expéditeur d'origine chiffré pour l'historique repris | **non appliquée** | conservés (contenu commun à tous) ; texte : non recherchable |
| `mass_mail_deliveries`, `mass_mail_delivery_targets`, `mass_mail_targets` | M, C, T · adresse copiée à l'envoi (chiffrée + index), statut, jeton haché | **non appliquée** (rgpd_default le reconnaît) | supprimées par membre et par index ; `mass_mail_targets.member_id` `NOT NULL` sans cascade (`modules/mass_mail/schema.sql:429`, `:439`) |
| `mass_mail_audiences`, `mass_mail_audience_rows`, `mass_mail_notified_accounts` | M, T · valeurs du fichier de publipostage, chiffrées | **18 mois** après l'envoi, 7 jours pour une audience jamais envoyée (`modules/mass_mail/src/Task/PurgeMergeAudiencesHandler.php:50-72`) | supprimées ; `audience_rows.member_id` sans cascade (`modules/mass_mail/schema.sql:67`) |
| `mass_mail_lists`, `_list_blocks`, `_block_functions`, `_block_sections`, `_block_badges` | aucune personne | — | — |
| `mass_mail_block_contacts` | **T** · nom, adresse chiffrés + index, désinscription | tant que le groupe | supprimée par l'index |
| `mass_mail_suppressed_addresses` | empreinte d'une adresse désinscrite | **jamais, exprès** (`modules/mass_mail/schema.sql:76-79`) | **conservée** : l'effacer ferait réécrire à quelqu'un qui a dit non. Une empreinte, pas une adresse |

`member_merge_stays` (`modules/mass_mail/module.json:5`) : les envois déjà partis restent sous la
fiche absorbée ; l'effacement doit donc chercher par tous les identifiants du sujet.

### news

Actualités et formulaires d'inscription à un évènement, billets. PC pour un formulaire ; IL pour un
article. Source : le staff ; les répondants.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `news_articles`, `news_forms`, `news_form_fields` | A (auteur, **nullable depuis l'IT-03**, sans cascade, `modules/news/schema.sql`) ; texte ; adresse de synthèse d'un formulaire (`news_forms.digest_email`, en clair) | **non appliquée** | auteur → NULL par le fournisseur, l'article ne montre plus d'auteur ; adresse de synthèse retirée si c'est celle du sujet ; texte non recherchable |
| `news_form_responses`, `news_form_response_values` | C, M, T · adresse de contact chiffrée + index, réponses chiffrées, billet, passage à l'entrée, jeton d'un ajout à la main | avec l'article (cascade) | supprimées par compte, par `member_year_id` (toutes les fiches, absorbées comprises) et par index, capacité des champs plafonnés recomptée ; une réponse liée à une créance : la créance chez finance n'est pas touchée par `news` |

### official_documents

Fiche santé et autorisation parentale. **CE** pour la conservation de la fiche santé (#1671) ;
l'autorisation parentale ne conserve rien. Source : la famille.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `official_documents_health_sheets` | M · santé (art. 9), contacts d'urgence, médecin, chiffrés ; accord et son auteur | **18 mois** sans usage (`modules/official_documents/src/Task/PurgeHealthSheetsHandler.php:53-54`, `:67-70`, `modules/official_documents/src/Repository/HealthSheetRepository.php:315`) ; ou « Tout effacer » (`HealthSheetRepository.php:274`) | supprimée (cascade `modules/official_documents/schema.sql:87`) |

### presences

Feuilles de présence. IL. Source : le staff ; la famille pour `presences_family_notes`.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `presences_records` | M · état, commentaire chiffré (« malade », situation familiale) ; A (auteur) | **non appliquée** ; part avec l'évènement, module activé ou non (`modules/presences/src/Repository/PresenceRepository.php:268`) | supprimée (cascade `modules/presences/schema.sql:66`) |
| `presences_family_notes` | M · absence excusée par la famille, mot chiffré pour le staff ; C (qui a excusé, qui a écrit) — source : la famille (#1713) | **non appliquée** ; part avec l'évènement, module activé ou non (`modules/presences/src/Repository/FamilyNoteRepository.php:189`) | supprimée (cascade `modules/presences/schema.sql:137`) ; compte seul : l'auteur est anonymisé, l'excuse et le mot restent |
| `presences_event_links` | aucune personne | — | — |

### registration

Demandes d'inscription, réinscriptions, passages. PC pour une demande ; IL pour la réinscription.
Source : **le demandeur (T)** puis la famille. Destinataires : le staff ; le fournisseur d'IA pour la
relecture des commentaires, s'il est configuré.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `registration_requests`, `_siblings`, `_secondary_emails`, `_confirmation_sends`, `_decision_emails`, `_request_friend_wishes` | **T** · parent, enfant (identité, naissance, genre), adresse, e-mails, téléphones, remarques, notes internes, motif de refus | clôturée : **2 ans** après `final_at`, `registration_purge_retention_years` (`modules/registration/src/Task/PurgeRegistrationRequestsHandler.php:40-45`, `modules/registration/src/Repository/RegistrationRequestRepository.php:1260-1286`, `modules/registration/module.json:1004-1008`) ; **en cours : jamais** | supprimées par l'index de l'adresse de dépôt, la clé nom + naissance, ou `linked_member_id` ; `linked_member_id` et `siblings.member_id` sans cascade (`modules/registration/schema.sql:181`, `:206-208`). Depuis #2103 : une adresse de suivi n'est jamais propriétaire — confirmée, sa copie contient la demande et son effacement retire l'adresse seule ; non confirmée ou désactivée, ni copie de la demande ni suppression ; une demande en cours, ou encodée depuis la date limite, épargne la personne de la purge de conservation (une demande refusée ou retirée jamais) ; une durée illisible applique 2 ans |
| `registration_reenrollments`, `registration_friend_wishes` | M · décision, commentaire de la famille, noms cités (chiffrés) ; C (auteur) | **non appliquée** — la page actuelle promet le contraire | supprimées (cascade `modules/registration/schema.sql:426`) ; un vœu qui cite la personne : anonymisé (`:460`, `:484`) |
| `registration_passage_notes`, `registration_section_transfers` | M · note du staff, lecture IA chiffrées ; destination | **non appliquée** | supprimées (cascades `modules/registration/schema.sql:543`, `:372`) |
| `registration_existing_member_refusals` | C · id, empreinte d'IP | 2 heures (`modules/registration/src/Task/PurgeConfirmationSendsHandler.php:42`) | laissée à sa purge |
| `registration_slot_capacities`, `registration_year_codes` | aucune personne | — | — |

### rental

Location des locaux. PC (contrat) et OL (facturation). Source : **le locataire (T)**, les
gestionnaires (M). Destinataires : les gestionnaires du bien, le staff ; finance pour le paiement.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `rental_bookings` et tout ce qui en dépend : `rental_booking_emails`, `_retired_emails` (empreintes des adresses remplacées, #2076), `_sent_emails`, `_comments`, `_milestone_marks`, `_modifications`, `_mail_reads`, `rental_documents` (+ fichiers chiffrés), `_booking_document_texts`, `_meter_readings`, `_booking_inventory`, `_inventory_validations`, `rental_incidents`, `_incident_photos`, `rental_settlements`, `entity_changes` (`rental_booking`) | **T** · nom, e-mail, téléphone, organisation, facturation, contact sur place, objet, commentaires, contrats, factures, états des lieux signés, photos, courrier ; M (gestionnaires agissants) | **7 ans** après la clôture de l'année scoute de son dernier fait — le plus récent du départ, de `received_at`, de `final_at`, de la dernière entrée de `entity_changes` et du dernier paiement imputé (#1533) —, `purge_retention_years` (`RentalRetentionService::purge()`, `RentalBookingRepository::findOutOfRetention()`) ; demandes refusées et annulées comprises | **conservées** (contrat, facturation) jusqu'à cette échéance quand la réservation a donné lieu à un contrat ou un paiement — confirmée ou close, conditions acceptées, créance, caution traitée (IT-03) ; sinon supprimées avec leurs fichiers et les adresses apprises — hormis un fichier qu'une réservation gardée nomme encore (il lui est confié) et celui d'un document venu par courriel, qui est le fichier du message et que `inbound_mail` supprime avec lui. Le courrier rattaché suit : les références supprimées passent à `inbound_mail` (D4). Les créances Finance de la réservation purgée sont supprimées elles aussi, que le module « Finances » soit activé ou désactivé (#1806) |
| `rental_booking_aggregates` | aucune personne (bien, mois, jours, montant) | non appliquée | — (précédent de D3) |
| `rental_asset_managers`, `rental_blocks`, `rental_reminders_sent` | M · gestionnaire (sans clé vers `members`) | non appliquée ; rappels : non vérifié | gestionnaire retiré ; les colonnes `*_member_id` des actions (sans clé étrangère) passent à NULL par le fournisseur, et leurs jumelles `*_by_account_id` — l'auteur d'une action d'un superadmin, qui agit sans membre (#1418) — à l'effacement du compte |
| `rental_assets` | téléphone d'urgence chiffré ; bailleur (l'unité) en clair | tant que le bien | hors périmètre |
| `rental_conditions_versions`, `rental_compliance_items`, grilles et tarifs | A (auteur) | — | auteur → NULL |

### retro

Rétrospectives anonymes. IL. Source : les participants.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `retro_boards` | A · auteur ; adresse de notification à la clôture, chiffrée + index (`close_notify_email_encrypted`) ; synthèse IA chiffrée (`ai_summary_encrypted`) | non appliquée | auteur → NULL ; adresse effacée si elle est celle du sujet |
| `retro_comments`, `retro_votes` | anonymes (empreintes de votant) ; texte des commentaires chiffré (`body_encrypted`), il peut nommer quelqu'un | non appliquée | — |
| `retro_rate_limits` | empreinte | 6 h, 25 h (`modules/retro/src/Task/PurgeRateLimitHandler.php:28`, `:35`) | — |

### social

Publication sur les réseaux sociaux de l'unité. **AC** pour une publication publique (décision de la
roadmap). Destinataire : Meta.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `social_publications`, `social_communications` | C (auteur) ; légende, titre, image publiée | **non appliquée** | historique : auteur → NULL par le fournisseur (colonnes sans clé étrangère) ; **la publication chez Meta n'est pas effacée par le site** — ligne « conservé » de l'aperçu, avec la raison |
| `social_cards` | image floutée temporaire | à expiration (`modules/social/src/Task/PurgeCardsHandler.php:48`, durée non vérifiée) | laissée à sa purge |
| `social_connections` | jetons de la page de l'unité, chiffrés | — | hors périmètre |

### sos_staff

Numéro d'urgence du staff, renvoyé vers la personne de garde. IL. Destinataire : l'opérateur
téléphonique configuré.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `sos_oncall_assignments` | M · gardes par date | plus d'un an, **chaque jour** par la tâche planifiée `purge_oncall` (`modules/sos_staff/src/Task/PurgeOnCallHandler.php`, amorcée par `public/scheduler-bootstrap.php`) et aussi quand un administrateur enregistre un mois (`modules/sos_staff/src/Service/OnCallService.php`, `cleanupOlderThanOneYear()`) | supprimée (cascade `modules/sos_staff/schema.sql:71`) |
| `sos_settings` | M · numéro par défaut | — | anonymisé (`modules/sos_staff/schema.sql:42`) |
| `sos_provider_credentials` | configuration chiffrée de l'opérateur (peut contenir des numéros : non vérifié) | — | hors périmètre |

### support_dashboard

Tableau du mainteneur : n'existe que sur l'installation qui reçoit les rapports d'autres sites. IL du
mainteneur. **Source : d'autres installations.**

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `support_tickets` (+ archive chiffrée), `support_ticket_analyses` | T · e-mail de contact, description, instantanés chiffrés | **730 jours** (`modules/support_dashboard/src/Repository/SupportTicketRepository.php:49`, `modules/support_dashboard/src/Task/PurgeTicketsHandler.php:101-105`) | demande supprimée par l'index de l'adresse, avec son archive ; un ticket GitHub ouvert depuis elle : ligne « conservé » ; les analyses résument plusieurs demandes, sans personne recherchable : laissées à leur purge |
| `support_installations`, `support_mail_probes` | adresse d'un site, whois chiffré | **6 mois** sans rapport (`modules/support_dashboard/src/Service/SupportDashboardService.php:52`, `:350-353`) ; **sauf** pour une installation qui détient encore un ticket : elle est conservée jusqu'à la purge de son dernier ticket (730 jours, `modules/support_dashboard/src/Repository/SupportInstallationRepository.php`, `findIdsLastReceivedBefore()`) | hors périmètre d'une personne |
| `support_report_rate_limits` | empreinte d'IP | 24 h (`modules/support_dashboard/src/Service/SupportIntakeGuard.php:81`) | — |
| `support_monthly_*`, `support_desk_mapping_gaps` | aucune personne | — | — |

### test_tools

N'existe que sur une installation de test.

| Tables | Qui · quoi | Conservation réelle | À l'effacement |
|---|---|---|---|
| `captured_emails`, `captured_email_attachments` + fichiers | C, T · destinataire chiffré + index, message entier | les **500** derniers, `mail_capture_retention` (`modules/test_tools/src/Service/MailSandboxService.php:39-41`) | supprimées par l'index, avec le message brut, ses corps et ses pièces ; la copie (`cc`) n'a pas d'index |
| `mail_capture_allowed_recipients` | M, C, A, T · adresse chiffrée + index propre (`mail_capture_allowed_recipient`) | jusqu'au retrait de l'adresse par un administrateur (`modules/test_tools/src/Repository/AllowedRecipientRepository.php`) | l'adresse est retirée de la liste ; les courriels qui lui sont adressés sont de nouveau capturés |

### Modules sans donnée de personne propre

| Module | Pourquoi |
|---|---|
| `banner` | `banners` : visibilité et ordre ; le texte est un contenu modifiable du cœur |
| `documents` | documents de l'unité ; seul l'auteur (A, → NULL par la clé `ON DELETE SET NULL`) ; versions au-delà de cinq supprimées. Exception du test d'architecture |
| `leadership` | correspondance des libellés de formation Desk, sans personne |
| `llm_connector` | clés de fournisseurs chiffrées ; **n'enregistre rien** mais **transmet** à un fournisseur d'IA ce que les autres modules lui confient : déclare des traitements (D4), pas de fournisseur de données |
| `member_stats` | aucune table ; calcule à la lecture depuis `member_years` (D3) |
| `trombinoscope` | `trombinoscope_function_flags` ; le PDF est produit à la demande depuis les photos du cœur, mais **gardé sept jours** dans `storage/temp/trombinoscope/` (noms, totems, portraits, contacts des cadres si le réglage le veut) : son fournisseur vide tout ce cache à l'effacement d'un membre (IT-03) |
| `usage_stats` | compteurs de pages par motif de route, sans personne ; 3 années scoutes (`modules/usage_stats/src/Retention.php:31`) |

---

## 4. Les fichiers hors base

| Où | Quoi | Chiffré | Conservation réelle |
|---|---|---|---|
| fichiers `files` du cœur | photos de membres, de comptes, de staff | **non** | avec leur ligne (voir piège ci-dessous) |
| fichiers `files` du cœur | documents privés, documents de section, CSV Desk | oui | avec leur ligne ; CSV : 2 années scoutes |
| fichiers des modules | reçus, contrats, pièces jointes de courrier, fichiers de campagne, archives de support | oui | règle du module |
| galerie | photos et vidéos, variantes | **non** | non appliquée |
| `storage/temp/data_migration/` | archive de l'ancien site | **non** | 24 h |
| archive portable déposée pour une restauration | copie complète des données | oui | une semaine sans suite (`public/cron.php:585-587`) |
| paquets de support | extrait de diagnostic | oui | 7 jours (`core/Support/SupportPackageService.php:37`) |
| cache des PDF de section, miniatures de PDF | noms, pages | non | 7 jours (`core/Member/SectionRosterPdfService.php:64`) ; 30 jours (`core/File/PdfThumbnailCache.php:35`) |
| cache des PDF du trombinoscope (`storage/temp/trombinoscope/`) | noms, totems, portraits, et les coordonnées des cadres si `trombinoscope_show_contacts` est activé | non | 7 jours (`modules/trombinoscope/src/Service/TrombinoscopePdfService.php:54`) ; vidé à l'effacement d'un membre (IT-03) |
| sauvegardes | tout | chiffrées par un mot de passe généré (`core/Maintenance/Task/AutoBackupHandler.php:125-133`), sauf chez un hébergeur dont libzip ne sait pas chiffrer ; l'en-tête de `core/Maintenance/Task/SendRemoteBackupHandler.php:30-35`, qui dit la sauvegarde planifiée non chiffrée, semble périmé ; le vidage de base séparé : non vérifié | D7 |

---

## 5. Ce que l'effacement doit traverser (pour l'IT-03 et l'IT-04)

**Une adresse de famille trouve plus que la personne** (décision du mainteneur, 5 décembre 2026).
Une ligne retrouvée **seulement** par une adresse e-mail ou postale que d'autres membres partagent
n'est jamais effacée automatiquement : l'aperçu la montre « à vérifier à la main » (action `keep`,
`ErasurePreviewLine::toCheckByHand()`), et l'effacement la laisse. Concernés : la demande
d'inscription d'un autre enfant (`registration`), le foyer mis de côté où vit un autre membre
(`fees`), la réponse à un formulaire faite pour une autre fiche (`news`), l'envoi à l'adresse de
famille qui ne visait que d'autres membres (`mass_mail`). Là où l'adresse est celle du titulaire et
de personne d'autre (locataire, expéditeur, contact d'un propriétaire, ticket de support, liens de
connexion…), la ligne reste supprimée par l'adresse. Le détail par module est dans le bloc
« Résultat » de l'IT-04 (`docs/chantiers/CHANTIER-rgpd.md`) et la règle pour un module nouveau dans
`docs/module-development.md`.

**Clés qui bloquent la suppression d'un membre** (sans cascade ni `SET NULL`) — chaque fournisseur
concerné doit agir avant que le cœur ne supprime `members` :

| Clé | Colonne | Traitement proposé |
|---|---|---|
| `schema/core.sql:31` | `members.merged_into_member_id` | supprimer les fiches absorbées d'abord |
| `schema/core.sql:442` | `member_years.member_id` | le cœur supprime les années (leurs cascades suivent) |
| `schema/core.sql:714` | `fees_roster_snapshot_members.member_id` | supprimer |
| `modules/fees/schema.sql:184` | `fees_invoice_people.member_id` (nullable) | anonymiser |
| `modules/finance/schema.sql:695` | `finance_campaign_rows.member_id` (`NOT NULL`) | rendre nullable puis anonymiser — **fait à l'IT-03** (`FinancePersonalDataProvider`) |
| `modules/mass_mail/schema.sql:67`, `:439` | `audience_rows.member_id` (nullable), `targets.member_id` (`NOT NULL`) | supprimer : la ligne d'audience porte aussi l'adresse et les données chiffrées de la personne |
| `modules/registration/schema.sql:181`, `:208` | `linked_member_id`, `siblings.member_id` | supprimer la demande ou la ligne |

**Clés qui bloquent la suppression d'un compte** : `gallery_albums.created_by` et
`news_articles.created_by`, `NOT NULL` sans cascade — **rendues nullables à l'IT-03**, et passées à
`NULL` par `GalleryPersonalDataProvider` et `NewsPersonalDataProvider` avant le cœur. La clé reste
sans `ON DELETE SET NULL` : le comparateur de schéma ne repère une clé que par son nom, il ne la
migrerait pas. `tests/Core/Privacy/AccountErasureAcrossModulesOnMysqlTest.php` efface de bout en bout
un compte auteur dans chaque module.

**Colonnes de compte ou de membre sans clé étrangère** (rien ne les détache, seul le fournisseur) :
`social_publications.user_account_id`, `social_communications.created_by`, les colonnes
`*_member_id` de `rental` (gestionnaires et actions) et les `*_account_id` de ses actions (#1418). Le test d'architecture
les repère par leur nom.

**Lignes d'un compte que rien n'emporte** : `push_subscription_request_log` et
`security_alert_slots` n'ont aucune clé étrangère vers `user_accounts`
(`schema/core.sql:1308-1313`, `:1327-1333`). L'effacement d'un compte les supprime explicitement,
par `user_account_id`.

**Cascades qui emportent trop** :

- `discussion_groups.created_by_member_id … ON DELETE CASCADE` (`modules/groups/schema.sql:99`) :
  tout le groupe, messages des autres compris. À mettre à `NULL` avant.
- `discussion_group_posts.author_user_account_id` et `author_member_id` en cascade
  (`modules/groups/schema.sql:242-243`) : les réponses des autres partent avec le message. Décision
  à reprendre à l'IT-03 : supprimer le message de la personne avec ses réponses est cohérent avec la
  purge actuelle des messages (`GroupLifecycleService.php:173-194`), qui fait déjà ainsi.
- `files.owner_member_id … ON DELETE CASCADE` (`schema/core.sql:318`) et
  `user_account_photos` (`schema/core.sql:943`) : la ligne part, **le fichier reste sur le disque**.
  Le cœur doit noter les fichiers avant de supprimer la personne, et les supprimer après le commit,
  comme la roadmap le prévoit à l'IT-04.

**Rien ne retrouve une personne par son contenu** dans : les libellés bancaires, les textes libres
(évènements, articles, messages de groupe, commentaires de rétro, notes de campagne), les
destinataires d'un courrier reçu, le courrier différé. L'aperçu le dit (« non dénombrable ») plutôt
que de prétendre l'avoir fait.

---

## 6. Ambiguïtés à trancher par le mainteneur

Trois seulement. Chacune a une réponse par défaut, appliquée si rien n'est dit.

1. **Pièces comptables : 5 ou 7 ans.** La notice de départ écrit « Pièces comptables, locations :
   7 ans après la clôture de l'exercice ». Le code dit 7 pour Locations
   (`RentalRetentionService.php:56`) et **5 pour Finances** (`PurgeOldMovementsHandler.php:67`).
   **Par défaut** : on ne change aucune valeur ; la notice affiche la durée réelle de chaque module
   (« Comptes et justificatifs : 5 ans… ; Locations : 7 ans… »), lue dans les déclarations. La
   bonne durée dépend du statut juridique de l'unité, déjà au point 1 des « Points juridiques à faire valider » de la roadmap.
2. **Sauvegardes sans échéance.** Une sauvegarde manuelle reste tant qu'on n'en fait pas trois
   autres (D7). La notice ne peut donc pas donner de durée. **Par défaut** : pas de nouveau code ;
   la notice dit le mécanisme (phrase de D7) et non une durée. L'autre choix serait d'ajouter un âge
   maximal aux sauvegardes, hors de ce chantier.
3. **Une demande d'inscription jamais traitée n'expire jamais**
   (`RegistrationRequestRepository.php:1260-1269` ne prend que les demandes clôturées). **Par
   défaut** : on la laisse ; la notice écrit « 2 ans après la clôture de la demande », ce qui est
   vrai. L'autre choix serait de clôturer d'office une demande en attente depuis plus d'un an.

---

## 7. Écarts constatés en chemin

Pas dans le périmètre de l'IT-01, et corrigés par aucune itération de ce chantier sauf mention
contraire. Ils sont remontés au mainteneur dans le compte rendu de l'IT-01 : c'est lui qui ouvre
ou fait ouvrir l'issue de chacun, ce qui ne retarde aucune itération.

- **La page actuelle promet ce que le code ne fait pas** : suppression des anciens membres après
  5 ans ; suppression des réponses de réinscription « au plus tard lors de la suppression
  définitive » (`core/View/rgpd_default.html`, section 2.4, module Inscriptions) ; journal
  d'audit « 2 ans » (vrai) mais sauvegardes non mentionnées ; liens de connexion « supprimés après
  15 minutes » (invalides après 15 minutes, trace supprimée par la purge quotidienne, au plus tard
  le surlendemain).
- **La purge des gardes SOS ne tourne que quand un administrateur enregistre un mois**
  (`SosAdminController.php:812`).
- **Le courrier rattaché à une réservation purgée n'est pas supprimé si `inbound_mail` est
  désactivé** (`RentalRetentionService.php:177`, `?->`).

---

## 8. Durées du tableau de la notice, vérifiées

La section 8 du texte de départ de la notice, ligne par ligne.

| Ligne de la notice | Ce que le code fait | Preuve | Verdict |
|---|---|---|---|
| Fiche d'un membre : [durée] après son départ, puis effacée | effacée par la purge du cœur, la durée réglée après la fin de la dernière année scoute, une fois la première exécution confirmée (IT-04) | `core/Privacy/Retention/FormerMemberRetention.php` ; `core/Privacy/Task/PurgeFormerMembersHandler.php` | **vrai depuis l'IT-04** (D1, D2) |
| Compte : tant qu'il est utilisé ; supprimé sur demande | effacé par la même purge quand aucune fiche gardée ne porte son adresse, la durée réglée après la dernière connexion ; jamais un superadmin (IT-04) | `core/Privacy/Retention/FormerMemberRetention.php` | **reformulée selon D2 (IT-04)** dans `core/View/rgpd_default.html`, section 3.1 : « tant qu'une fiche porte son adresse, puis [durée] après la dernière connexion » |
| Demande d'inscription : 2 ans | 2 ans après la clôture ; jamais si non clôturée | `PurgeRegistrationRequestsHandler.php:40-45` ; `RegistrationRequestRepository.php:1260-1269` | **vrai à condition d'écrire « après sa clôture »** ; la réinscription n'a pas de durée (couverte par D1) |
| Fiche santé : 18 mois sans usage, ou dès que vous l'effacez | 18 mois depuis `last_used_at`, réglable ; bouton « Tout effacer » | `PurgeHealthSheetsHandler.php:53-54`, `:67-70` ; `HealthSheetRepository.php:274`, `:315` | **vrai** |
| Pièces comptables, locations : 7 ans après la clôture de l'exercice | Locations : 7 ans après la fin de l'année scoute du départ. Finances : **5 ans** après la fin de l'exercice. Créances et campagnes : jamais | `RentalRetentionService.php:56`, `:100-113` ; `PurgeOldMovementsHandler.php:67`, `:110-114` | **vrai pour Locations, faux pour Finances** (ambiguïté 1) |
| Messages et discussions : 24 mois après la dernière activité | 24 mois, épinglés exemptés ; groupe archivé supprimé 12 mois après ; jamais l'année en cours | `GroupLifecycleService.php:59-67`, `:163-232` | **vrai**, à compléter de l'exception des messages épinglés |
| Photos des activités : [règle déclarée] | aucune purge | aucune tâche dans `modules/gallery/src/Task/` hormis les téléchargements | **« conservées tant que l'unité ne les supprime pas ; retirées sur demande »** |
| Journal de sécurité : 2 ans | 730 jours, réglable, à chaque passe du cron | `public/cron.php:577-578` ; `public/index.php:920-932` | **vrai** ; il contient l'adresse IP |
| Liens de connexion : 15 minutes | valables 15 minutes ; trace supprimée par la purge quotidienne, au plus tard le surlendemain | `AuthService.php:21` ; `MagicLinkRepository.php:169-178` | **vrai pour la validité** ; écrire « valables 15 minutes ; leur trace est supprimée par la purge quotidienne, au plus tard le surlendemain » |
| Sauvegardes : [durée] | un nombre d'exemplaires, pas un délai | `public/index.php:1138-1176` ; `RemoteRetention.php:46-54` | voir D7 et l'ambiguïté 2 |

Lignes vraies que la notice pourra ajouter si elle veut (toutes appliquées) : notifications lues,
90 jours ; courrier reçu non rattaché, 90 jours ; covoiturages, 30 jours après la date ; données
d'un publipostage, 18 mois ; fichiers d'import Desk, 2 années scoutes ; tentatives de connexion,
7 jours.

---

## 9. Points juridiques à ajouter à la liste de la roadmap

Pas des ambiguïtés de code : des questions pour la validation juridique, ajoutées à la liste
« Points juridiques à faire valider » de la roadmap.

- **Le handicap venu de Desk** (`member_years.handicap_encrypted`) est une donnée de santé : sur
  quelle exception de l'article 9 repose-t-il ? Le site le reçoit de la fédération sans case de
  consentement.
- **La durée de 5 ans** est justifiée sur la page actuelle par la prescription en responsabilité
  civile. Pour un mineur, la prescription ne court en principe qu'à sa majorité : la justification
  est à revoir, pas forcément la durée.
