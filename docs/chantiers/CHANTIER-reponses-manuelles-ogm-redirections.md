# Chantier — Réponses manuelles, unicité des OGM et redirections d'URL (#2201)

> **Sources**, dans cet ordre en cas de divergence :
> 1. ce document ;
> 2. la maquette [`maquettes/reponses-manuelles-redirections.html`](maquettes/reponses-manuelles-redirections.html), à ouvrir depuis une copie du dépôt (elle charge le Bootstrap du site), qui fait foi pour les écrans, les libellés et les états ;
> 3. le ticket #2201.
>
> Ce chantier remplace le ticket #2200, supprimé. Ses exigences sont reprises ici, avec les décisions prises par le mainteneur le 28/12/2026.

## 0. Comment travailler

- **Avant de commencer**, lire :
  - `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md`, `design.md`, `docs/quality-pipeline.md` ;
  - la skill `security-checklist` : ce chantier touche le routeur, `FrontController`, de nouvelles routes et des écritures financières ;
  - ce document en entier.
- **Relire le code de façon critique** avant chaque lot, et revérifier les constats du § 2 sur `main`.
- **Enchaîner les lots sans poser de question.** On ne s'arrête que pour un changement de design par rapport à la maquette, ou pour un manque de clarté fonctionnelle. Une décision technique ordinaire se prend et se note dans la PR.
- **Paralléliser** ce que le § 4 désigne comme parallèle : un agent et une branche par lot. Si deux lots touchent le même fichier, le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - `Refs #2201` dans le texte ; seule la dernière porte `Corrige #2201` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Avant chaque commit** :
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` dans le même changement.
- **Code en anglais, interface en français.** Données de test fictives seulement : de fausses OGM, de faux virements, de faux domaines.
- **Une vulnérabilité découverte en chemin** se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **À la fin du dernier lot** : commenter #2201 avec la liste des PR, puis **clôturer #2201**.

## 1. Décisions du mainteneur (28/12/2026)

### Ajout manuel d'une réponse (Actualités)

| # | Décision |
|---|---|
| **D1** | **Superadmin exclusivement.** Le bouton « Ajouter une réponse » de la page des réponses est invisible pour tout autre rôle, y compris le chef d'unité, le responsable du formulaire et le trésorier. Toutes les routes du parcours (enregistrement, vérification de l'OGM, rapprochement) refusent côté serveur un autre rôle. Ce mode n'est jamais accessible par un paramètre de la soumission publique, dont le parcours ne change pas. |
| **D2** | **L'état du formulaire** : l'ajout est possible sur un formulaire **fermé ou dont la date limite est passée** (rattrapage). Il est **jamais** possible sur un formulaire importé de l'ancien site (`ArticleService::IMPORTED_FORM_MESSAGE`). **La capacité reste contrôlée**, sous le même verrou que le parcours public. Les autres règles (validation des champs, calcul du prix, chiffrement, droits) sont celles du parcours public. |
| **D3** | **Le répondant**. Pour un formulaire **public**, le superadmin saisit les coordonnées comme le ferait la famille, sans compte. Pour un formulaire **identifié**, il choisit le compte du répondant par une recherche, et la règle « une seule réponse par compte ou par membre » (`hasAlreadyResponded()`) s'applique à ce compte. |
| **D4** | **L'e-mail de confirmation** : la case « Envoyer un e-mail de confirmation au répondant » est **décochée par défaut**. Cochée, c'est le mécanisme normal de confirmation, avec les bonnes informations de paiement. Décochée, rien ne part. **Un billet** (billetterie) est **toujours émis** : il est valable à l'entrée et visible dans la gestion, et il ne part que si la case est cochée. Pas de doublon d'e-mail après une erreur ou un nouvel essai. |
| **D5** | **La réponse ajoutée compte partout** comme une autre : listes, exports, compteurs, capacité. La gestion la marque d'un badge « Ajoutée à la main ». |
| **D6** | **L'OGM d'un formulaire payant** : deux modes, « Générer une communication structurée » ou « Utiliser une communication déjà donnée à la famille ». Il n'y a pas de bloc paiement si aucune créance n'est nécessaire.<br>**Une OGM imposée** est contrôlée au modulo 97, normalisée par le service générique, stockée comme chaîne avec ses 12 chiffres intacts (zéros initiaux compris) et transmise telle quelle à l'API de Finances.<br>**Elle est refusée**, avec un message explicite et la saisie conservée, si elle est invalide ou déjà attribuée par ce site, même à une créance supprimée. Une OGM vue seulement en banque reste utilisable.<br>Il n'y a jamais d'OGM de remplacement fabriquée en silence. La vérification se fait par un bouton « Vérifier » et à la sortie du champ. |
| **D7** | **Le rapprochement historique.** Dès la vérification, on cherche les mouvements portant cette OGM dans **tout l'historique bancaire importé**, sans limite d'ancienneté, et on les montre : date, montant, compte, état d'imputation.<br>**Les crédits rattachables** sont cochables. **Ne sont pas rattachables** : un crédit sur un autre compte (« Mauvais compte »), un débit, un crédit déjà entièrement imputé ailleurs, ou un crédit déclaré « pas un paiement ».<br>**À l'enregistrement**, la réponse, la créance avec cette OGM et les rattachements cochés s'écrivent **ensemble ou pas du tout**, avec tout revalidé côté serveur. Si les données ont changé depuis la vérification, la fenêtre reste ouverte avec un message.<br>**Les rattachements passent par le rattachement explicite existant** (`ReceivableAllocationService::allocate()`), avec ses verrous et ses refus. **La limite automatique de #2019 ne change pas.** Paiements partiels, compléments et trop-perçus suivent les règles normales. Pas de mouvement fictif. |

### Unicité des OGM (Finances)

| # | Décision |
|---|---|
| **D8** | **Une OGM appartient au plus à une créance pendant toute la vie de l'installation**, quels que soient le module, le compte, l'exercice et l'état (payée, abandonnée, annulée, supprimée). Plusieurs versements sur une même créance restent possibles. |

| Situation | OGM générée par le site | OGM imposée |
|---|---|---|
| Déjà attribuée à une créance existante | Interdite | Interdite pour toute autre créance |
| Déjà attribuée à une créance supprimée | Interdite | Interdite |
| Présente dans l'historique bancaire importé, jamais attribuée | Interdite | Autorisée, avec le rapprochement de D7 |
| Valide et libre | Autorisée | Autorisée |

| # | Décision |
|---|---|
| **D9** | **Un registre permanent minimal** des seules OGM déjà attribuées, qui survit à la suppression de la créance. Il ne contient ni nom, ni coordonnées, ni montant, ni détail. Pas d'exception pour les créances de test. Une **contrainte d'unicité en base** et une écriture atomique s'appliquent à tous les créateurs de créances (Actualités, Locations, campagnes de Finances), et pas seulement à Actualités. Le générateur réessaie de façon sûre en cas de collision concurrente. **Le registre survit à une restauration de sauvegarde** : une réservation faite après la sauvegarde n'est pas perdue en la restaurant. Elle est conservée et fusionnée, sur le modèle de ce que `core/Maintenance/Restore/RestoreStateSnapshot.php` garde déjà lors d'une restauration (`RestoreBackupHandler`). |
| **D10** | **Un index des OGM vues en banque**, tous comptes, exercices et sens confondus (champ dédié comme texte libre), par **index aveugle**. Il n'y a ni libellé en clair, ni seconde interprétation des OGM (`StructuredCommunicationService::extract()` reste la seule), ni déchiffrement de tout l'historique à chaque génération. Il est rempli une fois à la mise à jour, par une tâche de fond par lots, puis tenu à jour à chaque import, réimport, modification, suppression ou purge de mouvement, et après une restauration de sauvegarde. |

### Redirections d'URL (cœur)

| # | Décision |
|---|---|
| **D11** | **Configuration → Redirections d'URL**, réservée au superadmin (écran et actions).<br>**Même domaine seulement** : celui de `base_url`, affiché en préfixe non modifiable. Une URL complète collée n'est acceptée que de la même origine.<br>**Correspondance exacte du chemin**, normalisé comme par le routeur, sans joker ni regex. Les paramètres configurés doivent être présents et égaux, dans n'importe quel ordre. **Tous les autres sont ignorés et jamais transmis** : le `xsrf_token` des anciens liens disparaît.<br>**Refus** : paramètres multiples ou ambigus, et deux règles qui pourraient répondre au même appel.<br>**Exemples** : une règle `/v4/nouvelles.php?uuid=A` et une règle `?uuid=B` coexistent, mais une règle sur le chemin nu est refusée à côté d'elles. Boucles, chaînes, destinations invalides et destinations à jeton sont refusées. **GET et HEAD seulement**, réponse **302**, sans cache durable.<br>**Un compteur d'utilisation** par règle (nombre et date de la dernière), sans adresse ni donnée sur le visiteur. |
| **D12** | **Une page du site l'emporte toujours**, par deux barrières obligatoires.<br>**(1) À la configuration** : refus de tout chemin réservé, même avec des paramètres. C'est le cas des routes de tous les modules, **activés ou non** (lues dans les manifestes), des chemins dynamiques même pour un identifiant inexistant, des pages libres, des fichiers et répertoires physiques de `public/`, des espaces techniques (API, assets, `/s/` des liens courts…), **quelle que soit la méthode**.<br>**(2) À l'exécution** : la redirection n'est consultée qu'en **dernier recours**, quand aucune route ne reconnaît le chemin, quelle que soit sa méthode. Une 404, une 403 ou une demande de connexion rendue par un contrôleur n'est jamais transformée en redirection. Une règle recouverte plus tard par une page passe « Conflit » sans rien bloquer. Une règle insérée directement en base ne peut pas non plus masquer une route.<br>**Le pare-feu, la maintenance et le contrôle d'accès de la destination restent applicables.** |
| **D13** | **Pare-feu : rien ne change.** Aucune exemption pour les sources de redirection. |

## 2. Constats dans le code (`main` à `e07bc23ca`)

- **L'ancien lien atteint ScoutMagic.** Le mainteneur l'a vérifié le 28/12/2026 : `https://www.25sv.be/v4/nouvelles.php?uuid=…&xsrf_token=…` renvoie la page 404 de ScoutMagic, et `www.` mène à `25sv.be`. `public/.htaccess` réécrit vers `index.php` tout fichier absent, et `/v4/nouvelles.php` n'est occupé par aucune route. La règle stricte de D12 l'accepte donc.
- **Les OGM** :
  - `StructuredCommunicationService::generate()` tire une base aléatoire et ne vérifie que `ExpectedReceivableRepository::communicationExists()`, c'est-à-dire les créances existantes ;
  - `ExpectedReceivableService::createReceivable()` valide l'OGM sans contrôler son unicité ;
  - `finance_expected_receivables` n'a qu'un index ordinaire, `idx_fer_communication` ;
  - `deleteBySource()` supprime physiquement ;
  - les trois créateurs de créances sont `Modules\News\Service\ResponseService::openReceivable()`, `Modules\Rental\Service\RentalPaymentService` et `Modules\Finance\Service\CampaignService`.
- **Les mouvements** : `finance_transactions.structured_communication` et `label` sont **chiffrés**, sans index aveugle, d'où D10.
- **Le parcours public** (`ResponseService::submit()`) refuse dans l'ordre : formulaire importé, formulaire fermé (`isOpen()`), connexion manquante pour un formulaire identifié, réponse déjà donnée, capacité dépassée sous verrou. Le billet est émis après la validation (`TicketService::issueFor()`), et l'e-mail part de `sendConfirmationEmail()`.
- **Le rattachement explicite** : `ReceivableAllocationService::allocate()` (verrous, même compte, refus des débits et des dépassements) et `paymentCandidatesFor()`.
- **Le routeur** : `Router::resolve()` compare d'abord la **méthode**, puis `matchPath()`. Il n'existe pas de « chemin réservé, quelle que soit la méthode », et les routes des modules désactivés ne sont pas enregistrées. Il faut **ajouter** ces deux capacités au cœur, en réutilisant `matchPath()` plutôt qu'en reproduisant ses règles. `FrontController::renderNotFound()` est le point où, faute de route, la redirection est consultée. Pages libres : `core/Page/TextPageRouteRegistrar.php`. Liens courts : `core/Url/ShortUrlService.php`.

## 3. Spécifications par partie

### A. Unicité des OGM (Finances)

- **Le registre (D9)** : une table des OGM attribuées (la forme normalisée seulement, et la date de première attribution), avec une clé unique. Chaque création de créance y réserve son OGM **dans la même transaction** que l'insertion de la créance. Une suppression de créance ne la libère jamais.
- **La contrainte** : passer `idx_fer_communication` en `UNIQUE` sur les créances, ou n'imposer l'unicité que par le registre, si un même code doit pouvoir rester sur une créance supprimée puis recréée par une restauration. Choisir, justifier dans la PR, et tester la concurrence avec deux créations simultanées.
- **Le générateur** : il refuse une OGM du registre **ou** de l'index bancaire (D10), et réessaie, avec un nombre d'essais borné. **Aucune fenêtre** ne doit laisser deux créations prendre le même code.
- **Les installations existantes** : la migration contrôle les doublons **avant** d'ajouter la contrainte. Elle remplit le registre à partir des créances existantes et lance le remplissage de l'index bancaire.
  - S'il y a des doublons, rien n'est renuméroté en silence : la contrainte attend, Santé ou le journal signale le conflit, et la documentation décrit la résolution.
  - Limite documentée : les OGM de créances supprimées **avant** cette version, et absentes de toute donnée, ne peuvent pas être connues.
- **L'API** : `ExpectedReceivableInterface::createReceivable()` refuse une OGM déjà réservée par une `FinanceException` claire. Ajouter ce qu'il faut pour « vérifier une OGM imposée » (valide, libre, présente en banque) et « lister les mouvements qui la portent », par l'API publique du module, jamais par ses dépôts.

### B. Redirections d'URL (cœur)

- **Les données** : une table des règles (chemin normalisé, paramètres requis triés, destination, active, compteur, dernière utilisation, dates). Le chevauchement de D11 est contrôlé à l'écriture.
- **L'écran** : selon la maquette. Les actions sont des icônes avec infobulle et libellé accessible (modifier, activer ou désactiver, supprimer). L'état « Conflit » se calcule à l'affichage, contre les routes réelles.
- **À l'exécution** : dans `FrontController`, seulement quand le routeur n'a trouvé **aucune** route pour ce chemin, toutes méthodes confondues. On fait une lecture indexée, puis une réponse 302 vers `base_url` + la destination. Le compteur est mis à jour sans bloquer la réponse.
- **Le chemin réservé** : un service du cœur répond « ce chemin est-il occupé ? » à partir de toutes les routes (modules désactivés compris, lus dans les manifestes), des pages libres, des fichiers de `public/` et des préfixes techniques. Il est utilisé par l'écran (refus) **et** à l'exécution (garde).

### C. Ajout manuel d'une réponse (Actualités)

- **L'écran** : selon la maquette, avec D1 à D7.
- **Le service** : une méthode distincte de `submit()`, par exemple `addManually()`, qui partage ses contrôles et son verrou sans les assouplir, sauf `isOpen()` (D2). Elle prend la date d'encodage et l'auteur (le superadmin, journalisé).
- **La créance** : une variante de `openReceivable()` avec OGM imposée. Les rattachements de D7 se font dans la même transaction, par l'API de Finances.
- **Le choix du superadmin est respecté**, y compris par le rapprochement automatique. `createReceivable()` lance déjà le rapprochement automatique avant de rendre la main (`ExpectedReceivableService`, `ReceivableAllocationService`). Un crédit récent portant l'OGM, dans la fenêtre de #2019, serait donc imputé même décoché. Un candidat **décoché** reçoit, dans la même transaction, l'enregistrement existant « ce mouvement ne paie rien pour cette créance » (`allocate()` avec un montant de 0), que le passage automatique respecte. Les **paiements futurs** portant l'OGM restent rapprochés automatiquement comme aujourd'hui.
- **La protection contre le double clic** : un jeton à usage unique pour la fenêtre, et une contrainte côté serveur.

## 4. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 1 | **A — Unicité des OGM** | § 3 A : le registre, la contrainte, l'index aveugle bancaire et son remplissage par une tâche de fond, le générateur, la migration des installations existantes, les ajouts à l'API. Docs : `ARCHITECTURE.md` (invariant), `SECURITY.md` (index aveugle), `modules/finance/PRIVACY.md` (le registre ne contient aucune donnée personnelle), et l'aide de Finances. | L | — |
| 1 | **B — Redirections d'URL** | § 3 B : le service de chemin réservé, l'écran de Configuration, l'exécution en dernier recours, le compteur. Docs : `ARCHITECTURE.md`, `SECURITY.md` (pas de redirection ouverte, priorité des routes), et l'aide du superadmin. | L | — |
| 2 | **C — Ajout manuel d'une réponse** | § 3 C : le bouton, la fenêtre, la vérification de l'OGM et le rapprochement, l'enregistrement atomique, l'e-mail et le billet, le badge « Ajoutée à la main ». Docs : l'aide des Actualités et de Finances (encodage manuel, OGM imposée, rapprochement des anciens paiements). | L | A |
| 3 | **D — Vérification et clôture** | **Le parcours réel** :<br>1. recréer un formulaire ;<br>2. ajouter une réponse avec une ancienne OGM et des virements de 2024 ;<br>3. vérifier qu'un nouveau virement avec la même OGM est rapproché automatiquement ;<br>4. créer une redirection de `/v4/nouvelles.php?uuid=…` vers l'actualité, et l'essayer avec `xsrf_token` et `utm_source` en plus.<br>**Puis** : relecture face à la maquette, sur ordinateur et sur téléphone ; ligne de la maquette passée à « livré » ; **commentaire, puis clôture de #2201**. | S | B, C |

**Vague 1 : A et B en parallèle.** C commence après la fusion de A.

## 5. Tests à ajouter (au minimum)

- **Droits** : un non-superadmin ne voit pas le bouton et reçoit un refus sur chaque route (ajout, vérification, rapprochement, redirections). Le parcours public reste inchangé.
- **Ajout manuel** :
  - un formulaire fermé est accepté, un formulaire importé refusé ;
  - la capacité est atteinte, le formulaire identifié a déjà été rempli par ce compte ;
  - le prix est calculé ;
  - avec e-mail coché, décoché, et un nouvel essai après une erreur (pas de doublon) ;
  - un billet émis mais pas envoyé ;
  - un double clic ;
  - la réponse apparaît dans les listes et les exports.
- **OGM** :
  - les variantes de saisie (séparateurs, zéros initiaux, modulo 97) ;
  - invalide ; déjà attribuée, même à une créance supprimée ou abandonnée ;
  - deux créations simultanées ;
  - une collision entre modules, comptes et années ;
  - le générateur qui évite une OGM vue en banque (crédit **et** débit, autre compte, OGM extraite du texte libre) ;
  - l'index après un réimport, une suppression ou une purge ;
  - la migration avec des doublons préexistants ;
  - une OGM réservée après une sauvegarde reste réservée après la restauration de cette sauvegarde.
- **Rapprochement** :
  - un virement de 2024 pour une créance de 2026, rattaché ;
  - un virement partiel, plusieurs crédits, aucun paiement, un trop-perçu, un mauvais compte, un débit, un crédit déjà imputé ou déclaré « pas un paiement » ;
  - un changement entre la vérification et l'enregistrement ;
  - un crédit récent décoché, jamais imputé par le passage automatique ;
  - un paiement ultérieur rapproché automatiquement ;
  - #2019 inchangé.
- **Redirections** :
  - paramètres requis plus paramètres supplémentaires ignorés et non transmis ;
  - aucun paramètre configuré ;
  - un paramètre manquant, différent ou répété ;
  - un chevauchement refusé ;
  - un chemin réservé (statique, dynamique avec un identifiant inexistant, module désactivé, page libre, fichier physique, `/api/`, `/s/`) refusé ;
  - une autre origine refusée ; une boucle ou une chaîne refusée ;
  - une règle insérée en base sur une route existante, sans effet ;
  - une 404 de contrôleur jamais redirigée ;
  - un POST jamais redirigé ;
  - le passage en « Conflit » après l'activation d'un module.

## 6. Hors périmètre

- Un outil de migration, un import Excel, la réouverture des formulaires importés de l'ancien site.
- La modification de la limite automatique de #2019.
- Les exemptions du pare-feu.
- Les redirections vers un autre domaine, et les jokers ou expressions régulières.

**Tickets à garder en tête, sans élargir leur périmètre** : #2191 (URL canoniques, robots.txt, sitemap), #2150 (suppression et réimport de mouvements), #2185 (Mauvais compte), #2197 (import BNP), #737 (tests de Finances).
