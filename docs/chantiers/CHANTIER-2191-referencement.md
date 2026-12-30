# Chantier — Référencement : sitemap, descriptions, canoniques, noindex, Schema.org (#2191)

> **Sources**, dans cet ordre en cas de divergence :
> 1. ce document ;
> 2. les décisions D1 à D9 ci-dessous, prises par le mainteneur le 28/12/2026 ;
> 3. le ticket #2191, dont le périmètre et les critères d'acceptation restent la référence pour tout ce que ce document ne tranche pas.

## 0. Comment travailler

- **Avant de commencer**, lire :
  - `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md`, `design.md`, `docs/quality-pipeline.md` ;
  - la skill `security-checklist`, parce que des routes publiques sont ajoutées ou modifiées ;
  - le ticket #2191 en entier.
- **Le lot 0 est l'analyse demandée au § 1 du ticket**, publiée en commentaire de #2191. Ensuite, **enchaîner les lots sans poser de question**. On ne s'arrête que pour un arbitrage que D1 à D9 ne couvrent pas, ou pour une contradiction avec l'architecture.
- **Paralléliser** ce que le § 3 désigne comme parallèle : un agent et une branche par lot. Si deux lots touchent le même fichier, le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - `Refs #2191` dans le texte ; seule la dernière porte `Corrige #2191` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Cette roadmap** entre dans le dépôt (`docs/chantiers/CHANTIER-2191-referencement.md`) **avec la PR du lot A**. Il n'y a pas de PR dédiée.
- **Avant chaque commit** :
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` dans le même changement.
- **Code en anglais, interface en français.** Données de test fictives seulement.
- **Une vulnérabilité découverte en chemin** se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **À la fin du dernier lot** : commenter #2191 avec la liste des PR, puis **clôturer #2191**.

## 1. Décisions du mainteneur (28/12/2026)

| # | Décision |
|---|---|
| **D1** | **Le sitemap contient** : l'accueil, les pages libres publiques (`TextPage`), `/news` et chaque actualité **effectivement indexable** (`Article::isEffectivelyIndexed()` et en ligne), `/locations` et chaque bien proposé publiquement (`/locations/{slug}`), la page d'information `/inscriptions`, et la page `/calendar`. **Pas** `/documents`, ni aucun document. **Jamais** une route à jeton, un flux `.ics`, une page de suivi, de paiement, de formulaire ou d'action, ni une variante à paramètres. |
| **D2** | **Un seul contrat de contribution**, sur le modèle de la clé `offline` du manifeste : une clé sœur (par exemple `seo`) déclare une classe fournisseur qui implémente une interface du cœur. Chaque fournisseur renvoie ses entrées indexables : chemin, `lastmod` s'il est fiable, titre, description, et JSON-LD éventuel. **Le même fournisseur** décide pour le sitemap, la balise `robots` et les métadonnées de ses pages : une seule règle d'éligibilité par contenu. Le cœur contribue l'accueil et les pages libres. Il ne lit jamais les dépôts d'un module. Un module désactivé ne contribue rien. |
| **D3** | **Adresse absolue** : à partir du réglage `base_url`, jamais de l'en-tête `Host`. Sans `base_url`, il n'y a pas de sitemap (404), ni de ligne `Sitemap:`, ni d'URL canonique. Santé le signale. |
| **D4** | **La description de l'accueil** : un **réglage facultatif** « Description pour les moteurs de recherche » (160 caractères au plus) dans les réglages d'identité de l'unité. S'il est vide, une phrase construite avec les seules informations publiques déjà configurées (nom de l'unité, fédération, localité). Aucune donnée privée, rien d'inventé. |
| **D5** | **Les pages libres et les biens en location** : un **extrait automatique** (début du texte, nettoyé du HTML, coupé à 160 caractères au mot). Aucun nouveau champ. **Les actualités** gardent leur résumé et leurs métadonnées de partage existantes, sans balise en double. Les règles d'indexation des actualités ne changent pas (D8). |
| **D6** | **Schema.org en JSON-LD** : **l'organisation** sur l'accueil (nom, logo, adresse et contact **publics et déjà affichés** ; un champ inconnu n'est pas émis) et **l'article** sur chaque actualité indexable (titre, date de publication et de modification, image si elle existe). **Pas d'événements** dans ce chantier. Les structures sont validées par des tests. Aucune promesse d'affichage enrichi. |
| **D7** | **robots.txt** : le fichier généré ajoute `Sitemap: <base_url>/sitemap.xml` et garde toutes ses exclusions. **Un robots.txt personnalisé n'est jamais modifié** : l'aide explique la ligne à ajouter, et **Santé affiche une ligne d'information** quand elle manque. |
| **D8** | **Rien ne change dans les règles d'indexation des actualités** : indexation explicitement autorisée, valeur par défaut désactivée, échéance préremplie, aucune ancienne actualité activée. |
| **D9** | **`noindex` systématique sur les routes à jeton ou de lien privé**, en balise HTML pour une page et en `X-Robots-Tag` pour un autre format, **sans rien changer à leur contrôle d'accès**. Le robots.txt ne doit pas en interdire la lecture au point d'empêcher un moteur de voir ce `noindex`. Aucun passe-droit par User-Agent, ni dans le pare-feu ni ailleurs. |

## 2. Repères vérifiés dans le code (`main` à `d34cd1ab4`)

- **Les routes à jeton** relevées sans `noindex` à ce jour, à confirmer par l'audit du lot 0 :
  - `/inscriptions/suivi/…`, `/finance/paiement/…` ;
  - `/news/{id}/form/responses/…/edit`, `/news/qr/…` ;
  - `/r/{token}` et ses sous-routes ;
  - `/calendar/feed/…ics`, `/s/{code}`, `/mass-mail/unsubscribe/…` ;
  - une partie de `/locations/suivi/…`.
- **Elles portent déjà `noindex`** : les fichiers (#516), `/document/{token}`, les pages et cartes de partage, le QR des créances, le layout du pare-feu, et certaines réponses des locations.
- **`head_meta`** existe dans `core/View/templates/base.html.twig` ; il n'y a aucune description, URL canonique ni JSON-LD générique.
- **`RobotsController`** génère robots.txt et n'a pas de ligne `Sitemap:`.

## 3. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 0 | **0 — Analyse** | L'analyse du § 1 du ticket : la cartographie des routes anonymes et de leur indexation réelle (HTML, en-têtes, robots.txt), l'architecture de D2, la politique de cache, les risques et le plan de tests. Elle est publiée en commentaire de #2191. On ne s'arrête que si elle révèle un arbitrage non couvert. | M | — |
| 1 | **A — Contrat et sitemap** | **L'interface et la clé de manifeste** (D2), avec leur validation au chargement (classe inexistante, mauvaise interface). **`/sitemap.xml`** : du XML valide, un échappement correct, le bon type de contenu, des URL absolues et uniques (D3), un `lastmod` seulement s'il est fiable, partitionné seulement au-delà de 50 000 URL. **Il est calculé à la demande**, ce qui respecte une échéance d'indexation sans intervention, avec un cache HTTP court (`Last-Modified` ou `ETag`, quelques minutes) et aucune variation selon l'utilisateur connecté : un administrateur obtient le même document qu'un visiteur. **Les fournisseurs** : le cœur (accueil, pages libres publiques), `news`, `rental`, `registration`, `calendar`. **La ligne `Sitemap:`** dans le robots.txt généré (D7). **Docs** : `ARCHITECTURE.md` (le contrat), et la contribution d'un module dans `docs/module-development.md`. Cette roadmap entre dans le dépôt avec ce lot. | L | 0 |
| 1 | **B — `noindex` des routes privées** | D9 : l'audit de toutes les routes `public` et une directive pour chaque route à jeton ou de lien privé. **Un test d'architecture** parcourt les routes déclarées : toute route publique dont le chemin contient un paramètre de jeton doit répondre avec `noindex`. Aucun contrôle d'accès touché. | M | 0 |
| 2 | **C — Titres, descriptions et canoniques** | Le socle de `head_meta` rend `<meta name="description">` et `<link rel="canonical">` à partir de ce que fournit la page, avec les mêmes URL que le sitemap. **Le réglage de description de l'accueil** et son repli (D4). **Les extraits automatiques** des pages libres et des biens (D5). **Les actualités** gardent leur résumé et leurs métadonnées de partage, sans doublon. Une page non indexable n'a ni canonique ni description promue. | M | A |
| 2 | **D — Schema.org** | Le JSON-LD de l'organisation sur l'accueil et de l'article sur les actualités indexables (D6), rendu par le même socle, et validé par des tests de structure. | S à M | A |
| 3 | **E — Santé, aide et clôture** | **Santé** : une ligne d'information pour `base_url` absent (D3) et pour un robots.txt personnalisé sans ligne `Sitemap:` (D7). **L'aide de l'administrateur** : vérifier le sitemap, le soumettre à Google Search Console et à Bing Webmaster Tools, lire les résultats, gérer l'indexation des actualités, et le cas d'un robots.txt personnalisé ; ce que le sitemap garantit et ne garantit pas. Une vérification complète des critères d'acceptation du ticket. **Commentaire, puis clôture de #2191.** | S | B, C, D |

**Vague 1 : A et B en parallèle.** **Vague 2 : C et D en parallèle**, après A. E clôt.

## 4. Tests à ajouter (au minimum)

La liste complète est dans le § 3 du ticket. À ne pas oublier :

- **Éligibilité des actualités** :
  - une actualité publiée et autorisée apparaît ;
  - une actualité non autorisée, future, expirée, masquée ou supprimée n'apparaît pas ;
  - le passage de l'échéance la retire sans intervention.
- **Modules** : un module désactivé ne contribue plus ; un bien retiré de la location disparaît.
- **Contenu du sitemap** :
  - aucune route à jeton, aucun paramètre, aucun doublon ;
  - le même document pour un visiteur et pour un administrateur connecté ;
  - `base_url` respecté, et l'en-tête `Host` ignoré ;
  - l'échappement XML d'un titre ou d'un chemin.
- **Routes privées** : le test d'architecture D9 et l'en-tête `X-Robots-Tag` sur les formats non HTML.
- **Métadonnées** :
  - les descriptions : le réglage, le repli et l'extrait coupé au mot ;
  - une seule URL canonique par page ;
  - aucune régression des métadonnées de partage des actualités.
- **JSON-LD** : valide, sans champ vide ni privé.
- **robots.txt** : généré avec la ligne `Sitemap:` ; un fichier personnalisé n'est pas touché ; la ligne d'information de Santé.

## 5. Hors périmètre

- Les événements dans le sitemap et en JSON-LD, et les documents.
- La connexion à Google Search Console ou à Bing (aucune clé, aucun appel).
- Une interface d'administration SEO, des champs de description par page libre ou par bien, et la génération par IA.
