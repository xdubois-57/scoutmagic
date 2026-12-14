# Chantier — Préférences d'acheminement par destinataire (#1831)

> **Sources** (en cas de divergence, l'ordre ci-dessous fait foi) :
> 1. ce document ;
> 2. les décisions D1 à D8 de [`ANALYSE-1831-acheminement-par-destinataire.md`](ANALYSE-1831-acheminement-par-destinataire.md), validées par le mainteneur le 14/12/2026 ;
> 3. la maquette [`maquettes/acheminement-exceptions.html`](maquettes/acheminement-exceptions.html), qui fait foi pour la hiérarchie de l'écran, les libellés et les états ;
> 4. le reste de l'analyse ;
> 5. le ticket #1831.

## 0. Comment travailler

- **Avant de commencer.** Lire `AGENTS.md`, `ARCHITECTURE.md` (§8.106 et la section des boîtes témoins), `SECURITY.md` (§5 et §11), `CONTRIBUTING.md` et `design.md`, puis l'analyse en entier.
- **Revérifier les constats C1 à C10 de l'analyse sur `main`.** Ils ont été faits au commit `5fc0d303f`. Noter tout écart dans la PR du lot concerné.
- **Enchaîner les lots sans poser de question.** On ne s'arrête que pour un changement de design par rapport à la maquette ou pour un manque de clarté fonctionnelle. Une décision technique ordinaire se prend et se note dans la PR.
- **Paralléliser** ce que le §2 désigne comme parallèle : un agent et une branche par lot, lancés ensemble.
- **Une PR par lot**, en français :
  - avec `Refs #1831` dans le texte ; seule la PR du dernier lot porte `Corrige #1831` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Avant chaque commit :**
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code, et un nouveau répertoire de tests s'inscrit dans `phpunit.xml` (ou la configuration Vitest) dans le même changement ;
  - chaque route ajoutée a son test RBAC (superadmin accepté, admin refusé) et son test CSRF.
- **Code en anglais, interface en français.** Données fictives seulement dans les tests.
- **À la fin du dernier lot**, clôturer #1831 avec un commentaire qui liste les PR.

## 1. Ce qui ne change pas (à garder couvert par les tests)

- **L'exception ne fait que réordonner.** Elle s'applique **après** le filtrage des candidats : activation, configuration, quota, réserve et coupe-circuit, y compris la règle du dernier candidat (D15). Elle ne réintroduit jamais un relais exclu.
- **Les trois états de `MailTransportChain::candidates()`** restent tels quels (`null`, `[]`, liste), ainsi que la suspension et la capture.
- **Aucune résolution DNS sur le chemin d'envoi** : `SendPathResolvesNothingTest`, étendu aux trois voies.
- **Toute erreur de lecture des règles laisse l'ordre habituel** : jamais d'exception levée sur l'envoi.
- **Destinataires.** Un message à plusieurs `To` n'a pas de préférence, et les `Cc` voyagent dans le même message.
- **Sondes.** Les sondes épinglées (`PinnedProviderTransport`) restent hors de la chaîne.
- **Témoins.** L'automatisme reste limité à Masse, garde ses deux verrous (5 publipostages, un tiers hors boîte de réception) et ne revient jamais en arrière.

## 2. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 1 | **A — Socle** | Table `mail_routing_rules` selon l'analyse §2.1 : **une ligne par cible et par origine**, clé de cible non nulle pour l'unicité, une colonne de relais par voie (NULL = ordre habituel), domaine chiffré avec son **propre contexte** et index aveugle de finalité `mail_domain`, auteur et date. Migration qui **supprime** `mail_seed_routing_overrides` avec une ligne de journal qui en donne le nombre (D3). Dépôt, plafonds : 200 exceptions manuelles sans éviction, 50 propositions des témoins. **Résolveur unique** dans `DomainPreferences` : domaine exact, puis famille, puis témoins (Masse), puis ordre habituel ; une voie absente d'une exception suit l'ordre habituel (D2, D7). Appliqué aux **trois voies** (D1). Alias publics des familles, normalisation, IDN. `note()` sur les trois voies. **`MailPurpose::AccountAccess`**, qui passe par la voie Authentification, pour la réinitialisation du mot de passe et les confirmations d'adresse ; l'exemption de capture reste réservée à `MagicLink` (D5). `DomainRouting` et la tâche quotidienne n'écrivent que des lignes `seed` et s'abstiennent devant une exception manuelle. Journal : relais et règle de chaque envoi par la voie Authentification ; une ligne par changement d'exception, avec son id, **jamais le domaine**. | M | — |
| 2 | **B — Écran** | `/config/courrier-sortant/acheminement` refait selon la maquette (D8) : tableau « Ordre des relais » groupé dans l'ordre fixe de D7, ordre complet dans chaque case (gras s'il est modifié, gris sinon), icône ⚠ pour une exception inapplicable (D6), crayon par ligne, dialogues (ordre par défaut, exception, ajout), cartes sur téléphone, accessibilité au clavier. Routes de création, modification et suppression, avec validation côté serveur. Avertissement d'exception inapplicable sur la page Santé. Libellés des voies (D5). Lien vers Acheminement depuis la page Boîtes témoins, sans second écran de configuration. | M | A |
| 2 | **C — Tester une adresse** | Diagnostic sans envoi : règle retenue, origine de la famille (alias public, MX en cache, pas encore identifié), ordre prévu et disponibilité à l'instant pour chaque voie, avec la mention « accepté ≠ remis en boîte de réception ». L'adresse saisie n'est ni stockée ni journalisée. | S | A |
| 2 | **D — Cadence et mesures** | **Cadence prudente** (D4) dans `BulkCadence` : plus petit lot et plus long intervalle parmi le premier relais disponible et les relais désignés sur Masse qui ont du quota. Colonne `relay_id` sur `mail_seed_copies`, renseignée par le relais qui a accepté la copie ; chaque ligne de la page Boîtes témoins affiche le mélange de relais (« mesuré via Mailjet (12), Brevo (3) », « relais inconnu » pour les copies plus anciennes), selon l'analyse §2.3. | S à M | A |
| 3 | **E — Documentation et clôture** | `docs/help/courrier-sortant.md` et `courrier-sortant-routage.md` (y compris « Ce qui n'est jamais routé », à réécrire) ; `design.md` §4.4 ; ARCHITECTURE §8.106 et **D13 réécrite** ; chantier courrier sortant (D13 et D15) ; archive de support (`OutboundMailCollector` : nombre d'exceptions par origine et par voie, familles en clair, domaines exacts seulement comptés) ; relecture des textes face à la maquette ; vérification complète ; **clôture de #1831**. | S | B, C, D |

**B, C et D se lancent ensemble** dès que A est fusionné. Si deux lots touchent le même fichier (`OutboundMailController.php`, routes de `public/index.php`), le second rebase sur le premier fusionné.

## 3. Tests à adapter ou ajouter (au minimum)

- **Préférences et chaîne** : `DomainPreferencesTest`, `MailTransportChainTest` (trois voies, relais préféré filtré, dernier candidat, lecture des règles en échec, plusieurs `To`), `SendPathResolvesNothingTest`.
- **Cadence et publipostage** : `BulkCadenceTest`, `SendBatchHandlerTest` (lot mixte Microsoft, Google et autres ; repli en cours de lot ; reprise de file).
- **Témoins** : `DomainRoutingTest`, `PurgeSeedCopiesHandlerTest` (pas de proposition par-dessus une exception manuelle).
- **Écran** : `OutboundMailControllerTest` (RBAC, CSRF, validation, doublons, inapplicable).
- **Migration** : suppression journalisée de l'ancien réglage, migration idempotente.
- **Finalité « accès au compte »** : la réinitialisation et les confirmations passent par la voie Authentification ; la capture les retient, mais laisse passer `MagicLink`.
- **Inchangé** : sondes épinglées, refus partiel en `Cc`.

## 4. Hors périmètre

- Classement automatique du meilleur relais : c'est #423, qui n'est ni élargi ni clôturé ici.
- Refonte de la classification des échecs (`MailFailure`) : les refus de politique des fournisseurs arrivent en rebond asynchrone (constat C8).
- Correspondance par suffixe ou sous-chaîne de domaine.
