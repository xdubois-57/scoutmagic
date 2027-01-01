# Chantier — Espace Comptes, sessions et ergonomie de la connexion renforcée (#2284)

> **Sources**, dans cet ordre en cas de divergence :
> 1. ce document ;
> 2. la maquette [`maquettes/comptes-connexion.html`](maquettes/comptes-connexion.html), à ouvrir depuis une copie du dépôt (elle charge le Bootstrap du site). Elle fait foi pour les écrans, les libellés et les états. Ses repères (« Notes et repères ») disent ce qui existe déjà (gris), ce qui s'ajoute (encadré vert) et où ;
> 3. le ticket #2284 ;
> 4. le chantier précédent [`CHANTIER-connexion-renforcee.md`](CHANTIER-connexion-renforcee.md) (#2261), dont les décisions D1 à D19 restent en vigueur sauf là où le § 1 ci-dessous les remplace.

## 0. Comment travailler

- **Avant de commencer**, lire :
  - `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md`, `design.md`, `docs/quality-pipeline.md` ;
  - la skill `security-checklist` : presque tout ce chantier touche `core/Security`, les sessions, les contrôleurs d'authentification, le courrier et des données personnelles ;
  - ce document en entier, puis la maquette écran par écran, notes visibles.
- **Relire le code de façon critique** avant chaque lot, et revérifier sur `main` les constats du § 2 : ils datent du 01/01/2027 (`f6dd7c927`).
- **Enchaîner les lots sans poser de question.** Toutes les décisions de produit, de design et de sécurité sont prises au § 1. On ne s'arrête que pour :
  - un écart nécessaire par rapport à la maquette ;
  - une impossibilité technique qui obligerait à changer une décision du § 1.

  Toute autre décision technique se prend, et se note dans la PR.
- **Paralléliser** ce que le § 4 désigne comme parallèle : un agent et une branche par lot. Si deux lots touchent le même fichier (`public/index.php`, `SECURITY.md`, `ARCHITECTURE.md`…), le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - `Refs #2284` dans le texte ; seule la PR du lot final porte `Corrige #2284` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Avant chaque commit** :
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` dans le même changement.
- **Code en anglais, interface en français.** Les libellés de la maquette sont à reprendre mot pour mot.
- **Données de test fictives seulement.**
- **Une vulnérabilité découverte en chemin** se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **Une nouvelle donnée personnelle** (tables `account_sessions` et `sign_in_journeys`, pays dans le journal) entre dans la même PR dans :
  - `docs/privacy/core.md` et `docs/privacy/inventory.md` ;
  - les déclarations de traitement (`CoreProcessingDeclarations`) ;
  - l'export et l'effacement RGPD (`CorePersonalDataProvider`), en coordination avec #2213.
- **À la fin du dernier lot** : commenter #2284 avec la liste des PR, puis **clôturer #2284**.

## 1. Décisions du mainteneur (01/01/2027)

### Organisation

| # | Décision |
|---|---|
| **R1** | **Un seul chantier**, avec une seule roadmap. |
| **R2** | **Nouvelle entrée « Comptes »** dans le menu Espace chefs d'U, colonne « Membres et année », **juste après « Membres »**. Icône `bi-person-badge`. Rôle `admin`, donc staff d'unité et superadmin. Deux sous-pages avec le sélecteur générique (`partials/page_picker`) :<br>• **Rechercher** (`/admin/accounts`, par défaut) ;<br>• **Sécurité de la connexion** (`/admin/accounts/securite`).<br>« Configuration › Comptes superadmin » ne change pas. |
| **R3** | **Staff d'unité et superadmin ont les mêmes droits** dans Comptes, **sessions comprises**. Les garde-fous de #2261 restent :<br>• aucune action sur son propre compte depuis Comptes ;<br>• connexion de moins de 10 minutes (`RecentAuthentication`) pour chaque action ;<br>• le compte d'un superadmin n'est débloqué que par un autre superadmin, ou par le staff d'unité s'il n'y a qu'un superadmin (D16) ;<br>• tout est contrôlé côté serveur. |
| **R4** | **Pas de suspension administrative** de compte dans ce chantier. `is_active` et `deactivate()` restent réservés à « Comptes superadmin ». |
| **R5** | **Une seule alerte hors de Comptes**, dans Points d'attention : les **comptes dont l'adresse est bloquée après un rebond**. Il n'y a pas d'autre lien préfiltré ailleurs : les compteurs et filtres vivent dans Comptes. |

### Connexion et assistant

| # | Décision |
|---|---|
| **R6** | **Le code de l'application d'authentification s'affiche sur un écran distinct** (remplace D10), sur la même page `/login`. La carte du mot de passe est remplacée par celle du code, sans navigation. Cet écran a « Étape précédente », qui ramène au mot de passe. |
| **R7** | **Ordre de l'assistant « Protégez votre compte »** (remplace D13) :<br>1. mot de passe, seulement s'il manque ;<br>2. installer ;<br>3. ajouter ;<br>4. code ;<br>puis la **clé numérique facultative, à la fin**, proposée seulement si le compte n'en a **aucune** (vérifié côté serveur).<br>Chaque étape jusqu'au code a « Étape précédente ». |
| **R8** | **Sur téléphone, à l'étape « Ajouter »**, la copie de la clé seulement : « Copier la clé » et trois consignes. **Le lien `otpauth://` est retiré** (il ouvre Mots de passe d'Apple sur iPhone, sans choix possible), ainsi que toute mention de ce comportement. Sur ordinateur : QR code avec la consigne « Utilisez l'application, pas l'appareil photo », et la clé manuelle en secours, avec « Copier ». |
| **R9** | **Le mot de passe de l'assistant** utilise le composant existant `partials/password_field.html.twig` et `password-field.js` : règles cochées en direct, confirmation, message « Les mots de passe ne correspondent pas ». Même rendu que Mon compte › Sécurité. |
| **R10** | **« App Store » et « Google Play »** sont des liens vers les fiches :<br>• Google Authenticator : `https://apps.apple.com/app/google-authenticator/id388497605` et `https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2` ;<br>• Microsoft Authenticator : `https://apps.apple.com/app/microsoft-authenticator/id983156458` et `https://play.google.com/store/apps/details?id=com.azure.authenticator`.<br>Ils s'ouvrent dans un nouvel onglet (`target="_blank" rel="noopener"`). |

### Mon compte

| # | Décision |
|---|---|
| **R11** | **Mon compte › Sécurité** gagne deux cartes après « Clés numériques » : **« Vos sessions »** et **« Activité de sécurité »** (90 derniers jours). |
| **R12** | **« Déconnecter partout »** :<br>• la case « Conserver mon mot de passe » disparaît, et le mot de passe est toujours retiré ;<br>• la section « Adresses secondaires sur vos fiches » disparaît de Mon compte : ces adresses se gèrent depuis la fiche du membre (`/members/{id}`) ;<br>• une phrase est ajoutée : « Les adresses secondaires des fiches de vos membres ne changent pas : chacune se vérifie depuis la fiche du membre. » |
| **R13** | **Mon compte › Notifications** gagne une carte **« E-mails groupés »**, juste après « Ce que vous recevez ». Elle n'apparaît que si l'adresse du compte est désinscrite des e-mails groupés, et propose « Rétablir les e-mails groupés », avec une confirmation simple, sans motif. |

### Fiche du compte

| # | Décision |
|---|---|
| **R14** | **La carte « Connexion » quitte la fiche du membre** pour la fiche du compte. La fiche du membre garde un renvoi compact : « Comptes qui reçoivent ses informations », un lien par adresse. L'onglet « Sécurité de la connexion » quitte Membres, et son ancienne adresse redirige. |
| **R15** | **Nouvelle action « Retirer une clé… »** dans la fiche du compte, en plus des actions de #2261. |
| **R16** | **Nouvelle action « Rétablir les e-mails groupés… »** dans la fiche du compte, pour une adresse désinscrite.<br>• **Motif obligatoire** : quand et comment la personne l'a demandé.<br>• Le motif va dans le journal et dans l'e-mail envoyé à la personne.<br>C'est le seul écart assumé à la phrase du ticket « ne jamais supprimer un refus de communication par une action générique de déblocage » : c'est une action dédiée, faite à la demande de la personne et tracée. |
| **R17** | **Trois états d'adresse distincts, jamais fusionnés** : rebond (blocage d'envoi), désinscription des e-mails groupés, verrouillage temporaire de connexion. |

### Géolocalisation, métriques, historique

| # | Décision |
|---|---|
| **R18** | **Géolocalisation IP : DB-IP Lite, pays seul** (base « IP to Country Lite », CC BY 4.0, mensuelle, sans compte). Jamais la ville : c'est un écart voulu au ticket. La géolocalisation est **purement informative** et ne change jamais un droit, un facteur ou une session. |
| **R19** | **Métriques de connexion gardées 90 jours**, puis supprimées, sans agrégat au-delà. |
| **R20** | **Historique de sécurité : 90 derniers jours**, pagination par 20. |
| **R21** | **Libellés** : jamais « habilité » ni « renforcée » seul. Les libellés de la maquette font foi : « Comptes qui peuvent se connecter », « Connexion renforcée pas encore configurée », « Adresses bloquées (rebond) », « Jamais connectés », « Lien par e-mail seulement », « Application d'authentification » (jamais « Application » seul). |

### Restent en vigueur

- D1 à D9, D11, D12 et D14 à D19 de #2261 (D15 est complétée par la condition « le compte n'a aucune clé » du lot C) ;
- les durées de session (D17) ;
- aucun nouveau facteur (SMS, push, codes de secours) ;
- pas de SSO ni d'OIDC (#895) ;
- pas de réglage de politique par compte ;
- les règles du pare-feu sont inchangées (#2165) ;
- les e-mails de connexion ne changent pas (#2149).

## 2. Constats dans le code (`main` à `f6dd7c927`)

### Comptes et membres

- `user_accounts` porte :
  - l'adresse chiffrée (`email_encrypted`) avec son index aveugle (`email_blind_index`) ;
  - le prénom et le nom chiffrés ;
  - `password_hash`, `password_changed_at`, `sessions_valid_from`, `is_super_admin`, `is_active`, `unreferenced_since`, `strong_auth_chosen_at`, `passkey_invitation_dismissed_at`, `last_login_at`, `created_at`.
- **Le compte est relié aux membres par l'adresse**, sans clé étrangère :
  - l'adresse Desk du membre, sauf si la paire est marquée `inactive` dans `member_emails` ;
  - ou une adresse secondaire `valid` de `member_emails`.
  - Voir `Core\Member\MemberAccountResolver` et `Core\Security\RoleResolver`.
  - Un compte peut porter plusieurs membres (un parent). `RoleResolver` lui donne **un seul rôle effectif** : le plus élevé.
  - `unreferenced_since` repère une adresse qui ne correspond plus à aucune fiche (`DetachedCredentialsService`).
- **Les noms et adresses sont chiffrés** : aucune recherche SQL n'est possible. La recherche des membres déchiffre en PHP (`Core\Member\Service\MemberSearchService`) et compare avec `Core\Service\TextNormalizerService::fold()`.
- La photo du compte est dans `user_account_photos`.

### Connexion

- **Routes** :
  - `GET /login` ;
  - `POST /login/magic-link`, `POST /login/password`, `POST /login/password/code` ;
  - `GET /login/passkey/options`, `POST /login/passkey/verify`.
- **Le code après le mot de passe** : `loginWithPassword()` répond `{"code_required": true, "code_token": …}`, puis `auth.js` affiche le champ **dans la même carte**. L'état intermédiaire est `PendingSecondFactor` : 5 minutes (`TTL_SECONDS = 300`), en session.
- **La dernière méthode** : le cookie `last_login_method` (`LastLoginMethodCookie`) ouvre l'onglet par défaut. Les méthodes sont celles de `LoginMethod` : `magic_link`, `password`, `passkey`.
- **Le journal des connexions** :
  - `AuthService::recordLogin()` écrit `login_success` (catégorie `core`, niveau `security`) avec `{method}` et met à jour `last_login_at` ;
  - `event_log.ip_address` porte l'IP, écrite par `JournalService` ;
  - **aucun échec de mot de passe n'est rattaché à un compte** : `login_attempts` garde un index aveugle de l'adresse et de l'IP, 7 jours ;
  - les annulations de clé numérique ne sont journalisées nulle part.
- **L'IP** est partout `REMOTE_ADDR`. SECURITY.md § 9 interdit `X-Forwarded-For` et `Forwarded`. Il n'y a pas de résolveur d'IP partagé avec le pare-feu : on lit `REMOTE_ADDR`, comme le reste du code.

### Assistant et clés

- **L'assistant** :
  - `StrongAuthController` : `GET /account/strong-auth`, `POST /account/strong-auth`, `/enable`, `/disable` ;
  - templates `account/strong_auth.html.twig` et `account/_authenticator_app_steps.html.twig`, JS `strong-auth.js` et `authenticator-app.js` ;
  - ordre actuel : accueil, clé, mot de passe, installer, ajouter, code ;
  - sur téléphone, l'étape « Ajouter » a un bouton `otpauth://` (`AuthenticatorAppService::provisioning()`).
- **La proposition de clé après la connexion** (`PasskeyOffer`, `PasskeyOfferCookie`, `AuthController::armPasskeyOffer()`, `GET /connexion/cle-numerique`) ne regarde **que le cookie** du navigateur, jamais les clés déjà enregistrées.

### Sessions

- **Les sessions sont des fichiers PHP** : `SessionManager`, `SessionStore`, `AuthSession`, `SessionRevalidator`, `PurgeSessionFilesHandler`.
- **Aucun registre ne relie une session à un compte**. La seule fermeture possible est globale : `sessions_valid_from` et `AccountAccessRevoker`.
- `SessionRevalidator` relit le compte à chaque requête : expiration, génération, identité, `sessions_valid_from`, appartenance.
- La PWA est reconnue par `sm_display=standalone` (D17).

### Carte Connexion et réglage des rôles (#2261)

- `Core\Member\Controller\MemberSignInController`, template `admin/members/_sign_in.html.twig`, inclus dans `admin/members/show.html.twig`.
- Routes :
  - `GET` et `POST /admin/members/securite` ;
  - `POST /admin/members/{id}/connexion/{account_id}/retirer-application` ;
  - `POST /admin/members/{id}/connexion/{account_id}/reinitialiser-mot-de-passe`.
- Services `MemberSignInService` et `StrongAuthRequirementService` : `tally()` compte chaque compte actif selon son rôle, et `save()` enregistre les rôles.
- Le décochage d'un rôle prévient par la tâche `NotifyStrongAuthLiftedHandler`.

### Adresses e-mail

- **Rebond** : `mail_bounce_states`, par index aveugle d'adresse, avec `blocked_at`, `category`, `status_code`. `BounceStateRepository::unblock()` existe et sert au bouton « Débloquer » actuel.
- **Désinscription des e-mails groupés** :
  - le lien de désinscription du module Publipostage (`modules/mass_mail`, `UnsubscribeController`) marque l'adresse partout ;
  - le cœur la lit et la rétablit par `Core\Member\EmailAddressReactivationService` (`isSuppressed($email)`, `restoreGroupMail($email, $actorId)`), derrière `AddressReactivationRegistry` : c'est la frontière propre avec le module ;
  - bouton existant : `POST /members/{id}/emails/{email_id}/restore-group-mail` (`MemberEmailAddressController::restoreGroupMail()`, rôle `identified`) ;
  - aide : `docs/help/adresses-email.md`.
- **Verrouillage temporaire** : `LoginThrottler` (par adresse et par source), `login_attempts`.

### Briques réutilisables

- `AccountSecurityChange` et `AccountSecurityAlertService` : e-mail et notification de sécurité, avec `security_alert_slots` pour la déduplication.
- `Core\Attention\AttentionPointProvider` : modèle, par exemple `Core\Security\LoginMailAttentionProvider`.
- Les tâches de fond : `core/Scheduler/CoreTaskHandlers.php` et `core/Security/Task/*`.
- Le journal : `event_log`, purgé après `journal_retention_days`, 730 jours par défaut.
- `Core\Service\TextNormalizerService`.
- `partials/page_picker.html.twig`.
- `partials/password_field.html.twig` avec `password-field.js`.

### Limite technique décidée ici

WebAuthn renvoie la **même erreur** (`NotAllowedError`) quand la personne annule et quand l'appareil n'a aucune clé pour le site : c'est voulu, pour ne pas révéler quelles clés existent. Le site **ne peut pas** distinguer ces deux cas. L'écran et les métriques les regroupent donc en « Non aboutie » ou « Clé annulée ou absente », et traitent à part l'erreur technique (vérification refusée par le serveur, réseau). La maquette le montre ainsi.

## 3. Spécifications par lot

### Lot A1 — Espace Comptes : recherche, fiche, déplacements (R2, R3, R14, R17, R21)

**Menu et routes.** L'entrée « Comptes » (R2) mène à ces routes, toutes en rôle `admin` :

| Méthode | Route | Rôle de la route |
|---|---|---|
| `GET` | `/admin/accounts` | Rechercher |
| `GET` | `/admin/accounts/{id}` | Fiche ; `{id}` = `user_accounts.id` |
| `GET` / `POST` | `/admin/accounts/securite` | Sécurité de la connexion |
| `GET` | `/admin/members/securite` | Redirection 301 vers `/admin/accounts/securite` |

- **L'ancien onglet** « Sécurité de la connexion » de Membres disparaît (`admin/members/_nav.html.twig`). Si Membres n'a plus qu'un onglet, le sélecteur disparaît.

**Rechercher.**

- **Quatre compteurs**, qui sont des liens vers la même page préfiltrée (`acces=oui`, `renforcee=a-configurer`, `adresse=bloquee`, `derniere=jamais`) :

  | Compteur | Définition |
  |---|---|
  | Comptes qui peuvent se connecter | `is_active` et (au moins un membre actif le rattache, ou `is_super_admin`), selon la même règle que la barrière de connexion de `RoleResolver` |
  | Connexion renforcée pas encore configurée | exigée par le rôle, et `StrongAuthStatus::isIncomplete()` |
  | Adresses bloquées (rebond) | compte actif (`is_active`) dont l'adresse a `mail_bounce_states.blocked_at` non nul ; même ensemble que le filtre `adresse=bloquee` et que le point d'attention (lot A2) |
  | Jamais connectés | `last_login_at` nul |

- **Champ de recherche** : nom, prénom ou adresse. Le nom et le prénom sont ceux du compte, ou à défaut ceux du premier membre rattaché. La comparaison passe par `TextNormalizerService::fold()` (accents et casse ignorés), sous-chaîne, déchiffrement en PHP comme `MemberSearchService`.
- **Filtres** (paramètres de requête, pour des liens partageables) :

  | Filtre | Valeurs |
  |---|---|
  | `role` | `identified`, `intendant`, `chief`, `admin`, `superadmin`, `none`. `none` = « Aucune fiche de membre (ne peut plus se connecter) » = `unreferenced_since` non nul, ou aucun membre et pas superadmin. |
  | `renforcee` | `active`, `a-configurer` (libellé « Exigée, pas encore configurée »), `non` |
  | `derniere` | `30j`, `12m` (plus de 12 mois), `jamais` |
  | `methode` | `mot-de-passe`, `application`, `cle`, `aucune` (lien seulement) |
  | `acces` | `oui` (peut se connecter, définition du compteur ci-dessus), `non` (ne peut pas se connecter) |
  | `adresse` | `bloquee` (comptes actifs dont l'adresse est bloquée après un rebond) |

- **Résultats** : 50 par page, triés par nom. Chaque ligne affiche les initiales ou la photo, le nom, l'adresse, le rôle et un badge (« Connexion renforcée » ou « Lien par e-mail seulement »). La dernière connexion est affichée au-dessus de 576 px.
- Pas d'export dans ce chantier.

**Fiche du compte.** Cartes, dans cet ordre (maquette, écran 5) :

1. **En-tête**
   - La photo de `user_account_photos`, sinon les initiales. **Jamais la photo d'un membre.**
   - Le nom, normalisé pour l'affichage comme ailleurs sur le site.
   - L'adresse.
   - Le statut : « Active · dernière connexion … », ou « Sans membre ni rôle depuis le … ».
2. **Rôle et origine des droits**
   - Le badge du rôle effectif.
   - La liste des fiches qui donnent un droit : nom, fonction de l'année, nature du lien (« adresse Desk, parent », « adresse secondaire confirmée »).
   - Un lien vers chaque fiche, **seulement si l'opérateur peut l'ouvrir** (même contrôle que `/admin/members/{id}`).
   - S'il y a plusieurs fiches : « Ses droits viennent de N fiches ; le rôle le plus élevé s'applique ».
   - Sans fiche : « Son adresse ne correspond plus à aucune fiche de membre : le compte ne peut plus se connecter. »
3. **Connexion** (la carte déplacée, enrichie)
   - Les lignes :
     - Mot de passe : défini, avec sa date, ou « Aucun » ;
     - Application d'authentification : date d'ajout et dernière utilisation ;
     - Clés numériques : nom, date de création et dernière utilisation de chacune ;
     - Connexion renforcée : Active, avec sa cause (exigée pour le rôle X et/ou choisie) ; ou « Exigée, pas encore configurée » ; ou « Non active ».
   - Les actions de #2261 y sont déplacées (routes au lot A2).
4. **Adresse e-mail et connexion** (R17), trois lignes distinctes :
   - **Rebond** : « Adresse joignable : aucun rebond. », ou « Envois bloqués depuis le … : [motif lisible de `category` et `status_code`]. Aucun lien de connexion ne peut lui parvenir. », suivi du bouton existant « Débloquer ».
   - **Désinscription des e-mails groupés**, seulement si `EmailAddressReactivationService::isSuppressed()` :
     - texte : « Désinscrite des e-mails groupés [depuis le …, si la date est connue], par le lien au bas d'un e-mail groupé. Elle reçoit toujours les liens de connexion et les messages personnels. Elle peut les rétablir elle-même depuis la page de l'un de ses animés. » ;
     - bouton « Rétablir les e-mails groupés… » (lot A2).
   - **Verrouillage** : « Connexion non verrouillée. », ou « Connexion verrouillée jusqu'à HH:MM après plusieurs mots de passe incorrects (se lève toute seule). », d'après `LoginThrottler`, pour l'adresse seulement.
5. **Sessions** et 6. **Activité de sécurité** : ajoutées par les lots D et E. Elles sont absentes tant que ces lots ne sont pas fusionnés.

**Fiche du membre** (R14).

- Retirer l'inclusion de `_sign_in.html.twig` dans `admin/members/show.html.twig`.
- À la même place, juste après « Données Desk », mettre la carte « Comptes qui reçoivent ses informations » :
  - une ligne par adresse qui ouvre un compte (`MemberAccountResolver`) ;
  - la nature du lien ;
  - un lien vers `/admin/accounts/{id}`.
- Une adresse sans compte n'apparaît pas.

**Docs** :
- `docs/help/membres-admin.md` et `docs/help/fiche-membre-admin.md` : retirer la carte Connexion ;
- nouvelle aide `docs/help/comptes-admin.md` : recherche, fiche, définitions des compteurs ;
- `ARCHITECTURE.md` : routes.

### Lot A2 — Actions de la fiche du compte et Points d'attention (R3, R5, R15, R16)

**Routes**, toutes `POST`, CSRF, rôle `admin`. Elles suivent toutes les règles de R3 et refusent sur son propre compte.

| Route | Action |
|---|---|
| `/admin/accounts/{id}/reinitialiser-mot-de-passe` | Reprend `MemberSignInService::resetPassword()` et ses effets (sessions fermées, clés, appareils synchronisés et de notification retirés, lien envoyé). Libellé « Envoyer un lien pour définir un mot de passe » si le compte n'en a pas. Boîte de confirmation dédiée (maquette, `dlg-reset`), avec le texte actuel de `_sign_in.html.twig`. |
| `/admin/accounts/{id}/retirer-application` | Reprend #2261 |
| `/admin/accounts/{id}/retirer-cle` | Nouvelle, avec le champ `credential_id` (l'`id` de `webauthn_credentials`, vérifié comme appartenant au compte) |
| `/admin/accounts/{id}/fermer-sessions` | Lot D |
| `/admin/accounts/{id}/sessions/{public_id}/fermer` | Lot D |
| `/admin/accounts/{id}/retablir-e-mails-groupes` | Nouvelle, avec le champ `reason` (obligatoire, 5 à 500 caractères) |

- Les anciennes routes `POST /admin/members/{id}/connexion/{account_id}/…` sont **supprimées**, sans redirection, puisque ce sont des actions.

**« Retirer une clé… »** (R15)
- La boîte de confirmation liste les clés du compte si elles sont plusieurs (boutons radio), avec le texte de la maquette.
- Effets :
  - supprime la ligne de `webauthn_credentials` ;
  - ferme **toutes** les sessions du compte (`sessions_valid_from`, comme les autres actions de récupération de D16) ;
  - nouveau cas `AccountSecurityChange::PasskeyRemovedByStaff`, avec l'e-mail et la notification qui nomment l'acteur ;
  - journal `security`.
- Si c'était la seule méthode de connexion forte d'un compte en connexion renforcée, rien de plus : le mot de passe et le code restent.

**« Rétablir les e-mails groupés… »** (R16)
- La boîte de confirmation reprend la maquette, avec un `textarea` « Quand et comment vous l'a-t-elle demandé ? », obligatoire.
- Effets :
  - `EmailAddressReactivationService::restoreGroupMail($email, $actorId)` ;
  - journal `security` avec `{actor, reason}` ;
  - e-mail à la personne, nouveau modèle **non modifiable** `group_mail_restored_by_staff`, dans `EmailTemplateRegistry`. Il dit qui a rétabli les e-mails groupés, reprend le motif, et explique comment se désinscrire de nouveau (le lien au bas de chaque e-mail groupé).
- Le bouton n'apparaît que si `isSuppressed()`.

**Points d'attention** (R5)
- Nouveau fournisseur `Core\Security\AccountMailBlockedAttentionProvider` (ou `Core\Attention\…`, au choix selon ARCHITECTURE.md).
- Il compte les comptes actifs dont l'adresse a `mail_bounce_states.blocked_at` non nul.
- S'il y en a au moins un :
  - titre « N comptes ne reçoivent plus d'e-mails » ;
  - texte « Leur adresse est bloquée après des rebonds : ils ne peuvent plus recevoir de lien de connexion ni de réinitialisation. » ;
  - lien « Voir ces comptes » vers `/admin/accounts?adresse=bloquee`.
- Borné et indexé, comme le veut l'interface. Aucune adresse n'est affichée dans le point.

**Docs** : aide `comptes-admin.md` (récupération : mot de passe, application, clé, e-mails groupés) et `SECURITY.md` (nouvelles actions et leurs garde-fous).

### Lot B — Écran de connexion (R6, R21)

- **Onglets** (les libellés suivent la maquette) : « Lien par e-mail », « Mot de passe », « Clé numérique ». L'onglet par défaut reste celui du cookie `last_login_method`. Rien ne dit quelles méthodes un compte possède.
- **L'écran du code** :
  - quand `POST /login/password` répond `code_required`, `auth.js` masque la carte de connexion et affiche la carte « Code de votre application », dans la même page et sans recharger ;
  - le focus va dans le champ, qui porte `inputmode="numeric"`, `autocomplete="one-time-code"`, `maxlength="6"` et `pattern="[0-9]{6}"` ;
  - le collage est accepté : espaces et tirets retirés ;
  - **à 6 chiffres, envoi automatique** à `POST /login/password/code`, une seule fois (champ et bouton désactivés pendant la requête). Le bouton « Valider » reste pour le clavier et les lecteurs d'écran ;
  - code faux : message de la maquette, champ vidé, focus ; le mot de passe n'est pas redemandé ;
  - plus de 5 minutes (`PendingSecondFactor` expiré) : état « Délai dépassé » avec « Recommencer » ;
  - « Étape précédente » ramène à la carte du mot de passe, adresse conservée, mot de passe vidé ; le `code_token` en mémoire est abandonné ;
  - le freinage, l'anti-rejeu et les 5 minutes ne changent pas ;
  - les messages d'erreur passent par `role="alert"`.
- **Clé numérique** : deux messages (voir « Limite technique » au § 2), chacun avec des boutons vers les autres méthodes permises.
  - `NotAllowedError` ou `AbortError` → « Non aboutie » ;
  - toute autre erreur (y compris un refus de `POST /login/passkey/verify`) → « Erreur technique ».
- **Lien par e-mail** : inchangé, D11 compris.
- **Docs** : `docs/help/se-connecter.md` et `docs/help/application-authentification.md`.

### Lot C — Assistant « Protégez votre compte » et proposition de clé (R7 à R10)

- **Ordre** (R7). Le serveur sait quelles étapes s'appliquent :
  - mot de passe si `password_hash` est nul ;
  - application si aucune `account_totp_secrets` ;
  - clé si aucune `webauthn_credentials`.

  L'accueil liste les étapes qui s'appliquent ; la clé est marquée « Si vous le souhaitez ». Le compteur « Étape x sur y » et la barre d'avancement ne comptent que les étapes obligatoires.
- **Mot de passe** (R9) :
  - inclure `partials/password_field.html.twig` (`field_id`, `confirm_name`, `confirm_label: 'Confirmer le mot de passe'`), et charger `password-field.js` en module ;
  - ajouter, avant le champ, un `<input type="email" autocomplete="username" value="{{ email }}" hidden>` (ou `visually-hidden`, `tabindex="-1"`, `aria-hidden="true"`) pour que les gestionnaires de mots de passe rattachent le mot de passe au bon compte ;
  - le mot de passe n'est écrit qu'avec l'application, après le code juste, comme aujourd'hui.
- **Installer** (R10) : les quatre liens, et la phrase « Un gestionnaire de mots de passe qui affiche des codes (Mots de passe d'Apple, 1Password, Bitwarden…) convient aussi. »
- **Ajouter** (R8) :
  - sur ordinateur : QR code, consigne « Utilisez l'application, pas l'appareil photo », et `<details>` « Impossible de scanner ? Tapez la clé » avec « Copier » ;
  - sur téléphone (le mécanisme actuel `data-setup-device` qui choisit l'affichage reste) : les trois consignes de la maquette, la clé et « Copier la clé ». Après la copie : « Clé copiée. Collez-la dans l'application. »
  - Si `navigator.clipboard.writeText` échoue, la clé est sélectionnée.
  - **Supprimer le bouton `otpauth://` et son texte.** `provisioning()` garde l'URI pour le QR.
- **Code** : même champ et même envoi automatique que le lot B.
- **Retours** : « Étape précédente » sur mot de passe, installer, ajouter et code, sans perdre ce qui est tapé (les étapes sont des sections d'une même page). Pas de retour sur la clé ni sur « C'est fait ».
- **Clé facultative**, à la fin, quand le compte n'a aucune clé et que `PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()` répond vrai. Sinon on passe directement à « C'est fait ».
  - Un bandeau en tête : « Connexion renforcée active. Votre mot de passe et votre application sont enregistrés. »
  - Le champ « Nom de la clé » est prérempli par l'étiquette d'appareil du lot D (par exemple « iPhone (Safari) »), modifiable, 100 caractères au plus.
  - « Créer la clé » ou « Pas maintenant ». Une annulation WebAuthn revient sur cette étape, avec le message « Non aboutie » et le bouton « Pas maintenant ».
  - Le journal et l'e-mail de la clé sont ceux d'aujourd'hui.
- **Proposition après connexion** (`armPasskeyOffer()`) : ajouter la condition « **le compte n'a aucune clé** » (requête sur `webauthn_credentials`), avant le cookie. Un compte qui a une clé, même créée ailleurs, ne voit plus jamais la proposition. L'ajout volontaire reste dans Mon compte.
- **Docs** : `docs/help/connexion-renforcee.md` et `docs/help/application-authentification.md`.

### Lot D — Registre des sessions (R3, R11, R12)

**Table** `account_sessions`, dans `schema/core.sql` et une migration additive :

| Colonne | Type | Rôle |
|---|---|---|
| `id` | INT UNSIGNED, AUTO_INCREMENT, PK | |
| `public_id` | CHAR(32), UNIQUE | 16 octets aléatoires en hexadécimal ; seul identifiant montré dans une page ou un formulaire |
| `user_account_id` | INT UNSIGNED, NOT NULL | FK vers `user_accounts`, `ON DELETE CASCADE` |
| `secret_hash` | CHAR(64), NOT NULL | SHA-256 d'un secret de 32 octets gardé **seulement dans la session PHP** |
| `method` | VARCHAR(20), NOT NULL | `magic_link`, `password`, `password_totp`, `passkey`, `unknown` |
| `device_label` | VARCHAR(100), NOT NULL | Par exemple « iPhone · application installée », « Windows · Edge » |
| `country_code` | CHAR(2), NULL | Lot F |
| `created_at` | DATETIME, NOT NULL | |
| `last_seen_at` | DATETIME, NOT NULL | |
| `expires_at` | DATETIME, NOT NULL | La date d'expiration du cookie de cette session, mise à jour chaque fois que le site renvoie ce cookie (connexion, `markAuthenticatedNow()`, prolongation de l'application installée), c'est-à-dire aux mêmes dates que `SessionRevalidator` |
| `revoked_at` | DATETIME, NULL | |

- Index : `(user_account_id, revoked_at)` et `(expires_at)`.
- **Aucune IP, aucun user-agent brut, aucun identifiant de session PHP.**

**Création** : dans `AuthSession::login()`, ou juste à côté dans `admit()`, pour chaque méthode.
- La ligne est insérée ; `public_id` et le secret en clair sont écrits dans la session (`SessionStore`).
- `device_label` vient d'un petit analyseur **sans dépendance**, `Core\Security\DeviceLabel` :
  - système : iPhone, iPad, Android, Windows, Mac, Linux, sinon « Appareil » ;
  - navigateur : Safari, Chrome, Edge, Firefox, Samsung Internet, sinon « Navigateur » ;
  - « application installée » remplace le navigateur quand `sm_display=standalone` est présent.

**Vérification** : dans `SessionRevalidator`, après les contrôles existants, sur chaque requête authentifiée.
- Lire la ligne par `public_id`, comparer le hash du secret **en temps constant**, et exiger `revoked_at IS NULL`.
- Sinon, la session est fermée comme une session expirée.
- `last_seen_at` est mis à jour au plus **toutes les 5 minutes**, par un `UPDATE … WHERE id = ? AND last_seen_at < ?`.
- **Adoption des sessions existantes** : une session authentifiée sans `public_id` reçoit une ligne à sa première requête, avec `method = unknown`, `created_at` = `issued_at` de la session et `expires_at` calculé comme le fait `SessionRevalidator`. Aucune session n'est coupée par le déploiement.
- **Une session pas encore adoptée n'a pas de ligne à fermer.** Nouvelle colonne `user_accounts.unregistered_sessions_closed_at` (DATETIME NULL) :
  - « Fermer toutes les autres sessions » et « Fermer toutes ses sessions » y écrivent l'heure courante, en plus de marquer les lignes ;
  - l'adoption est **refusée**, et la session fermée, si son `issued_at` est antérieur à cette date ;
  - la session courante a déjà sa ligne, elle n'est donc pas touchée.

**Fermeture** :
- une session : `revoked_at` ;
- « toutes les autres » : toutes sauf la session courante ;
- « toutes » (admin, « Fermer toutes ses sessions ») : toutes, plus `sessions_valid_from` et `unregistered_sessions_closed_at`. **Rien d'autre** : ni clés, ni appareils de notification, ni carnet d'adresses (c'est la différence avec « Déconnecter partout » et la réinitialisation).
- Chaque fermeture est un `UPDATE … WHERE revoked_at IS NULL`, donc sûre face aux accès concurrents.
- « Déconnecter partout », `AccountAccessRevoker` et toute action de récupération faite par le staff marquent **toutes** les lignes.
- **Un changement de mot de passe par la personne** (Mon compte, premier mot de passe dans l'assistant) marque toutes les lignes **sauf celle de la session courante**, comme le code actuel garde cette session (`AccountController`, `StrongAuthController`).
- Journal `security`, **sans** `public_id`.

**Expiration et purge** :
- une ligne est vivante si `revoked_at` est nul et `expires_at` est dans le futur ; les dates suivent donc exactement celles de `SessionRevalidator` (30 jours dans un navigateur, renouvelés par une reconnexion ; 90 jours glissants dans l'application installée, D17) ;
- une nouvelle tâche `PurgeAccountSessionsHandler`, quotidienne, supprime les lignes révoquées ou expirées depuis plus de sept jours.

**Mon compte › Sécurité** (R11) : la carte « Vos sessions », après « Clés numériques ».
- Chaque session vivante affiche son icône, son étiquette, « Maintenant » ou la durée depuis la dernière activité, la méthode, le pays « (estimé) », et le badge « Session actuelle ».
- Un bouton « Fermer » (avec confirmation) sur chaque autre session.
- « Fermer toutes les autres sessions ».
- La mention « Pays estimé d'après l'adresse IP… » suivie du lien « IP Geolocation by DB-IP » (lot F ; tant que F n'est pas fusionné, la mention et le pays sont absents).
- Routes `POST /account/sessions/{public_id}/fermer` et `POST /account/sessions/fermer-autres`, CSRF, `identified`, limitées à ses propres sessions (un `public_id` d'un autre compte donne 404).

**Fiche du compte** : la carte « Sessions », avec le même rendu sans badge, et les routes du lot A2. Elle est visible du staff d'unité et du superadmin (R3). Les boîtes de confirmation sont celles de la maquette, à la troisième personne (`dlg-one-admin`, `dlg-all`) ; celles de Mon compte s'adressent à la personne (`dlg-one`, `dlg-others`).

**« Déconnecter partout »** (R12) :
- supprimer `keep_password` du template et du contrôleur (un champ reçu est ignoré) ;
- supprimer la section des adresses secondaires et la variable `secondary_emails` de la vue ;
- ajouter la phrase de R12 ;
- adapter le texte de la confirmation `data-confirm` ;
- la route `POST /account/secondary-emails/delete` reste : elle peut encore servir ailleurs. Vérifier ses appelants, et la supprimer si plus rien ne l'utilise.

**Docs** : `SECURITY.md` (le registre, le secret hors base, l'adoption, la purge), `ARCHITECTURE.md`, `docs/privacy/*`, aide `mon-compte-securite.md`.

### Lot E — Activité de sécurité (R11, R20)

- **Source** : `event_log` du compte, sur les 90 derniers jours, par 20, avec le bouton « Plus ancien ». Aucune nouvelle table.
- **Événements affichés**, avec leur libellé et leur icône, comme dans la maquette :
  - `login_success` : méthode, étiquette d'appareil et pays, pris dans le contexte du journal (les lots D et F y ajoutent `device` et `country`) ;
  - l'ajout, le retrait et le remplacement de l'application, y compris par le staff ;
  - l'ajout et le retrait de clé, y compris par le staff ;
  - mot de passe choisi, changé, réinitialisé par le staff ;
  - connexion renforcée activée, désactivée ou plus exigée ;
  - sessions fermées ;
  - « Connexion depuis un nouveau pays » (lot F) ;
  - e-mails groupés rétablis.
- **Codes incorrects** : nouvel événement `login_totp_failed`, journalisé à chaque code faux après un mot de passe juste (le compte est alors connu), avec seulement `{device}`. À l'affichage, les échecs d'une même tentative de connexion sont regroupés : « Code incorrect (2 fois), puis connexion réussie ».
- **Jamais affichés** : les mots de passe incorrects (le compte n'est pas prouvé) et les événements sans `user_account_id`.
- **Aucune IP affichée**, aucun identifiant réutilisable.
- **Affichage** : dans Mon compte › Sécurité pour soi, et dans la fiche du compte pour le staff d'unité et le superadmin.
- **Docs** : aide et `docs/privacy/core.md` (ce qui est montré, et à qui).

### Lot F — Géolocalisation par pays (R18)

- **Base** : DB-IP « IP to Country Lite » au format MMDB, `https://download.db-ip.com/free/dbip-country-lite-AAAA-MM.mmdb.gz`.
  - Nouvelle tâche `UpdateGeoIpDatabaseHandler`, mensuelle (le 3 du mois), avec un nouvel essai quotidien en cas d'échec.
  - Téléchargement par `Core\Http\BoundedHttpClient`, comme `DownloadBlocklistHandler` (#1529, #1900) : HTTPS seulement, délai de transfert explicite (60 secondes) et plafond `maxBytes` de 20 Mo pour le fichier compressé. La décompression est bornée elle aussi (50 Mo au plus, lecture par blocs), pour qu'une archive piégée ne remplisse ni la mémoire ni le disque.
  - Décompression dans un fichier temporaire, contrôle par une lecture d'essai, puis remplacement atomique (`rename`).
  - L'ancien fichier est gardé tant que le nouveau n'est pas valide.
  - Emplacement : le dossier de données privé du site, hors de la racine web et **hors des sauvegardes** (il se retélécharge).
- **Lecture** : la bibliothèque `maxmind-db/reader`, en PHP pur, Apache-2.0, à ajouter à Composer (justifier dans la PR, puis mettre à jour `NOTICE`). Service `Core\Security\Geo\CountryResolver::countryOf(string $ip): ?string`, IPv4 et IPv6, sur `REMOTE_ADDR` seulement.
  - Une IP privée, réservée ou inconnue, un fichier absent ou illisible : `null`, sans erreur visible, sans effet sur la connexion ni sur la vitesse (une seule lecture par connexion, jamais par requête).
- **Usage** :
  - le pays est écrit à la création de la session (`account_sessions.country_code`) et dans le contexte `login_success` (`country`) ;
  - rien d'autre n'est géolocalisé.
- **Pays inhabituel** (observation seulement), après une connexion réussie :
  - si le pays est connu, **et** que le compte a au moins 3 connexions réussies avec pays connu dans les 90 derniers jours, **et** que ce pays n'en fait pas partie :
    - journal `login_new_country`, niveau `security` ;
    - **notification de sécurité** (e-mail et notification par `AccountSecurityAlertService`, nouveau cas `AccountSecurityChange::NewCountrySignIn`), que l'appareil soit nouveau ou non. L'étiquette d'appareil est un vocabulaire court (système et navigateur) : un attaquant sur « Windows · Chrome » aurait la même étiquette que sa victime, donc elle ne sert pas de condition ;
    - au plus **une alerte par pays et par 30 jours** (`security_alert_slots` ou `account_action_log`, portée `geo:XX`) ;
  - texte de l'alerte : « Une connexion à votre compte a eu lieu depuis [pays] (estimé d'après l'adresse IP), sur [appareil], par [méthode]. Si c'est vous, rien à faire. Sinon, vérifiez vos sessions dans Mon compte › Sécurité et changez votre mot de passe. » ;
  - jamais de blocage, jamais de facteur en plus ;
  - un historique insuffisant, un pays inconnu ou une première connexion ne sont **jamais** des anomalies.
- **Attribution** : le lien « IP Geolocation by DB-IP » (`https://db-ip.com`) à côté de tout pays affiché, plus `NOTICE` et `docs/privacy/core.md`.
- **État de la base** : un nouveau contrôle `Core\Alert\Check\GeoIpDatabaseCheck`, sur le modèle de `BackupAgeCheck`, signale un fichier absent ou vieux de plus de 62 jours. Il ajoute aussi une ligne au diagnostic de la page Support.
- **Docs** : `SECURITY.md` (finalité, aucune incidence sur l'accès, `REMOTE_ADDR`), `docs/privacy/*` (pays dérivé, rétention = celle du journal et des sessions), aide « localisation estimée ».

### Lot G — Métriques « Utilisation de la connexion » (R19)

**Table** `sign_in_journeys` :

| Colonne | Type | Rôle |
|---|---|---|
| `id` | INT, PK | |
| `token_hash` | CHAR(64), UNIQUE | Hash d'un jeton aléatoire gardé en session |
| `kind` | ENUM `login`, `setup` | |
| `mode` | ENUM `voluntary`, `required`, NULL | Pour `setup` |
| `first_method` | VARCHAR(20), NULL | |
| `final_method` | VARCHAR(20), NULL | |
| `outcome` | ENUM `in_progress`, `succeeded`, `expired` | |
| `errors` | JSON | Compteurs `password_wrong`, `totp_wrong`, `link_expired`, `passkey_not_completed`, `passkey_error`, `throttled` |
| `setup_flags` | JSON | `had_password`, `had_app`, `password_set`, `app_confirmed`, `key_added`, `key_declined` |
| `user_account_id` | INT, NULL | **Rempli seulement à la réussite** |
| `started_at` | DATETIME | |
| `last_event_at` | DATETIME | |
| `ended_at` | DATETIME, NULL | |

- **Pas d'adresse, pas d'IP, pas de code, pas de jeton en clair.**

**Définitions** :
- **Parcours `login`** : commence au premier envoi d'un formulaire de connexion (demande de lien, mot de passe, options de clé) et reste le même tant que la session pré-connexion vit.
  - Il se termine `succeeded` à l'ouverture de session. Un lien confirmé dans un autre navigateur termine le parcours de la fenêtre qui l'a demandé.
  - Il se termine `expired` après 30 minutes sans événement (passage par la tâche de purge).
  - Changer de méthode ne crée pas un nouveau parcours : `final_method` change.
- **Parcours `setup`** : de l'affichage de l'accueil de l'assistant au code juste (`succeeded`), ou `expired` après 24 h sans événement. Une reprise dans les 24 h continue le même parcours.
- **Temps médian** : `ended_at − started_at` des parcours `setup` réussis sur la période, interruptions comprises. L'effectif est affiché entre parenthèses.

**Événements client** : `POST /connexion/evenement` (`public`, CSRF).
- Corps `{type: passkey_not_completed | passkey_error}`, rattaché au parcours de la session.
- Au plus 10 par parcours, ignoré sans parcours, idempotent.
- Aucun autre événement client : un « abandon » n'est jamais déduit d'un changement de page.

**Freinage et robots** : `throttled` compte les refus de `LoginThrottler`. La carte affiche à part « N essais freinés ou automatisés », à partir de ces parcours et du journal `login_lockout`.

**Affichage** : la carte « Utilisation de la connexion » sous la configuration des rôles, périodes 7, 30 (par défaut) et 90 jours. Elle contient exactement les blocs de la maquette :
- 4 chiffres : connexions abouties sur total, configurations terminées sur commencées, temps médian (n), réinitialisations par le staff (comptées dans `event_log` : `password_reset_by_staff`, `authenticator_app_removed_by_staff`, `passkey_removed_by_staff`) ;
- les étapes de configuration ;
- le tableau des méthodes : abouties par `final_method`, non abouties par la dernière méthode essayée ; « Mot de passe seul » = connexion par mot de passe sans application ;
- les difficultés.

Règles d'affichage :
- **Les pourcentages sont masqués sous 10 parcours** ; avec un dénominateur nul, « Pas encore de données ».
- Barres horizontales aux couleurs sémantiques du site, lisibles sans la couleur (valeur écrite).

**Purge** : une tâche quotidienne supprime les parcours de plus de 90 jours et passe en `expired` ceux qui sont inactifs. Rien n'est reconstruit pour la période avant la mise en service : la carte dit « Données depuis le … ».

**Docs** : `docs/privacy/*` (finalité, 90 jours, pas de surveillance individuelle), aide « Lire les chiffres ».

### Lot H — Comptes › Sécurité de la connexion, présentation compacte (R2, R21)

- La page déplacée (lot A1) prend la forme de la maquette :
  - une `list-group` avec une ligne par rôle, dans l'ordre Membres et parents, Intendants, Animateurs, Staff d'unité, Superadmins ;
  - sur chaque ligne : le libellé (`<label>` de l'interrupteur), « N comptes · M déjà configurés » et un `form-switch` à droite.
- **Comptage** : `StrongAuthRequirementService::tally()` étendu.
  - Par rôle : le nombre de comptes actifs de ce rôle effectif, le nombre de comptes configurés (mot de passe et application) et le nombre sans mot de passe.
  - Chaque compte a **un seul rôle effectif**, donc les sommes ne comptent jamais un compte deux fois.
  - Les superadmins sont comptés dans « Superadmins » seulement.
- **Synthèse** : trois cases (« Comptes concernés », « Déjà configurés », « À configurer → », cette dernière étant un lien vers `/admin/accounts?renforcee=a-configurer`), une barre d'avancement et la phrase sur ceux qui n'ont pas de mot de passe.
  - Elle se recalcule **en direct**, à partir des chiffres par rôle embarqués dans la page.
  - Le serveur recalcule à l'enregistrement.
- **Décocher un rôle** : un avertissement en direct (texte de la maquette), puis, à l'enregistrement, une boîte de confirmation qui reprend le nombre de comptes dont la connexion renforcée sera désactivée. Le comportement de D9 est inchangé.
- Sur téléphone : rien ne défile horizontalement. Thèmes clair et sombre.

### Lot I — Mon compte › Notifications : e-mails groupés (R13)

- La carte « E-mails groupés » (texte de la maquette), après « Ce que vous recevez », **seulement si** `EmailAddressReactivationService::isSuppressed()` est vrai pour l'adresse du compte connecté.
- Le bouton « Rétablir les e-mails groupés » ouvre une confirmation simple, sans motif.
- `POST /account/e-mails-groupes/retablir` (CSRF, `identified`) appelle `restoreGroupMail($email, $selfId)` : mêmes effets, même journal et même confirmation que le bouton existant de la page d'un animé, qui reste en place.
- Les adresses secondaires ne sont pas concernées : elles se gèrent depuis les fiches.
- **Docs** : `docs/help/adresses-email.md` et l'aide de Mon compte.

## 4. Lots, ordre et parallélisme

| Vague | Lot | Effort | Dépend de |
|---|---|---|---|
| 1 | **A1** — Espace Comptes : recherche, fiche, déplacements | L | — |
| 1 | **B** — Écran de connexion | M | — |
| 1 | **C** — Assistant et proposition de clé | M | — (réutilise l'étiquette d'appareil du lot D si elle est déjà fusionnée ; sinon, une étiquette provisoire au même format, que D remplace) |
| 1 | **D** — Registre des sessions, Vos sessions, Déconnecter partout | L | — |
| 1 | **F** — Géolocalisation par pays (service, tâche, attribution) | M | — |
| 1 | **I** — Carte « E-mails groupés » | S | — |
| 2 | **A2** — Actions de la fiche du compte et Points d'attention | M | A1, D (routes des sessions) |
| 2 | **H** — Sécurité de la connexion compacte | S | A1 |
| 2 | **E** — Activité de sécurité | M | D, F |
| 2 | **G** — Métriques | L | B, C |
| 3 | **J** — Vérification et clôture | S | tous |

**La vague 1 tourne en parallèle (six agents), puis la vague 2 (quatre agents).** Dès que D et F sont fusionnés, l'intégration du pays dans les sessions et le journal se fait dans le lot qui arrive en second.

**Lot J — Vérification et clôture.**
- Parcours réel dans un navigateur, sur ordinateur et en émulation mobile (Playwright : Chromium et WebKit) :
  1. première connexion par lien avec obligation et sans mot de passe, assistant complet, clé « Pas maintenant » ;
  2. compte déjà équipé d'une clé sur un autre navigateur : ni proposition ni étape clé ;
  3. mot de passe puis code faux, puis code juste ; délai dépassé ; « Étape précédente » ;
  4. mot de passe oublié avec application : le code est demandé ;
  5. clé annulée ;
  6. changer de téléphone ;
  7. staff : retirer l'application, une clé, rétablir les e-mails groupés (motif), fermer une session, puis constater la déconnexion effective de l'appareil visé ;
  8. refus sur son propre compte et sur un superadmin (D16) ;
  9. compte à plusieurs fiches ; changement de rôle ;
  10. adresse bloquée, et point d'attention ;
  11. anciennes URL (`/admin/members/securite`, `/account#…`).
- Relecture face à la maquette, écran par écran, en thème clair et sombre.
- Ligne de la maquette passée à « livré » dans `maquettes/README.md`.
- **Commentaire sur #2284** avec la liste des PR et la liste de contrôle du § 6 (à faire par le mainteneur), **puis clôture de #2284**.

## 5. Tests à ajouter (au minimum)

- **Comptes** :
  - droits : `admin` et `superadmin` seulement, 403 sinon ;
  - un admin ouvre et gère le compte d'une autre personne (cas autorisé, testé à part) ;
  - IDOR : un `{id}` inexistant donne 404 ; un `credential_id` ou un `public_id` qui n'appartient pas au compte de l'URL donne 404, y compris dans `/account/sessions/{public_id}/fermer` ;
  - refus sur soi ; D16 pour les superadmins ;
  - `RecentAuthentication` exigée ;
  - recherche par nom, prénom, adresse, accents et casse ; chaque filtre et chaque compteur, avec leurs définitions exactes ;
  - photo : celle du compte, sinon les initiales, jamais celle d'un membre ;
  - origine des droits : plusieurs fiches, lien seulement si l'opérateur peut ouvrir la fiche ;
  - redirection de `/admin/members/securite` ; fiche du membre sans carte Connexion, avec le renvoi.
- **Actions** :
  - retirer une clé : ligne supprimée, sessions fermées, e-mail, journal ;
  - rétablir les e-mails groupés : motif obligatoire (vide ou trop long refusé), service appelé, e-mail avec motif, journal ; bouton absent si l'adresse n'est pas désinscrite ;
  - jamais de déblocage de rebond par cette action.
- **Connexion** :
  - `code_required` affiche l'écran du code ; envoi automatique unique à 6 chiffres ; collage avec espaces ;
  - code faux : pas de nouvelle demande de mot de passe ; expiration à 5 minutes ;
  - « Étape précédente » ;
  - messages des clés (`NotAllowedError`, autre erreur) ;
  - aucune fuite de l'existence d'un compte.
- **Assistant** :
  - ordre selon l'état du compte ; composant mot de passe (règles, confirmation) ; champ `username` caché présent ;
  - pas de lien `otpauth://` sur téléphone ; liens des stores exacts ;
  - retours ; rien d'écrit avant le code juste ;
  - étape clé absente si le compte a une clé ; « Pas maintenant » termine ;
  - proposition après connexion absente si le compte a une clé, quel que soit le cookie.
- **Sessions** :
  - création pour chaque méthode ; secret jamais en base ; comparaison en temps constant ;
  - révocation effective à la requête suivante ; « toutes les autres » épargne la courante ;
  - « toutes les autres » ferme aussi une session antérieure au déploiement, **pas encore adoptée**, qui revient ensuite (adoption refusée) ;
  - un changement de mot de passe par la personne garde la session courante ; une reconnexion au 29e jour prolonge `expires_at`, et la ligne reste listée et n'est pas purgée ;
  - adoption d'une session antérieure ; `last_seen_at` limité à 5 minutes ;
  - expiration à 30 jours (navigateur) et 90 jours glissants (application installée) ; purge ;
  - « Déconnecter partout » et les actions de récupération marquent toutes les lignes ; `keep_password` ignoré ;
  - accès concurrents (double fermeture).
- **Activité** :
  - les événements attendus seulement ; regroupement des codes faux ;
  - aucun mot de passe incorrect ni événement sans compte ; 90 jours ; pagination.
- **Géolocalisation** :
  - IPv4, IPv6, IP privée ou inconnue ; fichier absent, périmé ou corrompu (aucune incidence sur la connexion) ;
  - tâche de mise à jour (succès, échec, remplacement atomique) ;
  - pays inhabituel : seuil de 3 connexions, notification même sur un appareil déjà vu, déduplication à 30 jours, historique vide, pays inconnu ;
  - `REMOTE_ADDR` seulement (un `X-Forwarded-For` est ignoré).
- **Métriques** :
  - parcours : erreurs puis réussite ; méthodes alternées sans double comptage ; en cours et expiré ; annulation de la clé facultative (jamais comptée comme un échec) ;
  - zéro et faible volume (pourcentages masqués sous 10) ;
  - événement client limité et idempotent ; purge à 90 jours ; aucune donnée interdite dans la table.
- **Rôles** : comptage unique ; recalcul en direct identique au calcul serveur ; confirmation au décochage ; D9 inchangé.
- **E-mails groupés dans Mon compte** : carte visible seulement si l'adresse est désinscrite ; rétablissement ; adresses secondaires non concernées.
- **RGPD** : `account_sessions` et `sign_in_journeys` (parcours réussis du compte) dans l'export et l'effacement ; les déclarations de traitement sont à jour.

## 6. Vérifications sur appareils réels (à faire par le mainteneur)

Claude Code ne pilote ni un iPhone ni un téléphone Android. Le lot J fournit dans son commentaire de clôture cette liste à cocher :

| Appareil | À vérifier |
|---|---|
| iPhone, Safari et application installée | Le mot de passe de l'assistant est proposé à l'enregistrement. « Copier la clé » puis collage dans Google Authenticator, et dans Mots de passe d'Apple. Retour dans l'assistant, champ du code. Saisie automatique du code. Clé numérique (Face ID). |
| Android, Chrome et application installée | Les mêmes points, avec Google Authenticator et Microsoft Authenticator |
| Windows (Chrome, Edge, Firefox) et macOS (Safari, Chrome) | QR scanné depuis l'application d'un deuxième appareil. Clé manuelle. Clé numérique (Windows Hello, Touch ID). |
| Tous | Fermer une session depuis un autre appareil, puis constater la déconnexion au clic suivant. Thème sombre. |

## 7. Hors périmètre

- La suspension administrative d'un compte (R4).
- La ville dans la géolocalisation, toute protection adaptative (blocage, facteur en plus, score de risque), la localisation GPS.
- Les SMS, la notification push d'approbation et les codes de secours ; le SSO et l'OIDC (#895).
- Tout changement des durées de session, des règles du pare-feu (#2165) ou des e-mails de connexion (#2149).
- L'export de la liste des comptes.
