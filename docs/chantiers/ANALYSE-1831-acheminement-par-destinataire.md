# #1831 — Préférences d'acheminement par destinataire : analyse technique

> Code examiné sur `main` au commit `5fc0d303f` (14/12/2026), le même que celui cité par le ticket. C'est une analyse statique : aucune mesure de délivrabilité, aucun envoi réel.
> Les décisions marquées **[Q n]** attendent l'arbitrage du mainteneur. Les autres sont des propositions par défaut.

## 0. Décisions du mainteneur (14/12/2026) — elles priment sur le reste de ce document

| # | Sujet | Décision |
|---|---|---|
| D1 | Voie Authentification (révision de D13) | Les exceptions sont **autorisées sur les trois voies, sans restriction particulière** : mêmes choix que sur les autres voies, envoi local compris, sans avertissement spécial. L'automatisme des témoins reste limité à Masse (il n'a de mesures que là). Le journal de chaque message d'accès au compte garde le relais et la règle utilisés (diagnostic, pas restriction). D13 est réécrite en conséquence (ARCHITECTURE §8.106, `courrier-sortant-routage.md`, chantier courrier sortant). |
| D2 | « Ordre par défaut » | **Un seul sens : l'ordre habituel de la voie.** Dès qu'une exception existe pour un destinataire (domaine exact ou famille), chacune de ses voies sans relais choisi suit l'ordre habituel ; ni la règle de la famille ni les témoins ne s'appliquent alors à ce destinataire. Un domaine **sans** exception suit sa famille, puis les témoins (Masse), puis l'ordre habituel. Pas de mode « hériter » ni de colonne `mode` : une voie absente de l'exception = ordre habituel. |
| D3 | Préférences existantes (`mail_seed_routing_overrides`) | **Supprimées à la migration**, avec une ligne de journal qui en donne le nombre. Les témoins reproposent si leurs mesures le justifient. Pas de reprise ni de script inverse. |
| D4 | Cadence des publipostages | **Cadence prudente** : tant qu'une exception (ou une proposition des témoins) sur Masse désigne un relais autre que le premier disponible, taille de lot = minimum et intervalle = maximum parmi ce premier relais et les relais désignés qui ont du quota. |
| D5 | Libellé et contenu de la voie Authentification | **Déplacer dans #1831** la réinitialisation du mot de passe et les confirmations d'adresse (membre et inscription) vers la voie Authentification, par une **nouvelle finalité `MailPurpose::AccountAccess`** → `MailLane::Authentication`. L'**exemption de capture** (`SuspendedMailTransport`, `CaptureTransport`) **reste réservée à `MagicLink`** : une confirmation déclenchée sur une installation de test ne doit pas partir chez un vrai membre. Libellés : Authentification = « Liens de connexion, réinitialisation du mot de passe, confirmations d'adresse » ; Transactionnel = « Notifications, alertes, accusés de réception ». Les compteurs et la réserve suivent la voie. |
| D6 | Exception inapplicable | **Gardée et signalée** (icône ⚠ dans le tableau, avertissement sur Acheminement et Santé, archive de support) ; ignorée à l'envoi ; redevient active si le relais revient. Jamais supprimée sans action du superadmin. |
| D7 | Ordre de priorité et affichage | Ordre **fixe, non modifiable** : 1) domaines exacts, 2) familles, 3) propositions des boîtes témoins (Masse), 4) ordre par défaut. La page l'affiche dans cet ordre, avec un intertitre par groupe. |
| D8 | Écran | Voir la maquette `docs/chantiers/maquettes/acheminement-exceptions.html` : **un seul tableau « Ordre des relais »** (colonnes Destinataires, Authentification, Transactionnel, Masse), une ligne par exception plus la ligne « Tous les autres » (ordre par défaut) en dernier ; **chaque case affiche toujours l'ordre complet** (« 1. Mailjet → 2. Brevo → 3. Envoi local »), en gras quand l'exception le modifie, en gris sinon ; une **icône crayon** par ligne ouvre un **dialogue** (ordre par défaut : réordonner et activer les relais des trois voies ; exception : un sélecteur par voie « Ordre habituel » ou « <relais> d'abord », suppression). Cartes sur téléphone. « Ajouter une exception » ouvre le même dialogue (famille ou domaine exact). « Tester une adresse » sous le tableau. Auteur, date et domaines couverts par une famille sont dans le dialogue, pas dans le tableau. |

Conséquences sur la suite de ce document : le §2.1 tient compte de D2 (une ligne par cible, NULL = ordre habituel) ; le §2.2 suit D3 ; le §3.1 est tranché par D1 (sans les garde-fous proposés) ; le §3.2 par D2 ; le §3.3 par D4 ; C2 par D5 ; le §3.7 par D6.

## 1. Ce que fait le code aujourd'hui

### 1.1 La chaîne d'envoi

`MailTransportChain::deliver()` déroule ces étapes :

1. **Suspension.** Si la capture des messages est armée et ne tient plus, l'envoi est refusé, et ce refus est définitif.
2. **Voie.** Elle est déduite de `MailPurpose` seul (`MailLane::fromPurpose()`).
3. **Candidats** (`candidates()`). Pour chaque entrée de la voie dans l'ordre : on garde les entrées activées, dont le relais existe et est utilisable (local, ou hôte SMTP renseigné), et qui n'ont pas épuisé leur quota de cette voie (`MailReserve::laneCeiling()`, réserve déduite sur Masse seulement). Ensuite, `withoutOpenCircuits()` retire les relais mis de côté par le coupe-circuit, **sauf s'il ne resterait plus rien** : on garde alors le dernier (règle D15).
4. **Préférence** (`preferred()`). Elle ne s'applique que **si la voie est Masse et que le message a exactement un `To`**, et appelle `DomainPreferences::reorder()`.
5. **Essai des candidats dans l'ordre.** On compte l'envoi au succès. En cas d'échec, `MailFailure::classify()` ne charge le coupe-circuit que pour une faute du relais, jamais pour une faute du destinataire (`550 5.1.1`).

Les trois états de `candidates()` sont préservés par tout ce qui suit : `null` (chaîne illisible ou pas encore posée, donc envoi par le transport déjà configuré), `[]` (voie configurée mais épuisée, donc `LaneExhaustedException`), liste non vide.

**`reorder()` agit après le filtrage.** Une préférence ne peut donc jamais réintroduire un relais exclu, ni contourner l'exception du dernier candidat (une liste d'un seul relais ne se réordonne pas). Cette propriété est le socle de toute l'extension et elle doit rester.

### 1.2 La préférence actuelle

- **Stockage.** Le réglage `mail_seed_routing_overrides` contient une carte JSON `clé => id de relais`, plafonnée à **50**. Au-delà, l'entrée la plus ancienne est évincée.
- **Clés.** Il y a soit une **clé de fournisseur** (`gmail.com`, `outlook.com`, `yahoo.com`, `icloud.com`, `proton.me`, celles de `MxProviderMap`), soit un **domaine** (par exemple `hotmail.com`, ancienne colonne d'avant #422).
- **Recherche.** On cherche d'abord le domaine exact du destinataire, puis `providerOf(domaine)`, qui lit le **cache MX** (`mail_domain_providers`, domaine chiffré avec index aveugle, aucune résolution DNS sur le chemin d'envoi).
- **Écritures.** Il n'y en a que deux, toutes deux via `DomainRouting` (boîtes témoins) : `apply()` (bouton du superadmin, « relais suivant » de la voie Masse) et le mode automatique de `PurgeSeedCopiesHandler`. **Aucune saisie manuelle libre n'existe.** Le stockage ne distingue ni la voie, ni l'origine (bouton ou automatisme).

### 1.3 Constats qui comptent pour ce ticket

| # | Constat | Conséquence |
|---|---|---|
| C1 | `hotmail.com`, `live.be`, `msn.com`… ne relèvent d'une règle « Microsoft » (`outlook.com`) **qu'après** le passage de `ResolveMailboxProvidersHandler` sur ce domaine. Avant, `providerOf('hotmail.com')` renvoie `hotmail.com`. | Une règle de famille ne couvre pas les grands domaines publics dès le premier envoi. Il faut une **liste statique d'alias publics exacts** par famille (§3.4). |
| C2 | La voie **Authentification ne transporte que les liens de connexion** : `MailPurpose::MagicLink` n'est utilisé que par `AuthService` (l. 648). Les confirmations d'adresse et la réinitialisation du mot de passe partent en `Ordinary`, donc en **Transactionnel**. Pourtant `MailLane::detail()` et le ticket annoncent « Liens de connexion, confirmations d'adresse ». | Le libellé ment. Une règle « Authentification » ne toucherait pas ces messages. **[Q5]** |
| C3 | `BulkCadence::activeProvider()` (taille de lot et intervalle d'un publipostage) prend le **premier relais de Masse qui a du quota**, sans regarder les destinataires. | Un publipostage mixte dont les destinataires Microsoft passent par un autre relais est cadencé sur le mauvais relais. Ce défaut **existe déjà** avec les préférences des témoins. **[Q4]** |
| C4 | `mail_seed_copies` enregistre le fournisseur de la **boîte** (`gmail.com`), pas le **relais** qui a porté la copie. | Dès que les relais divergent selon le destinataire, une mesure « Microsoft » peut mélanger deux relais sans qu'on le sache. |
| C5 | Le domaine exact (`dupont-famille.be`) est une donnée personnelle (SECURITY.md §5 et §11), d'où le chiffrement de `mail_domain_providers`. Mais le réglage actuel et le journal (`journalRouting`, contexte `domain`) le gardent **en clair**. | Inoffensif tant que les clés ne sont que des fournisseurs. Avec une saisie libre de domaines, il faut le même traitement que le cache MX. |
| C6 | `isPlausibleDomain()` refuse tout ce qui n'est pas ASCII. `ext-intl` n'est pas exigée par `composer.json`. | Un domaine IDN (`société.be`) doit être saisi en forme ASCII (`xn--…`), ou converti quand `intl` est présente. |
| C7 | Les sondes à fournisseur imposé (`PinnedProviderTransport`) ne passent **pas** par la chaîne. | Elles restent intactes sans rien faire. À garder couvert par un test. |
| C8 | Le repli ne voit que les erreurs **synchrones** du relais. Les refus de politique de Microsoft (`S3150`, `5.7.x`) arrivent presque toujours en **rebond asynchrone**, après acceptation par le relais. **Cas existant à part :** un refus **synchrone** `5.7.x` renvoyé par le relais lui-même est classé `Provider` par `MailFailure::classify()` et compte contre ce relais pour le coupe-circuit (`MailTransportChain::recordFailure()`). | Pas de risque nouveau pour le coupe-circuit : une règle ne fait pas confondre « Microsoft refuse » et « le relais est en panne », puisque le rebond asynchrone n'atteint pas la chaîne. Le cas synchrone `5.7.x` reste tel qu'il est aujourd'hui : documenté, pas modifié (refonte de la classification hors périmètre). |
| C9 | Le message n'a qu'un `To`. Les `Cc` voyagent dans le même message, et `PhpMailerTransport` protège déjà le refus partiel. Un message à plusieurs `To` n'a aucune préférence. | On garde cette règle telle quelle : une préférence ne découpe jamais un message. |
| C10 | Les relances différées (`mail_deferred_messages`) rejouent `send()` avec sa finalité, donc la chaîne. | Une relance applique la règle **du moment de la relance**. C'est voulu et à documenter. |

## 2. Architecture proposée

### 2.1 Une couche manuelle séparée, mais un seul résolveur

On compare deux options :

- **(a) Étendre la carte JSON.** Clés composites, origine en suffixe, plafond relevé. C'est peu coûteux, mais il faudrait relire et réécrire tout le JSON à chaque écriture : course entre une modification du superadmin (HTTP) et la tâche quotidienne (cron). La valeur reste en clair (C5), et l'éviction par plafond est incompatible avec « une règle manuelle n'est jamais évincée ». **Rejetée.**
- **(b) Une table de règles et un résolveur unique.** Effort plus important (migration, dépôt, écran), mais les écritures sont atomiques par ligne, le chiffrement comme le cache MX est possible, le plafond est séparé par origine, et la règle est lisible par l'écran, le diagnostic, l'archive de support et la chaîne. **Recommandée.**

**Table `mail_routing_rules`** — **une ligne par cible et par origine**, les trois voies en colonnes. L'exception existe donc en tant que telle, même quand ses trois voies suivent l'ordre habituel (D2) :

| Colonne | Rôle |
|---|---|
| `id` | |
| `target_key` | **clé de cible non nulle**, première colonne de l'unicité (avec `origin`, voir ci-dessous) : `family:microsoft`, `family:google`… ou `domain:` suivi de l'index aveugle du domaine |
| `target_kind` | `family` ou `domain` (redondant avec `target_key`, pour la lecture) |
| `family` | clé de famille en clair (`microsoft`, `google`, `apple`, `yahoo`, `proton`), NULL pour un domaine |
| `domain_encrypted`, `domain_blind_index` | domaine exact chiffré, avec index aveugle ; NULL pour une famille. **Contexte de chiffrement propre** à cette colonne (`mail_routing_rules.domain_encrypted`), pour garder la protection contre le déplacement d'un chiffré d'une table à l'autre (SECURITY.md §30) ; **finalité d'index aveugle partagée** avec le cache MX (`mail_domain`), pour la jointure en PHP |
| `authentication_provider_id`, `transactional_provider_id`, `bulk_provider_id` | relais prioritaire de chaque voie ; **NULL = ordre habituel** de cette voie (D2) |
| `origin` | `manual` ou `seed` (une ligne `seed` n'a que `bulk_provider_id`) |
| `updated_at`, `updated_by` | id de compte, NULL pour la tâche |

- **Unicité** sur (`target_key`, `origin`), deux colonnes **non nulles** : MySQL et MariaDB l'appliquent vraiment, ce qui ne serait pas le cas d'un index composé de colonnes qui peuvent valoir NULL. Il y a donc au plus une exception manuelle et une proposition des témoins par cible.
- **Pas de clé étrangère vers `mail_providers`.** Un relais supprimé laisse une exception lisible « relais supprimé », signalée comme inapplicable (D6).
- **Plafonds.** 50 propositions `seed` (éviction de la plus ancienne). 200 exceptions `manual`, avec refus explicite à l'écran au-delà, **jamais d'éviction**. Le comptage et l'insertion d'une exception se font sous un verrou nommé (`mail_routing_manual_ceiling`, délai 0, #1844) : deux enregistrements simultanés ne peuvent plus dépasser 200 ; le second est invité à réessayer.

**Résolveur.** `DomainPreferences` reste le seul point de lecture du chemin d'envoi. Sa signature `reorder($candidates, $lane, $recipient)` ne change pas. Il lit la table **une fois par processus et par minute** (mémoire), pour qu'un publipostage de 400 messages ne fasse pas 400 lectures. Ordre de résolution pour une voie donnée :

1. exception `manual` sur le **domaine exact** ;
2. sinon, exception `manual` sur la **famille** du domaine (§3.4) ;
3. sinon, sur **Masse seulement**, proposition `seed` (domaine exact, puis famille) ;
4. sinon, l'ordre de la voie.

**La première ligne trouvée décide pour la voie** : si sa colonne de voie est NULL, c'est l'ordre habituel, sans descendre au niveau suivant (D2). Ensuite, comme aujourd'hui, le relais voulu passe en tête **s'il fait partie des candidats**, et sinon rien ne bouge.

**Garanties inchangées.** `preferred()` attrape toute exception de lecture et rend l'ordre tel quel. Aucune requête DNS. Rien ne dépend d'`inbound_mail` ni des témoins. Les trois états de `candidates()`, la règle du dernier candidat, quotas, réserve, capture et suspension s'appliquent **avant** la préférence.

### 2.2 Migration (D3)

- La migration crée la table et **supprime** le réglage `mail_seed_routing_overrides`, sans rien reprendre ni prévoir de script inverse. Elle écrit une ligne `info` dans le journal avec le **nombre** de préférences supprimées, jamais les domaines (SECURITY.md §11).
- Elle est idempotente : relancée, elle ne trouve plus de réglage et ne fait rien.
- Le réglage est retiré du registre des réglages dans le même lot.

### 2.3 Témoins

- `DomainRouting::apply()`, `clear()` et le mode automatique n'écrivent et n'effacent **que des lignes `seed`** sur Masse.
- L'automatisme **ne crée pas** de ligne `seed` sur une cible qui a une règle `manual` sur Masse : il la lit et s'abstient. La page des témoins dit alors « Choix manuel en place — voir Acheminement ».
- La page des témoins garde ses mesures et ses recommandations, et renvoie vers Acheminement pour toute règle manuelle. Il n'y a pas de second écran de configuration.
- **C4, honnêteté des mesures.** On ajoute `relay_id` à `mail_seed_copies`, renseigné au moment de l'envoi par le relais qui a réellement accepté la copie (connu dans `deliver()`, à passer par `SendTracking`). Les lignes de la page restent **par fournisseur de boîte** (pas de nouveau découpage des verdicts ni des seuils) :
  - `SeedCopyRepository::tallyByProviderSince()` renvoie en plus, par fournisseur, le **nombre de copies par relais** ;
  - `DomainRouting::readings()` ajoute ce mélange à chaque ligne, et la page l'affiche en une phrase : « mesuré via Mailjet (12), Brevo (3) » ;
  - les copies sans `relay_id` (antérieures au lot) comptent sous « relais inconnu ».

## 3. Points de conception

### 3.1 Authentification (révision de D13) [Q1]

D13 interdisait le routage sur la voie Authentification pour deux raisons : la durée de vie du lien (15 minutes) et un diagnostic impossible. Les risques réellement introduits par une règle **manuelle** sont les suivants :

| Risque | Analyse |
|---|---|
| Plus de connexion possible | Une règle **réordonne** des candidats déjà filtrés. Elle ne retire aucun repli, et le relais par défaut reste derrière. Le risque nouveau est un relais prioritaire qui **accepte puis ne livre pas** : le repli ne joue pas, puisque l'envoi a réussi. Ce risque existe déjà pour le premier relais de la voie aujourd'hui. |
| Superadmin enfermé dehors | C'est le même cas. Proposition : la voie Authentification **ne propose pas l'envoi local** comme relais prioritaire, l'écran demande une confirmation explicite, et la page « Tester une adresse » montre la route avant d'enregistrer. Les autres moyens de connexion (mot de passe, clé d'accès) ne passent pas par l'e-mail. |
| Attente | Aucune : pas de DNS, pas de cadence (`honoursCadence()` vaut faux hors Masse), lecture de table en mémoire. |
| Diagnostic | C'est la vraie objection de D13. Proposition : le journal `mail_sent` ou l'équivalent d'un lien de connexion ajoute `relay` et `rule` (« famille Microsoft, manuel ») dans son contexte. « Tester une adresse » (§3.5) répond sans envoyer. |
| Automatisme | **Jamais** sur Authentification ni Transactionnel : seul Masse a des mesures. |

### 3.2 Sémantique de « Ordre par défaut » [Q2]

Deux lectures sont possibles :

- **Hériter.** L'absence de règle à ce niveau : on descend au niveau suivant (famille, puis témoins, puis ordre de la voie). C'est le choix par défaut d'une nouvelle exception.
- **Forcer l'ordre habituel.** Une règle explicite qui **arrête** la résolution. Par exemple : « laposte.net est hébergé chez Microsoft, mais je ne veux pas qu'il suive la règle Microsoft ». Sur Masse, elle neutralise aussi une préférence des témoins.

Proposition : le sélecteur offre « Suivre la règle générale » (hériter, libellé contextuel : « comme Microsoft : Mailjet »), « Ordre habituel de la voie » (forcer) et la liste des relais. **Supprimer une exception** revient à tout hériter.

### 3.3 Cadence et quotas sur Masse [Q4]

- **Quotas.** Ils sont déjà justes : le compteur est par relais, et la chaîne écarte un relais plein avant la préférence. Si le relais préféré est plein, le destinataire Microsoft repart sur l'ordre normal. C'est voulu et visible au diagnostic.
- **Cadence.** C'est C3. Trois options :
  - (a) **Cadence prudente.** Tant qu'une règle Masse renvoie vers un relais **autre que le premier disponible**, la taille de lot devient le **minimum** et l'intervalle le **maximum** parmi le premier disponible et les relais prioritaires des règles (qui ont du quota). C'est simple et sans réorganisation des messages, au prix d'un publipostage plus lent (souvent négligeable : quelques centaines de messages).
  - (b) **Planification par relais.** Le lot est découpé selon le relais prédit pour chaque destinataire, avec une horloge par relais. C'est juste, mais cela touche `SendBatchHandler`, l'ordre des messages et le suivi, alors que la prédiction peut être démentie par un repli. **Coût élevé.**
  - (c) **Statu quo documenté.** C'est le défaut actuel, aggravé par des règles manuelles plus fréquentes.

  Recommandation : **(a)**.

### 3.4 Familles et identification du destinataire

- **Familles prises en charge**, et seulement celles que `MxProviderMap` reconnaît : Microsoft, Google, Apple (iCloud), Yahoo (AOL compris, MX chez Yahoo), Proton.
- **Alias publics exacts**, figés dans le code, pour qu'une règle de famille s'applique **avant** la résolution MX (C1) :
  - Microsoft : `outlook.com`, `outlook.be`, `outlook.fr`, `hotmail.com`, `hotmail.be`, `hotmail.fr`, `live.com`, `live.be`, `live.fr`, `msn.com`, `windowslive.com` ;
  - Google : `gmail.com`, `googlemail.com` ;
  - Apple : `icloud.com`, `me.com`, `mac.com` ;
  - Yahoo : `yahoo.com`, `yahoo.fr`, `yahoo.be`, `ymail.com`, `rocketmail.com`, `aol.com` ;
  - Proton : `proton.me`, `protonmail.com`, `protonmail.ch`, `pm.me`.

  La correspondance est **exacte**, jamais par suffixe ni sous-chaîne.
- **Domaines personnalisés.** Ils suivent le cache MX, qui retient le premier MX. Une **passerelle de filtrage** placée devant Microsoft (Proofpoint, Mimecast…) n'est pas reconnue : le domaine reste « inconnu » et seule une exception exacte le route. C'est honnête et documenté.
- **Toutes les voies notent leurs domaines.** Aujourd'hui, `note()` n'est appelé que sur Masse. Il faut le faire sur les trois voies (écriture légère, erreurs avalées), pour que le résolveur MX connaisse aussi les domaines des liens de connexion. Ces domaines restent non résolus tant que la tâche n'est pas passée, et la règle de famille ne s'applique alors qu'aux alias publics.
- **Normalisation.** Minuscules, espaces retirés, point final retiré. **IDN** : conversion en ASCII (`idn_to_ascii`) quand `intl` est présente, côté saisie comme côté destinataire. Sans `intl`, l'écran demande la forme `xn--…`.
- **Doublons.** Une seule règle manuelle par cible et par voie (garanti par l'index). Un domaine saisi qui est un alias d'une famille déclenche un avertissement : « hotmail.com fait déjà partie de la famille Microsoft — créer quand même une exception propre à ce domaine ? ».

### 3.5 Diagnostic « Tester une adresse »

Sur la page Acheminement, on saisit une adresse ou un domaine. **Rien n'est envoyé.** Pour chacune des trois voies, la page répond :

- la règle retenue (« Exception manuelle : famille Microsoft », « Boîtes témoins », « Aucune ») et pourquoi (alias public, MX en cache du jj/mm, domaine pas encore identifié) ;
- l'ordre prévu par la configuration ;
- la **disponibilité à l'instant** (quota, réserve, coupe-circuit), donc le relais qui serait essayé en premier maintenant ;
- la mention fixe : « Un relais qui accepte le message ne garantit pas qu'il arrive en boîte de réception. »

Le résultat n'est pas journalisé, et l'adresse saisie n'est ni stockée ni écrite dans un journal.

### 3.6 Confidentialité, droits et traçabilité

- **Droits.** Superadmin seulement (comme la page Acheminement), CSRF comme les routes `…/ordre` et `…/activation`, validation serveur (relais présent dans **cette** voie au moment de l'écriture, cible plausible).
- **Journal.** Une ligne `info` par création, modification ou suppression (`mail_routing_rule_changed`), avec la voie, la famille ou « domaine exact », le relais, l'origine et l'auteur. Le **domaine exact n'y figure jamais**, ni en clair ni en partie : seulement l'**id de l'exception** et « domaine exact » (SECURITY.md §8 et §11 : « the journal gets counters, never a domain »). Le contexte de `journalRouting` existant, qui écrit aujourd'hui la clé en clair, passe à la même règle pour les domaines ; les clés de famille (`microsoft`) restent en clair.
- **Archive de support.** `OutboundMailCollector` exporte le nombre d'exceptions par origine et par voie, et les exceptions de famille en clair. Les exceptions sur un domaine exact n'y apparaissent que **comptées**, jamais nommées.
- **Sauvegarde et restauration.** La table suit les sauvegardes ordinaires. Restaurer une base ne fait que restaurer des préférences, sans risque.

### 3.7 Règles devenues inapplicables [Q6]

Une règle peut devenir inapplicable : relais retiré de la voie, désactivé dans la voie, supprimé, ou sans serveur SMTP. Le chemin d'envoi l'ignore déjà, puisque le relais n'est pas parmi les candidats.

Proposition : **on la garde**, avec un badge « Inapplicable : relais désactivé dans cette voie » et un avertissement sur la page Acheminement, la page Santé et dans l'archive de support. Elle n'est jamais supprimée en silence. Si le relais est réactivé, elle redevient active d'elle-même.

## 4. Lots et effort relatif

| Lot | Contenu | Effort |
|---|---|---|
| 1 | Table, dépôt, migration qui supprime l'ancien réglage (D3), résolveur (manuel → témoins → voie), alias de familles, normalisation et IDN, `note()` sur les trois voies, `preferred()` étendu aux trois voies selon [Q1], journal du relais et de la règle sur les envois | M |
| 2 | Écran Acheminement : synthèse des voies, exceptions (liste, ajout, modification, suppression, mobile en cartes, clavier), états inapplicables, origine visible, liens depuis et vers les témoins | M |
| 3 | « Tester une adresse » | S |
| 4 | Cadence selon [Q4] et `relay_id` des copies témoins | S à M |
| 5 | Libellé et voie de l'Authentification selon [Q5], aide (`courrier-sortant.md`, `courrier-sortant-routage.md`), `design.md` §4.4, ARCHITECTURE §8.106 et réécriture de D13, archive de support | S |

**Ordre.** Le lot 1 d'abord. Ensuite, 2, 3 et 4 peuvent avancer en parallèle. Le lot 5 vient en dernier. Effort total estimé : **M à L**.

**Tests à adapter.** `DomainPreferencesTest`, `MailTransportChainTest` (trois voies, règle sur un relais filtré, dernier candidat, préférence illisible), `BulkCadenceTest`, `DomainRoutingTest`, `PurgeSeedCopiesHandlerTest` (l'automatisme s'abstient devant une règle manuelle), `OutboundMailControllerTest` (CSRF, rôles, validation), `SendBatchHandlerTest` (lot mixte, repli en cours de lot), `SendPathResolvesNothingTest` (étendu aux trois voies), test de migration (suppression journalisée de l'ancien réglage, migration idempotente), sondes épinglées inchangées, refus partiel en `Cc` inchangé.

## 5. Compatibilité avec #423

#423 vise un classement automatique des relais à partir des mesures. Ce ticket ne fait que des choix manuels, plus la cohabitation avec l'automatisme existant. L'origine `seed` et `relay_id` sur les copies sont exactement ce dont #423 aura besoin. Rien n'est clôturé ni élargi.
