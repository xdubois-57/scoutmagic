# Chantier — Pare-feu applicatif (#2108)

> **Sources**, dans cet ordre en cas de divergence :
> 1. ce document ;
> 2. le ticket #2108 (décisions D1 à D7 du mainteneur, détection, écrans, vie privée, tests) ;
> 3. la maquette [`maquettes/pare-feu-applicatif.html`](maquettes/pare-feu-applicatif.html), à ouvrir depuis une copie du dépôt (elle charge le Bootstrap du site). Elle fait foi pour les écrans, les libellés et les états.
>
> `#2108` est le numéro du ticket créé à l'étape 0 du prompt : remplacez-le partout dans ce fichier avant le premier commit.

## 0. Comment travailler

- **Avant de commencer**, lire :
  - `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md`, `design.md` ;
  - la skill `security-checklist` : ce chantier touche `FrontController`, `core/Security`, deux appels sortants, le planificateur et une page publique ;
  - `docs/quality-pipeline.md` ;
  - le ticket #2108 en entier.
- **Enchaîner les lots sans poser de question.** On ne s'arrête que pour un changement de design par rapport à la maquette, ou pour un manque de clarté fonctionnelle. Une décision technique ordinaire se prend et se note dans la PR.
- **Paralléliser** ce que le § 2 désigne comme parallèle : un agent et une branche par lot, lancés ensemble. Si deux lots touchent le même fichier, le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - `Refs #2108` dans le texte ; seule la PR du dernier lot porte `Corrige #2108` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Cette roadmap et la maquette** entrent dans le dépôt **avec la PR du lot 1**. Il n'y a pas de PR dédiée à ces fichiers.
- **Avant chaque commit** :
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` (ou la configuration Vitest) dans le même changement ;
  - jamais de constat masqué dans une ligne de référence (« baseline »).
- **Code en anglais, interface en français.**
- **Données de test fictives seulement** : des adresses IP de documentation (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`), jamais une vraie clé ni de vrais identifiants.
- **Une vulnérabilité découverte en chemin** se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **À la fin du dernier lot** : commenter #2108 avec la liste des PR et ce qui reste éventuellement ouvert, puis **clôturer #2108**.

## 1. Principes qui ne se négocient pas

- **Une requête avec session n'est jamais examinée.** Les routes de machine à machine et l'adresse du serveur ne sont jamais freinées (D6). Un test le vérifie, route par route, à partir de la liste des routes déclarées, pour qu'une route ajoutée plus tard ne puisse pas être oubliée.
- **Le garde est bon marché.** Il ne fait qu'une lecture indexée par requête sans session, et aucun appel réseau ni écriture sur une requête ordinaire. Le second avis n'est demandé que pour une requête déjà suspecte.
- **Jamais de blocage sur une panne.** Si le stockage, la liste CrowdSec, le service de réputation ou la preuve de travail sont en erreur, on laisse passer et on journalise.
- **L'adresse IP n'est stockée qu'en index aveugle** (`RateLimitAddress::key()`, IPv6 par /64). Aucun paramètre de la requête n'est journalisé, seulement le nom de la règle. Il y a au plus un événement par source et par heure.
- **Le mode par défaut est Observation**, aussi sur une installation existante qui reçoit la mise à jour : rien n'est bloqué tant que le superadmin ne passe pas en Actif.

## 2. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 1 | **1 — Garde, paliers et vérification** | **Fichiers du chantier** : ajouter cette roadmap dans `docs/chantiers/CHANTIER-pare-feu-applicatif.md`, la maquette dans `docs/chantiers/maquettes/pare-feu-applicatif.html` et sa ligne dans `docs/chantiers/maquettes/README.md`, dans la même PR. **Schéma** : la table des sources (index aveugle, palier, échéance, récidives sur 30 jours, raison) et la table des énigmes déjà utilisées. **Garde** placé très tôt dans `FrontController`, avant la session et le routage, avec les exemptions D1 et D6, la liste blanche lue en réglage, et les trois modes de D2 (Observation par défaut). **Détecteurs** : chemins de sonde (liste dans le code, un test vérifie qu'aucune route déclarée n'y figure), signatures à haute confiance avec score et champs exclus, rafales de 404 et de refus CSRF. **Paliers** de D3, et la levée d'un palier (service seulement, sans écran). **Page « Vérification rapide »** avec la preuve de travail de D7 et les barrières de `HumanCheck`, conforme à la CSP ; **page « Accès momentanément suspendu »** en 403. Aucune des deux n'affiche d'adresse e-mail. **Journal** `waf_*` au niveau `security`. **Tâche planifiée** de purge des lignes échues et des énigmes expirées. **Preuve de travail** : soit une petite implémentation maison compatible avec le protocole ALTCHA (HMAC, SHA-256, worker), soit la bibliothèque ALTCHA si elle se justifie selon les règles de dépendances d'`AGENTS.md` et d'`ARCHITECTURE.md`. Choisir, et le justifier dans la PR. **Docs** : `SECURITY.md` (garde, exemptions, limites, ce qu'il ne protège pas) et `ARCHITECTURE.md`. | L | — |
| 2 | **2 — Écrans du superadmin** | **Page Configuration › Maintenance › Pare-feu**, juste après « Santé de l'hébergement », réservée au superadmin, selon la maquette : mode, chiffres des 7 derniers jours, sources freinées (adresse lue dans le journal, raison, palier, échéance, levée par l'icône `bi-unlock` sans texte), liste « Jamais freinées » (entrées fixes, puis adresses et blocs avec une note ; validation des CIDR IPv4 et IPv6). La carte « Second avis » n'est pas dans ce lot. **Ligne « Pare-feu » dans Santé de l'hébergement** : une ligne d'information, jamais rouge, et aucune notification. Les routes POST sont protégées par CSRF et le rôle superadmin, avec des tests d'accès. **Aide du superadmin** : modes, passage en Actif, levée d'un blocage, liste blanche, et la recommandation d'un service placé devant le site. **Ajouts demandés dans la relecture de sécurité** : un compteur du jour des requêtes suspectes écartées parce qu'elles se disent venues d'un autre site ; l'avertissement, avant le passage en Actif et dans l'aide, qu'un superadmin peut voir sa propre connexion suspendue, et comment s'en sortir ; un repère sur une source freinée qui a aussi servi à une connexion au site ; le libellé « Requêtes suspectes repérées » dans les deux modes. | M | 1 |
| 2 | **3 — Second avis** | **Liste CrowdSec** (D4 a) : identifiants d'intégration « Raw IP List » stockés en secrets chiffrés ; téléchargement nocturne par une tâche planifiée via `BoundedHttpClient` (un par jour, réponse 429 tolérée, ancienne liste gardée en cas d'échec, taille bornée) ; recherche locale IPv4, IPv6 et CIDR sans aucun appel réseau. **Service de réputation** (D4 b) : une interface commune avec deux implémentations, **ReportedIP** (proposé en premier) et **AbuseIPDB** ; clé en secret chiffré, délai court, cache de 24 h, quota du jour, seuil (75 par défaut, réglable de 25 à 100). Il n'est interrogé que si l'adresse n'est pas dans la liste. **Effets** sur les paliers (24 h, ou 7 jours pour un score de 100) et **honeypot** (D5) : `HumanCheck` signale un honeypot rempli au garde, qui ne freine la source que si un second avis la confirme. **Carte « Second avis »** de la page Pare-feu, selon la maquette. Le service et les tâches peuvent commencer en parallèle du lot 2 ; la carte s'ajoute après un rebase sur le lot 2 fusionné. **Docs** : `PRIVACY.md` et la déclaration du traitement (liste consultée sur place, transfert au seul service choisi, seulement pour une requête suspecte), `SECURITY.md`, et `ExternalSources` pour les trois services si leurs pages y ont leur place. | M à L | 1 (2 pour la carte) |
| 3 | **4 — Vérification et clôture** | Relecture des textes face à la maquette, sur ordinateur et sur téléphone. Parcours complet en mode Observation, puis Actif : une sonde, la page de vérification réussie et le retour à la page, la récidive et le blocage, la levée, la liste blanche. Vérifier qu'aucune route de machine à machine ni le planificateur ne sont touchés. **`/robots.txt`** (relecture de sécurité) : pages publiques ouvertes aux moteurs ; connexion, administration et adresses techniques fermées, sans nommer d'adresse qu'un visiteur ne voit pas déjà ; un test montre qu'il ne compte plus comme une adresse inconnue. Ligne de la maquette passée à « livré » dans le README des maquettes. **Commentaire, puis clôture de #2108.** | S | 2, 3 |

**Vague 2 : les lots 2 et 3 se lancent ensemble** dès que le lot 1 est fusionné.

## 3. Tests à ajouter (au minimum)

La liste complète est dans le ticket, section « Tests ». À ne pas oublier :

- **Exemptions** : session, routes de machine à machine (à partir de la liste des routes déclarées), adresse du serveur, liste blanche.
- **Faux positifs** :
  - un mot de passe contenant `' OR 1=1` ;
  - un texte d'actualité avec du HTML ;
  - un message de locataire qui contient « union » et « select » ;
  - une signature isolée ne déclenche rien.
- **Paliers et modes** :
  - Observation ne bloque jamais mais compte ;
  - Désactivé n'examine rien ;
  - récidive sur 30 jours ;
  - IPv6 regroupé par /64.
- **Preuve de travail** :
  - une énigme falsifiée, expirée, réutilisée ou mal résolue est refusée ;
  - la difficulté monte en récidive ;
  - test Vitest du worker et de l'activation du bouton.
- **Pannes** : stockage indisponible, liste absente, service en erreur ou trop lent ; dans tous les cas, la requête passe.
- **Journal** : au plus un événement par source et par heure, sans aucun contenu de paramètre.
- **Second avis** :
  - aucun appel sans soupçon ;
  - aucun appel au service si l'adresse est dans la liste ;
  - cache et quota ;
  - ReportedIP et AbuseIPDB derrière la même interface, avec des doublures, sans aucun appel réel dans les tests.

## 4. Hors périmètre

- Les règles écrites dans `.htaccess`, le blocage par pays et les CAPTCHA tiers.
- Le signalement d'adresses à un service de réputation.
