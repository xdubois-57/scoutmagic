# Chantier — Locations : parcours d'exception et discussion avec le locataire (#1966)

> **Sources** (en cas de divergence, l'ordre ci-dessous fait foi) :
> 1. ce document ;
> 2. les décisions D1 à D12 ci-dessous, prises par le mainteneur le 21/12/2026 ;
> 3. la maquette [`maquettes/locations-parcours-exception.html`](maquettes/locations-parcours-exception.html) (à ouvrir depuis le dépôt : elle charge le Bootstrap du site), qui fait foi pour les écrans, les libellés et les états ;
> 4. le ticket #1966, dont les sections 3 et 4 restent la liste des risques à vérifier.
>
> Le ticket proposait d'afficher « la question » du gestionnaire sur la page de suivi. **Le mainteneur a choisi plus large** : une discussion libre dans les deux sens (D1). Ce document remplace donc le § 1 du ticket.

## 0. Comment travailler

- **Avant de commencer.** Lire `AGENTS.md`, `ARCHITECTURE.md`, `SECURITY.md` (et la skill `security-checklist` : ce chantier ajoute un formulaire public), `CONTRIBUTING.md`, `design.md`, `docs/chantiers/CHANTIER-locations-modifications.md` (#927) et `CHANTIER-locations-courrier.md` (#720), puis le ticket #1966 en entier.
- **Revérifier les constats C1 à C8 (§ 2) sur `main`.** Ils ont été faits au commit `6e31653ad`. Noter tout écart dans la PR du lot concerné.
- **Enchaîner les lots sans poser de question.** On ne s'arrête que pour un changement de design par rapport à la maquette, ou pour un manque de clarté fonctionnelle. Une décision technique ordinaire se prend et se note dans la PR.
- **Paralléliser** ce que le § 4 désigne comme parallèle : un agent et une branche par lot, lancés ensemble. Si deux lots touchent le même fichier (`RenterNextStep.php`, `tracking.html.twig`, `RentalManagementController.php`), le second rebase sur le premier fusionné.
- **Une PR par lot**, en français :
  - avec `Refs #1966` dans le texte ; seule la PR du dernier lot porte `Corrige #1966` ;
  - **fusionnée automatiquement dès que tout est vert**, sans demander de confirmation ;
  - jamais de poussée directe sur `main`.
- **Avant chaque commit :**
  - `vendor/bin/phpstan analyse` pour du PHP, `npm run typecheck` pour `public/assets/js/` ;
  - les tests s'écrivent avec le code ; un nouveau répertoire de tests s'inscrit dans `phpunit.xml` (ou la configuration Vitest) dans le même changement ;
  - chaque route ajoutée a ses tests d'accès (gestionnaire du bien accepté, autre gestionnaire refusé ; jeton de suivi valide, expiré, d'une autre réservation) et son test CSRF.
- **Code en anglais, interface en français.** Données fictives seulement : jamais de vraie réservation ni de jeton dans un test, une PR ou un commentaire.
- **Sécurité.** Une vulnérabilité découverte en chemin se signale **en privé** au mainteneur (`SECURITY.md`), jamais dans le ticket ni dans une PR.
- **À la fin du dernier lot**, commenter #1966 avec la liste des PR et ce qui reste éventuellement ouvert, puis **clôturer #1966**.

## 1. Décisions du mainteneur (21/12/2026)

| # | Décision |
|---|---|
| **D1** | **Une discussion, pas une question.** Le gestionnaire et le locataire s'écrivent quand ils veulent, par e-mail ou par l'interface. Il n'y a ni ordre imposé, ni question « ouverte ». |
| **D2** | **Le statut « Informations demandées » disparaît.** Plus aucune transition n'y mène. Les réservations qui y sont encore repassent à « Demande reçue » par migration, avec une ligne d'historique et de journal. Le cas `INFO_REQUESTED` de l'enum peut rester pour lire l'historique, mais plus rien ne le produit (`BookingTransition`, `RenterDecision`, rappels, `RentalAiAdvisor`, `BookingAttention`). |
| **D3** | **Le gestionnaire écrit** depuis « Écrire au locataire » (tableau de bord et page Messages). Le message part **par e-mail** au locataire, comme les autres e-mails du module (adresse de réponse signée, journal des envois), et apparaît dans le fil des deux côtés. Pas de pièce jointe dans un premier temps. |
| **D4** | **Le locataire écrit** depuis sa page de suivi (« Envoyer un message », texte seul, 2 000 caractères), **tant que le lien de suivi est valide**, y compris après annulation, refus, expiration ou clôture. Limite de fréquence. Répondre à un e-mail de l'unité reste possible : la réponse rejoint le fil si le Courrier entrant la classe sous la réservation. |
| **D5** | **Sans Courrier entrant actif**, une réponse par e-mail n'arrive pas dans le fil. Les e-mails de l'unité et la page de suivi disent alors « Répondez depuis votre page de suivi ». Avec le Courrier entrant actif : « Répondez à cet e-mail ou depuis votre page de suivi ». |
| **D6** | **Côté locataire, les messages ne changent jamais la prochaine étape.** « Où en est votre demande » ne parle pas des messages. |
| **D7** | **Côté gestionnaire, un message du locataire non lu** (écrit sur la page, ou classé sous la réservation par le Courrier entrant) donne : une ligne « À traiter », une pastille sur l'onglet Messages, un bandeau « N nouveaux messages du locataire — Lire » sur le tableau de bord, et la notification existante `rental.new_message` (`NewMessageNotifier`, sans doublon). L'ouverture de l'onglet Messages les marque **lus pour toute l'équipe** ; « Marquer comme non lu » est possible. |
| **D8** | **L'onglet « Courrier » devient « Messages »** et passe **juste après le tableau de bord**. L'ancienne adresse `/courrier` redirige vers `/messages` (liens des notifications et des e-mails déjà envoyés). |
| **D9** | **La page Messages** suit la maquette : ordre chronologique et ouverture en bas ; bulles (locataire à gauche, unité à droite) avec auteur et canal ; texte complet, citations repliées, « Lire la suite » ; e-mails automatiques en lignes grises et filtre « Tout / Messages seulement » ; séparateur « Nouveaux messages » ; échecs d'envoi dans le fil ; badge « Non visible par le locataire » ; menu « … » par message (Détacher, Voir l'original, pièces jointes, Marquer comme non lu) ; « Adresses du locataire » repliées ; champ d'écriture en bas avec la baguette IA. **Revu par #1998** : côté du lecteur à droite sur les deux pages, e-mails automatiques en bulles, plus de filtre, œil barré à la place du badge, écriture dans une fenêtre ouverte sous le dernier message. |
| **D10** | **Ce que voit le locataire** : uniquement ce que l'unité lui a écrit (e-mails du module, messages « Écrire au locataire », e-mails lus dans les « Envoyés » et adressés à l'une de ses adresses) et ce qu'il a écrit (page ou e-mail classé). **Jamais** un message de la boîte de l'unité adressé à quelqu'un d'autre, jamais une note interne. **Revu par #1998** : un gestionnaire peut décider autrement, message par message ; jamais pour une note interne. |
| **D11** | **« Demander une nouvelle copie »** : le refus de copie existant (`refuseCopy`, motif obligatoire de 300 caractères, e-mail, nouveau dépôt, copie refusée gardée) devient un **bouton** à côté de « Valider et contresigner », qui ouvre un **dialogue** ; il n'est plus replié dans un `<details>`. Une note renvoie vers Modifications pour changer les conditions. |
| **D12** | **Échecs** : (a) mise à zéro de la créance après abandon en échec → alerte sur la réservation, ligne « À traiter » et bouton « Réessayer » idempotent, sans jamais annoncer un succès non vérifié ; (b) un e-mail en échec qui appelle une action devenue impossible ou sans objet n'est **plus renvoyable** : la raison remplace le bouton, et le serveur le refuse aussi. Un e-mail purement informatif reste renvoyable. |

## 2. Constats vérifiés dans le code (`main` à `6e31653ad`, lecture statique)

| # | Constat | Repères |
|---|---|---|
| **C1** | La page de suivi annonce « répondez à notre question depuis votre page de suivi », sans question ni formulaire. La question n'est **enregistrée nulle part** : elle ne part que dans l'e-mail. | `RenterNextStep::forStatus()`, `RenterDecision::callToAction()`, `tracking.html.twig` |
| **C2** | Depuis « Contrat envoyé », « Demander une précision » n'est pas proposé. On n'y arrive qu'en passant par « Remettre en attente », qui fait repasser la réservation à « Demande reçue » **avec un contrat envoyé et une copie reçue**. Elle ne revient jamais à « Contrat envoyé ». C'est le cas réel du ticket, que D1 et D2 suppriment. | `BookingTransition::ALLOWED` |
| **C3** | « Refuser la copie » existe juste sous « Valider et contresigner », mais replié. | `_countersign_step.html.twig` |
| **C4** | `RenterNextStep::hold()` ignore le blocage ferme : avec une copie reçue, la page annonce encore « réservées jusqu'au … ». | `RenterNextStep::hold()` |
| **C5** | Remplacement dont l'e-mail a échoué : la prochaine étape dit « signez le nouveau contrat » (`ModificationProgress::awaitsACopy()` ne regarde pas `sentAt`), alors que la boîte contrat de la même page dit qu'il n'est pas parvenu (`whyNoCopy()`). | `RenterNextStep::of()`, `ModificationStage`, `RentalSignedContractService::whyNoCopy()` |
| **C6** | Contrat final dont l'e-mail a échoué : la page affiche toujours « Vous l'avez reçu par e-mail ». | `tracking.html.twig` (branche `contract.final`) |
| **C7** | Réservation abandonnée avec une copie en attente : la boîte contrat affiche encore « Nous la vérifions » (branche `contract.pending`), sans regarder le statut. | `tracking.html.twig` |
| **C8** | Échec de la mise à zéro de la créance : seulement journalisé, alors que la page du gestionnaire affirme « ramenée à 0 € ». | `RentalPaymentService::bringTo()`, `RentalManagementController::outstandingMoneyWarning()` |

Les points 3.1 (au-delà de C7), 3.3 et 3.6 du ticket, ainsi que la concurrence de 3.2, restent **à vérifier** : c'est le lot 0.

## 3. Ce qui ne change pas (à garder couvert par les tests)

- Les règles de #927 : dates fermement bloquées par une copie signée reçue, contrat en vigueur jusqu'à la contresignature du remplacement, créance ramenée à 0 € après abandon avec la même communication, reçu après abandon traité en trop-perçu.
- Le refus de copie existant, son historique et le blocage des dates après refus.
- La contresignature, sa copie de revue (#1532, #1947) et le téléchargement du contrat final ; #1945 (téléchargement du contrat envoyé) n'est pas réimplémenté.
- La protection contre le double envoi de `RentalBookingMailService::resend()`.
- Le classement du Courrier entrant (#720, #1253), « Détacher », les adresses apprises, #1693 (fichier encore référencé).
- Les modes manuels et papier, le dépôt d'une copie par e-mail.
- Le « Résumé automatique » de #1836, qui porte désormais sur le fil complet.

## 4. Lots, ordre et parallélisme

| Vague | Lot | Contenu | Effort | Dépend de |
|---|---|---|---|---|
| 0 | **0 — Analyse** | La matrice demandée au § 4 du ticket : états de la réservation × blocage × documents × modification × finances × courrier. Pour chaque cas : acteur, action, affichages des deux côtés, e-mails, effet sur les dates, les documents et les finances, comportement en échec, en répétition et en concurrence, tests existants ou manquants. Verdict par entrée : confirmé, risque écarté (avec la preuve), intentionnel ou amélioration. **Confirmer ou écarter C1 à C8, et les points 3.1, 3.3 et 3.6 du ticket et la concurrence de 3.2** (`expireLapsedHolds()`, réception de copie, confirmation, renouvellement), par des tests lorsque c'est possible. Publier la matrice en commentaire de #1966 (ou dans `docs/chantiers/ANALYSE-1966-…md`, liée dans le commentaire). **Ne s'arrêter que** si un cas demande un arbitrage fonctionnel que D1 à D12 ne couvrent pas ; un correctif hors périmètre devient une proposition de ticket séparé dans le commentaire. | M | — |
| 1 | **A — Intégrité : contrats et dates** | C4 : la page n'annonce plus d'échéance pour un blocage ferme ni pour un blocage échu, même avant le passage de la tâche planifiée ; une seule source pour « dates garanties jusqu'au », utilisée par `RenterNextStep`, `tracking.html.twig` et `BookingJourney`. Lecture et écriture de « peut déposer une copie » alignées : `tracking()` passe le bien à `whyNoCopy()` pour que la page n'invite pas à déposer quand le dépôt serait refusé. C5 : la prochaine étape du locataire tient compte d'un remplacement non reçu ; après un renvoi réussi, passage à l'attente de copie une seule fois, sans les effets réservés au premier contrat. C6 : la phrase du contrat final dépend du résultat de l'envoi. C7 et 3.1 : la boîte contrat d'une réservation abandonnée ne promet ni vérification ni contresignature, et un contrat signé par les deux parties reste téléchargeable. Garde côté serveur : pas de dépôt, de refus ni de contresignature sur une réservation abandonnée. 3.3 selon le lot 0. Les corrections de concurrence trouvées par le lot 0 (transactions, comparer-et-écrire) vont ici, avec des tests déterministes sur la base. | M | 0 |
| 1 | **B — Intégrité : finances** | D12 (a) / C8 : `abandonAmount()` rend un résultat vérifié ; alerte « La créance n'a pas pu être ramenée à 0 € » sur la réservation avec « Réessayer » (route, CSRF, idempotent) ; ligne « À traiter » tant que Finances ne confirme pas 0 € ; `outstandingMoneyWarning()` ne dit plus « ramenée à 0 € » sans l'avoir lu. Page de suivi : **aucun montant ni QR** pour une réservation abandonnée, quel que soit l'état de Finances (`paymentInstructions()`, `_payment.html.twig`). Même vérification pour un changement de montant, le solde et la caution si le lot 0 y trouve le même risque. La communication, l'historique et les paiements ne sont jamais supprimés ; les règles comptables de #927 ne changent pas. | S à M | 0 |
| 1 | **C — Fil de messages : socle** | D1 à D7 et D10, côté données et services. **Table des messages écrits sur la page de suivi** (texte protégé au repos selon la règle que le module applique déjà au courrier et aux données du locataire — la vérifier, ne pas en inventer une autre ; adresse IP non conservée). **État « lu »** des messages du locataire pour toute l'équipe, qui couvre aussi les messages du Courrier entrant classés sous la réservation (sans toucher au contrat `Api\` du Courrier entrant : l'état est stocké côté Locations, clé = source + id). **Auteur** des e-mails envoyés par « Écrire au locataire » (le membre). Service « Écrire au locataire » : e-mail du module avec adresse de réponse signée, journalisé, refusé si l'adresse du locataire manque. **Un seul assembleur du fil** (évolution de `BookingMailTimeline`) qui produit les deux vues : gestionnaire (tout, avec « Non visible par le locataire ») et locataire (filtre D10). Notification `rental.new_message` pour un message écrit sur la page ; « À traiter » pour les non-lus (`BookingAttention`). Routes : POST gestionnaire « écrire », « marquer lu / non lu » ; POST public « envoyer un message » (jeton de suivi, CSRF, limite de fréquence, 2 000 caractères, texte brut). **D2** : migration `info_requested` → `received` avec historique, retrait de la transition et de tout ce qui en dépend (`RenterDecision`, rappels, `RentalAiAdvisor::ASKABLE_STATUSES`, `BookingAttention`, textes). `modules/rental/PRIVACY.md` et la déclaration du module : les messages du locataire, leur durée de conservation (celle du courrier de la réservation), qui les lit. | L | 0 |
| 1 | **D — « Demander une nouvelle copie »** | D11 : bouton à côté de « Valider et contresigner », dialogue avec le motif, même route `/mes-locations/copie-refuser`, mêmes contrôles, même e-mail. Note vers Modifications. Même traitement dans `_contracts.html.twig` (page Documents). Pas de nouveau comportement côté serveur. | S | 0 |
| 2 | **E — Page Messages (gestionnaire)** | D8 et D9 selon la maquette : renommage, place juste après le tableau de bord (`BookingPage`), redirection de `/courrier`, bulles, ordre chronologique avec ouverture en bas, lignes automatiques, filtre, séparateur des non-lus, échecs dans le fil, badge de visibilité, menu « … », adresses repliées, champ d'écriture en bas. **D12 (b)** : règle « encore pertinent ? » pour chaque e-mail en échec, appliquée à l'affichage et dans `resendEmail()`/`resend()` ; un e-mail informatif renvoyé garde son texte et met à jour ses éléments dynamiques (lien de suivi). Tableau de bord : bandeau des non-lus, pastille, bouton « Écrire au locataire » (qui mène au champ de la page Messages). **La baguette « ce qui manque » de #1836** (`RentalAiAdvisor`), aujourd'hui dans le dialogue « Demander une précision » qui disparaît, passe sur le champ d'écriture ; sa disponibilité ne dépend plus d'`INFO_REQUESTED`. Téléphone : la maquette fait foi. | M à L | C (et B pour les lignes d'échec Finances si elles apparaissent dans le fil) |
| 2 | **F — Page de suivi (locataire)** | Fil « Vos échanges avec nous » (vue locataire de l'assembleur du lot C) et « Envoyer un message ». D5 : texte de l'aide et des appels à répondre des e-mails selon que le Courrier entrant est actif. D6 : la prochaine étape ne parle jamais des messages. États de la maquette : copie reçue, contrat final non reçu par e-mail, remplacement non reçu, annulée. | M | C, A |
| 3 | **G — Documentation et clôture** | Aide utilisateur des locations, côté gestionnaire et locataire (en coordination avec #401) ; `docs/chantiers/CHANTIER-locations-courrier.md` (le Courrier devient Messages) ; spécifications (§ 22) et ARCHITECTURE pour le statut retiré et le fil ; ligne de la maquette dans `docs/chantiers/maquettes/README.md` passée à « livré » ; relecture des textes face à la maquette ; vérification complète du parcours du ticket (copie reçue, échange de messages, contresignature) ; **commentaire puis clôture de #1966**. | S | A, B, D, E, F |

**Vague 1 : A, B, C et D se lancent ensemble** dès que le lot 0 est publié. **Vague 2 : E et F en parallèle** dès que C est fusionné (F attend aussi A, qui touche la même page). G clôt.

## 5. Tests à ajouter ou adapter (au minimum)

- **Prochaine étape et page de suivi** : `RenterNextStepTest`, `BookingJourneyTest`, rendu de `tracking.html.twig` pour chaque état de la maquette (copie reçue sans échéance, contrat final non envoyé, remplacement non reçu, annulée avec copie en attente, annulée sans montant).
- **Contrats** : `RentalSignedContractServiceTest` (aucune action sur une réservation abandonnée, renvoi d'un remplacement sans les effets du premier contrat, copie rattachée à la bonne version).
- **Dates** : expiration, renouvellement et réception de copie concurrents, sur la base et pas seulement avec des doubles.
- **Finances** : échec puis réessai de `abandonAmount()`, idempotence, « À traiter » qui apparaît puis disparaît, page de suivi sans montant.
- **Fil** : assembleur (vue gestionnaire et vue locataire, filtre D10 avec un message des « Envoyés » adressé à un tiers) ; non-lus partagés, marquer non lu ; notification sans doublon ; formulaire public (jeton d'une autre réservation, jeton expiré, CSRF, longueur, limite de fréquence, HTML échappé) ; « Écrire au locataire » (accès, adresse manquante, échec d'envoi visible dans le fil).
- **D2** : migration idempotente, plus aucune transition vers `info_requested`, historique lisible.
- **Renvoi** : un e-mail devenu sans objet est refusé par le serveur, un e-mail informatif passe et garde la protection contre le double envoi.
- **Non-régression #927** : parcours de modification, contrat de remplacement, contresignature, refus de copie.

## 6. Hors périmètre

- Pièces jointes dans « Écrire au locataire » et dans le formulaire du locataire.
- Une messagerie hors des locations (camps, inscriptions) : le fil reste propre au module.
- #1050 (module transversal de signature), #1913 et #1955 (traitement PDF), #1945 (téléchargement du contrat envoyé) : coordonnés, pas réimplémentés.
