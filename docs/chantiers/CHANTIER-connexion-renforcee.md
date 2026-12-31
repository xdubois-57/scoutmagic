# Chantier — Connexion renforcée : mot de passe + application d'authentification (#2261)

> **Sources**, dans cet ordre en cas de divergence :
> 1. ce document ;
> 2. la maquette [`maquettes/connexion-renforcee.html`](maquettes/connexion-renforcee.html), à ouvrir depuis une copie du dépôt (elle charge le Bootstrap du site), qui fait foi pour les écrans, les libellés et les états. Sur les pages existantes, ses repères (visibles avec « Notes et repères ») disent ce qui existe déjà, ce qui s'ajoute (encadré vert) et où ;
> 3. le ticket #2261.

## 0. Comment travailler

- **Avant de commencer**, lire :
  - `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md`, `design.md`, `docs/quality-pipeline.md` ;
  - la skill `security-checklist` : tout ce chantier est dans `core/Security`, les contrôleurs d'authentification et les sessions ;
  - ce document en entier.
- **Relire le code de façon critique** avant chaque lot, et revérifier les constats du § 2 sur `main`.
- **Enchaîner les lots sans poser de question.** On ne s'arrête que pour un changement de design par rapport à la maquette, ou pour un manque de clarté fonctionnelle. Une décision technique ordinaire se prend et se note dans la PR.
- **Paralléliser** ce que le § 4 désigne comme parallèle : un agent et une branche par lot. Si deux lots touchent le même fichier, le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - `Refs #2261` dans le texte ; seule la dernière porte `Corrige #2261` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Avant chaque commit** :
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` dans le même changement.
- **Code en anglais, interface en français.** Données de test fictives seulement : faux comptes, faux secrets TOTP (les vecteurs de la RFC 6238 conviennent).
- **Une vulnérabilité découverte en chemin** se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **À la fin du dernier lot** : commenter #2261 avec la liste des PR, puis **clôturer #2261**.

## 1. Décisions du mainteneur (30/12/2026)

### Le modèle

| # | Décision |
|---|---|
| **D1** | **Par défaut, rien ne change** : lien magique et mot de passe, plus une ou plusieurs clés numériques facultatives. Aucun mot de passe n'est imposé à qui n'est pas en connexion renforcée. |
| **D2** | **La connexion renforcée** est un paramètre du compte. Active, elle **interdit le lien magique** ; on se connecte par **mot de passe + code TOTP**, ou par **clé numérique** (sans code). Elle exige un mot de passe et une application d'authentification configurés. |
| **D3** | **Un seul second facteur : TOTP** (application d'authentification). La notification push, les SMS et les codes de secours sont **hors périmètre**. |
| **D4** | **L'application d'authentification se configure aussi seule.** Configurée sans connexion renforcée, son code est demandé **après le mot de passe**, et le lien magique reste possible. Désactiver la connexion renforcée garde l'application, le code reste donc demandé après le mot de passe. |
| **D5** | **La clé numérique** reste la méthode recommandée (badge « Recommandé ») et dispense toujours de mot de passe et de code. Elle reste **facultative**, parce qu'elle ne suit pas toujours la personne sur ses autres appareils : le mot de passe et le TOTP restent obligatoires en connexion renforcée. |

### Qui l'active

| # | Décision |
|---|---|
| **D6** | **Chacun peut l'activer pour soi** dans Mon compte › Sécurité. |
| **D7** | **Le staff d'unité l'exige par rôle** : Membres et parents (identifiés), Intendants, Animateurs, Staff d'unité, **Superadmins**. Le superadmin a le même écran. **Rien n'est coché par défaut.** C'est une **sous-page de Membres** (`/admin/members/securite`), avec le sélecteur générique de sous-pages, sans nouvelle entrée de menu. Il n'y a **pas de réglage par membre**. |
| **D8** | **Exigée par le rôle** : dans Mon compte, l'interrupteur est coché et grisé, avec la raison (« Exigée par l'unité pour votre rôle d'animatrice »). L'application ne peut pas être retirée ; on peut « Changer de téléphone ». |
| **D9** | **Décocher un rôle désactive** la connexion renforcée chez ceux à qui elle n'était exigée que par ce rôle **et** qui ne l'avaient pas activée eux-mêmes. Le lien magique leur revient. Leur mot de passe et leur application restent configurés (D4), et chacun reçoit l'e-mail de sécurité. Ceux qui l'avaient activée eux-mêmes la gardent. Le compteur de l'écran l'annonce avant d'enregistrer. Il faut donc retenir, par compte, **« activée par la personne »** séparément de **« exigée par le rôle »**. |

### Le parcours

| # | Décision |
|---|---|
| **D10** | **À la connexion par mot de passe**, si le compte a une application d'authentification : le champ « Code de votre application » apparaît **dans la même carte**, sous le mot de passe, seulement **après** un mot de passe juste. Il n'y a pas de nouvelle page. La session n'est créée qu'après le code. |
| **D11** | **Lien magique demandé en connexion renforcée** : l'écran « Vérifiez vos emails » est **identique pour tous**. Au lieu du lien, l'e-mail explique comment se connecter (mot de passe + code, ou clé numérique, avec « Mot de passe oublié ? »), sans lien cliquable. Rien ne révèle quels comptes sont en connexion renforcée. |
| **D12** | **Mot de passe oublié** : lien par e-mail, nouveau mot de passe, puis connexion normale avec le code. La réinitialisation n'ouvre jamais de session à elle seule (comme aujourd'hui). |
| **D13** | **L'assistant « Protégez votre compte »** est commun à deux entrées : l'activation depuis Mon compte, et l'obligation à la connexion. Ses étapes, dans l'ordre :<br>1. **clé numérique**, recommandée et facultative (« Passer cette étape ») ; proposée seulement si l'appareil sait en créer une et qu'aucune n'a été créée depuis ce navigateur ;<br>2. **mot de passe**, seulement s'il n'y en a pas ;<br>3. **installer l'application**, 4. **ajouter le compte** (QR code sur ordinateur, bouton `otpauth://` sur téléphone, clé manuelle avec « Copier »), 5. **recopier le code**.<br>**La clé numérique de l'étape 1** est enregistrée dès la fin de sa cérémonie WebAuthn, comme depuis Mon compte (avec son e-mail de sécurité), et reste acquise si la personne abandonne ensuite. **Les étapes 2 à 5** ne sont enregistrées qu'ensemble, après un code juste : le mot de passe choisi à l'étape 2 non plus ; abandonner avant ne change rien d'autre. « Changer de téléphone » et « Configurer » entrent directement à l'étape 3. |
| **D14** | **Exigée et incomplète à la connexion** : la session est **limitée** à l'assistant, à « Se déconnecter » et à l'ajout d'une clé numérique, sur le modèle de `ProfileCompletionGate`. |
| **D15** | **Proposition de clé numérique** après une connexion par lien ou mot de passe, une fois les étapes obligatoires faites, si l'appareil sait créer une clé et qu'aucune n'a été créée depuis ce navigateur. « Plus tard » la repropose sur cet appareil après 30 jours. « Ne plus me demander sur cet appareil » l'arrête sur ce navigateur (cookie strictement nécessaire). Elle n'est jamais montrée juste après l'assistant, pendant une session limitée, ni après une connexion par clé. |
| **D16** | **Pas de codes de secours.** Téléphone perdu : le staff d'unité (ou le superadmin) **retire l'application** depuis la fiche du membre. Les sessions sont fermées et la personne reçoit un e-mail qui dit qui a agi. Si le rôle l'exige, elle est guidée à la connexion suivante. Si elle l'avait choisie elle-même, la connexion renforcée est désactivée et le lien magique revient. La fiche permet aussi **« Réinitialiser le mot de passe »** (envoi du lien). Ces deux actions sont impossibles sur son propre compte. Le compte d'un superadmin ne peut être débloqué que par un autre superadmin, ou par le staff d'unité s'il n'y a qu'un superadmin. |
| **D17** | **Durée des sessions** : application installée (PWA) **90 jours glissants** (prolongés à chaque usage) ; navigateur **30 jours** depuis la connexion, comme aujourd'hui. Même règle en connexion renforcée. |

### Mon compte

| # | Décision |
|---|---|
| **D18** | **Mon compte en six sous-pages**, avec le sélecteur générique (`partials/page_picker`, comme Finances) : Profil (`/account`), Sécurité, Notifications, Signature (si la personne en a une), Carnet d'adresses (staff d'unité et superadmin), Préférences. Les anciennes ancres (`/account#account-passkeys`…) mènent à la bonne sous-page. **Notifications** commence par une carte « Ce que vous recevez » avec un bouton vers `/notifications/preferences` (`bi-sliders`). |
| **D19** | **Sécurité, quatre cartes dans cet ordre** : Connexion renforcée (l'interrupteur seul), Mot de passe, Application d'authentification, Clés numériques (« Recommandé »), puis Déconnecter partout. |

## 2. Constats dans le code (`main` à `89ec2ddd9`)

- **Connexion** : `Core\Http\Controller\AuthController`.
  - `loginWithPassword()` (JSON) appelle `PasswordAuthMethod::attempt()`, puis `admit()`, qui appelle **`AuthSession::login()`** (ligne ~847). C'est le seul point d'ouverture de session : le code TOTP doit s'insérer **avant**.
  - Le lien magique : `requestMagicLink()`, `verifyMagicLink()`, `confirmLink()`, `pollMagicLink()`, et `MagicLinkRepository::collect()`, où une seule requête prend le lien.
  - La clé numérique : `passkeyVerify()`, via `WebAuthnService`.
- **Mot de passe oublié** : `PasswordResetService::requestReset()` et `resetPassword()` ; `PasswordResetController::submit()` redirige vers `/login` sans ouvrir de session.
- **Freinage** : `LoginThrottler` (par adresse et par source, compté avant la comparaison). Les essais de code doivent passer par le même modèle (§ 8 de `SECURITY.md`).
- **Sessions** :
  - `SessionManager::COOKIE_LIFETIME_SECONDS` vaut 30 jours, et `cookieExpiresAt()` part de l'émission ;
  - `SessionRevalidator::hasExpired()` refuse au-delà ;
  - `PurgeSessionFilesHandler` supprime les fichiers de plus de 30 jours.
  - La PWA est reconnue par le cookie `sm_display=standalone` (`public/assets/js/display-mode.js`, `InstalledAppFileInterceptor::COOKIE`, `CookieRegistry`), posé par le navigateur lui-même. Il peut allonger une session déjà détenue, jamais en ouvrir une.
- **Comptes** : `user_accounts` (`schema/core.sql`) porte `password_hash`, `password_changed_at`, `sessions_valid_from` et `is_super_admin`. Les clés sont dans `webauthn_credentials`. Il n'existe rien pour le TOTP.
- **Briques réutilisables** :
  - `EncryptionService`, pour le secret, chiffré avec un contexte dédié ;
  - `RecentAuthentication`, pour une connexion de moins de 10 minutes ;
  - `AccountSecurityAlertService` et `AccountSecurityChange` (ajouter les nouveaux cas) ;
  - `AccountAccessRevoker` et `sessions_valid_from`, pour fermer les sessions ;
  - `ProfileCompletionGate`, le modèle de la session limitée ;
  - `LastLoginMethodCookie`, l'onglet par défaut ;
  - `endroid/qr-code`, déjà dans `composer.json`.
- **Aucune bibliothèque TOTP** n'est installée. RFC 6238, au choix : une petite implémentation dans `core/Security`, testée contre les vecteurs de la RFC, ou une dépendance maintenue. **Choisir et justifier dans la PR.**
- **Mon compte** : `core/View/templates/account/index.html.twig` (une seule page de cartes), `AccountController`. Sous-pages existantes : `/account/devices` et `/account/signature`.
- **Membres** :
  - `/admin/members` (`admin/members/search.html.twig`) et la fiche `/admin/members/{id}` (`show.html.twig`), sans sélecteur de sous-pages ;
  - le staff d'unité n'a aujourd'hui **aucune** action « Réinitialiser le mot de passe » sur la fiche ;
  - un membre peut avoir **plusieurs comptes** (adresse Desk et adresses secondaires). La carte « Connexion » liste donc chaque adresse qui ouvre un compte.
- **Rôles** : `Core\Security\Role` et `RoleResolver`, réévalué à chaque requête par `SessionRevalidator`. L'exigence suit donc le rôle **courant**.

## 3. Spécifications par partie

### A. Mon compte en sous-pages (D18)

- Six sous-pages, via `partials/page_picker`. On y déplace les cartes existantes sans en changer le comportement.
- Les anciennes ancres et liens (`/account#…`, liens des e-mails de sécurité vers « Mon compte ») mènent à la bonne sous-page. Les tests vérifient chaque ancre connue.
- La carte « Ce que vous recevez » de Notifications.

### B. Socle TOTP (D3, D4, D10, D13 étapes 3 à 5)

- **Les données** : une table `account_totp_secrets` (le compte, le secret chiffré, la date d'ajout, la dernière utilisation, la dernière période acceptée). Une seule application par compte ; « Changer de téléphone » la remplace atomiquement après un code juste.
- **La vérification** :
  - SHA-1, 6 chiffres, 30 secondes (compatibilité Google et Microsoft Authenticator), tolérance d'**une** période de chaque côté ;
  - **anti-rejeu** : une période déjà acceptée est refusée ;
  - comparaison en temps constant ;
  - essais comptés **avant** la comparaison, par compte et par source, avec `LoginThrottler` ou son modèle.
- **L'enrôlement** : un secret de 160 bits tiré au hasard, gardé **en session** jusqu'au code juste, puis écrit. Le QR et `otpauth://totp/{issuer}:{email}?secret=…&issuer=…` portent le nom du site (`site_name`). Le secret n'est **jamais** réaffiché une fois enregistré, ni journalisé, ni écrit dans un e-mail.
- **La connexion par mot de passe** : l'état intermédiaire « mot de passe juste, code attendu » est gardé en session pendant **5 minutes**, lié à cette session, sans `AuthSession::login()`. Le code juste appelle `admit()`. Le JSON de `loginWithPassword()` gagne une réponse « code requis », et le JavaScript de la page de connexion fait apparaître le champ (`autocomplete="one-time-code"`, focus).
- **Mon compte › Sécurité** : la carte « Application d'authentification » (Configurer, Changer de téléphone, retrait, ce dernier refusé si D8 ou si la connexion renforcée est active). Toute modification exige `RecentAuthentication`.
- **Sécurité** : nouveaux cas `AccountSecurityChange` (application ajoutée, remplacée, retirée par soi, retirée par le staff), avec e-mail, notification et journal `security`, identifiants seulement.

### C. Connexion renforcée (D2, D6, D8, D9 côté compte, D11, D13 étapes 1 et 2, D14, D19)

- **Les données** : par compte, « activée par la personne » (booléen, date). « Exigée par le rôle » se calcule à partir du rôle courant et du réglage de D. Un seul service répond à « ce compte est-il en connexion renforcée ? ».
- **Mon compte › Sécurité** : les quatre cartes de D19. L'interrupteur lance l'assistant pour les seules pièces manquantes. La désactivation passe par une boîte de confirmation.
- **L'assistant complet** (D13) : l'étape clé numérique (réutilise l'enregistrement WebAuthn de Mon compte, enregistrée tout de suite et indépendante de la suite) et l'étape mot de passe (`PasswordPolicy`, écrit seulement à la fin, avec l'application).
- **La session limitée** (D14) : une barrière après le RBAC, comme `ProfileCompletionGate`. Les routes publiques ne sont jamais interceptées ; la déconnexion marche toujours ; l'ajout de clé est permis.
- **Le lien magique** (D11) : `requestMagicLink()` répond comme aujourd'hui, mais envoie l'e-mail « Votre connexion à 25 SV » (non modifiable) à la place du lien, avec le même plafond d'envois. Aucun lien n'est créé. Un lien créé **avant** l'activation est refusé à la confirmation.
- **Clé numérique** : toujours acceptée seule, même en connexion renforcée.

### D. Réglage du staff d'unité et fiche du membre (D7, D9, D16)

- **La sous-page** `/admin/members/securite` (rôle `admin`) avec la recherche actuelle en premier onglet « Rechercher ». Les cases par rôle, et le **compteur** calculé avant d'enregistrer : comptes concernés, déjà en connexion renforcée, à guider (dont sans mot de passe), et à désactiver si on décoche (D9). Le changement est journalisé `security`.
- **Le décochage** (D9) : il désactive en une transaction chez les comptes visés, puis envoie l'e-mail de sécurité à chacun, par une tâche de fond si le nombre l'exige.
- **La fiche du membre** (`admin/members/show.html.twig`) : **une seule carte ajoutée**, « Connexion », placée **juste après « Données Desk »** (qui liste les adresses) ; le reste de la fiche ne change pas. Une ligne par compte (mot de passe défini ou non, clés, connexion renforcée et sa cause, application), avec « Réinitialiser le mot de passe » et « Retirer l'application d'authentification », chacune derrière une boîte de confirmation. On referme les sessions (`sessions_valid_from`), on envoie l'e-mail à la personne qui nomme l'acteur, et on journalise `security`. Il faut `RecentAuthentication` pour l'acteur, et on refuse sur son propre compte. Le cas superadmin suit D16.

### E. Proposition de clé numérique (D15)

- Un écran intermédiaire après `admit()`, avant la page demandée, dans les conditions de D15. La détection de l'appareil se fait côté client (`PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()`). « Plus tard » et « Ne plus me demander » vont dans un cookie strictement nécessaire, déclaré dans `CookieRegistry`.

### F. Durée des sessions (D17)

- Si le cookie `sm_display=standalone` est présent, la session et son cookie sont prolongés à l'usage jusqu'à **90 jours d'inactivité**, avec un renouvellement au plus une fois par jour. Sinon, on garde 30 jours depuis l'émission.
- `SessionRevalidator`, `SessionManager` et `PurgeSessionFilesHandler` suivent la même règle. `sessions_valid_from` et « Déconnecter partout » restent souverains.
- On documente dans `SECURITY.md` que le cookie est posé par le client et ne fait qu'allonger une session déjà détenue.

## 4. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 1 | **A — Mon compte en sous-pages** | § 3 A. Docs : `ARCHITECTURE.md` (routes de Mon compte), aide. | M | — |
| 1 | **B — Socle TOTP** | § 3 B : données, vérification, enrôlement (étapes 3 à 5 de l'assistant), code après mot de passe, carte de Mon compte, e-mails. Si A n'est pas encore fusionné, la carte s'ajoute à la page actuelle et B rebase sur A dès sa fusion. Docs : `SECURITY.md` (nouveau facteur, anti-rejeu, freinage, chiffrement), `ARCHITECTURE.md`, aide « Application d'authentification ». | L | — |
| 1 | **F — Durée des sessions** | § 3 F. Docs : `SECURITY.md` (§ des cookies de session). | S | — |
| 2 | **C — Connexion renforcée** | § 3 C. Docs : `SECURITY.md` (le lien magique refusé, la session limitée), aide « Connexion renforcée ». | L | A, B |
| 3 | **D — Réglage du staff et fiche du membre** | § 3 D. Docs : aide du staff d'unité (exiger par rôle, débloquer un membre). | M | C |
| 3 | **E — Proposition de clé** | § 3 E. Docs : `SECURITY.md` (cookie), aide. | S | C |
| 4 | **G — Vérification et clôture** | **Le parcours réel**, sur ordinateur et sur téléphone :<br>1. activer pour soi, se connecter par mot de passe + code ;<br>2. demander un lien magique et recevoir l'e-mail explicatif ;<br>3. exiger pour Animateurs, se connecter avec un compte animateur sans mot de passe et suivre l'assistant complet ;<br>4. perdre le téléphone : le staff retire l'application, se reconnecter ;<br>5. décocher le rôle ;<br>6. vérifier les 90 jours dans la PWA.<br>**Puis** : relecture face à la maquette ; ligne de la maquette passée à « livré » dans `maquettes/README.md` ; **commentaire, puis clôture de #2261**. | S | D, E, F |

**Vague 1 : A, B et F en parallèle.** C commence après la fusion de A et B. **Vague 3 : D et E en parallèle.**

## 5. Tests à ajouter (au minimum)

- **TOTP** :
  - les vecteurs de la RFC 6238 ;
  - la tolérance de ±1 période, jamais ±2 ;
  - un code rejoué refusé ;
  - un code faux freiné (verrouillage, et les deux axes) ;
  - un secret jamais en clair en base, dans le journal ni dans une réponse après l'enregistrement ;
  - l'enrôlement interrompu sans effet ;
  - « Changer de téléphone » qui garde l'ancienne application tant que le nouveau code n'est pas juste.
- **Connexion** :
  - un mot de passe faux ne révèle pas le champ du code ;
  - un mot de passe juste plus un code faux n'ouvrent pas de session ;
  - l'état intermédiaire expire après 5 minutes, et n'est pas utilisable depuis une autre session ;
  - une clé numérique entre sans code ;
  - sans application, rien ne change.
- **Lien magique** :
  - en connexion renforcée, la réponse est identique pour tous, l'e-mail explicatif part et aucun lien n'est créé ;
  - un lien antérieur à l'activation est refusé ;
  - sans connexion renforcée, avec application, le lien marche sans code (D4).
- **Rôles** :
  - l'exigence suit le rôle courant ;
  - la session est limitée tant que c'est incomplet (routes publiques, déconnexion, ajout de clé permis ; tout le reste renvoie vers l'assistant) ;
  - décocher désactive chez les seuls visés (D9), et le compteur est juste ;
  - les superadmins sont concernés.
- **Fiche du membre** :
  - droits (staff d'unité et superadmin seulement, jamais sur soi) ;
  - retrait avec sessions fermées, e-mail et journal ;
  - le cas superadmin de D16 ;
  - un membre à plusieurs comptes.
- **Sessions** : PWA prolongée jusqu'à 90 jours, navigateur à 30 jours ; « Déconnecter partout » et un changement de mot de passe gagnent toujours ; purge des fichiers cohérente.
- **Mon compte** : chaque ancienne ancre mène à sa sous-page ; un parent voit quatre sous-pages.

## 6. Hors périmètre

- La notification push comme second facteur, les SMS, les codes de secours.
- Un réglage de connexion renforcée par membre.
- Une durée de session configurable.
- Les clés de sécurité matérielles traitées autrement que comme des clés numériques WebAuthn.
