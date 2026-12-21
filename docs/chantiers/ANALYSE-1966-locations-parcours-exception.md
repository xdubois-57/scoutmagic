# #1966 — Locations, parcours d'exception : analyse (lot 0)

> Code examiné sur `main` au commit `ade46fa73` (21/12/2026). Depuis `6e31653ad`, seuls #1967 (durcissement MuPDF.js) et #1968 (courrier entrant) ont touché le module : aucun des repères de C1 à C8 n'a bougé, à la ligne près.
> **Méthode.** Lecture du code et du SQL réellement émis. Les constats marqués **reproduit** l'ont été par des tests PHPUnit jetables, supprimés depuis : la concurrence sur MariaDB avec deux connexions (comme `ExclusiveDatesOnMysqlTest`), le reste sur SQLite avec les fixtures de `RentalSignedContractServiceTest` et de `RenterNextStepTest`. Les tests définitifs seront écrits par les lots A à F.
> **Ordre des sources.** Ce document applique la feuille de route [`CHANTIER-1966-locations-parcours-exception.md`](CHANTIER-1966-locations-parcours-exception.md) et ses décisions D1 à D12. Il ne les rediscute pas.
> **Abréviations.** L = locataire, page de suivi. G = gestionnaire. « Verrou du bien » = `AssetLock` (`SELECT … FROM rental_assets … FOR UPDATE`). CAS = écriture conditionnelle, du type « comparer puis écrire ».

## 1. Constats C1 à C8 revérifiés

| # | Verdict | Repères actuels | Écart ou précision depuis `6e31653ad` | Lot |
|---|---|---|---|---|
| C1 | **Confirmé** | `RenterNextStep.php:134-137` ; `RenterDecision.php:94` (« Vous pouvez nous répondre depuis votre page de suivi ») ; `tracking.html.twig:44-50` : la seule action est « Déposer ma copie signée » | Précision : la question n'a pas de place à elle, mais son texte reste dans le journal des e-mails du module (`rental_sent_emails`, page Courrier, côté G). Elle n'est enregistrée nulle part ailleurs, et rien n'en est montré à L. | C (D2), F |
| C2 | **Confirmé** | `BookingTransition.php:74-78` (CONTRACT_SENT → CONFIRMED, CANCELLED, RECEIVED) ; `:45-50` (RECEIVED → INFO_REQUESTED) | Précision : la réservation **peut** revenir à « Contrat envoyé », mais seulement si G renvoie le contrat. `RentalOperationsService::contractSent()` (`:244-254`) passe de RECEIVED ou INFO_REQUESTED à CONTRACT_SENT. Ce n'est pas un geste naturel. « Remettre en attente » depuis CONTRACT_SENT reste après D2 (IT-13, intentionnel). | C |
| C3 | **Confirmé** | `_countersign_step.html.twig:77-97` (`<details>` « Refuser la copie ») | — | D |
| C4 | **Confirmé, reproduit** | `RenterNextStep.php:285-290` : `holdIsActive() && status !== CONFIRMED`, sans `holdsFirmly()` | Reproduit : CONTRACT_SENT, copie reçue, `hold_until` futur. La phrase se termine par « Les dates vous sont réservées jusqu'au 20/01/2027. » La tâche ne vide jamais l'échéance d'un blocage ferme (`findWithLapsedHold`, `RentalBookingRepository.php:705-721`), donc la phrase reste jusqu'à la date. | A |
| C5 | **Confirmé** | `ModificationStage.php:32-45` (ni `sentAt` ni contrat lus) ; `ModificationProgress.php:70-73` ; `RenterNextStep.php:90-96` ; `RentalSignedContractService.php:307-309` (`whyNoCopy` → `REPLACEMENT_NOT_RECEIVED`) | Le test existant `RenterNextStepTest::testAReplacementContractToSignIsTheRenters` fige ce comportement : il fait dire « signez le nouveau contrat » sans aucun contrat. **Aussi côté G** : le titre de « Prochaine action » (`ModificationStage::headline()`) dit « copie signée du nouveau contrat attendue », alors que Documents (`_contracts.html.twig`) dit « Pas encore envoyé : renvoyez-le ». Voir N10. | A |
| C6 | **Confirmé** | `tracking.html.twig:124-131` (aucune lecture de `contract.final.sentAt`) ; `RentalSignedContractService.php:740-765` (`markSent()` après succès seulement) | Le message flash de G est juste (`RentalManagementController.php:1939-1949`). | A (texte), F (état de la maquette) |
| C7 | **Confirmé** | `tracking.html.twig:132-136` ; `RentalRequestController.php:666` (`pendingCopy()` ne lit pas le statut) | Reproduit au niveau du service : `pendingCopy()` renvoie toujours la copie après une annulation. S'y ajoute N12. | A |
| C8 | **Confirmé** | `RentalPaymentService.php:1604-1648` (`bringTo` journalise, écrit l'historique, puis `return`) ; `RentalOperationsService.php:187-189` (appel **après** le commit) ; `RentalManagementController.php:4517-4530` | Le même avalement existe pour `settleAmount()` et pour `RentalModificationService::moveReceivable()` (N7). L'appel après le commit crée un risque de plus (N8). | B |

## 2. Points du ticket à confirmer ou écarter

### 2.1 Point 3.1 au-delà de C7 : gardes côté serveur sur une réservation abandonnée

| Geste | Garde actuelle | Résultat sur une réservation **annulée** avec contrat envoyé | Verdict |
|---|---|---|---|
| Dépôt par L (`uploadSignedCopy`, puis `receiveCopy`) | `whyNoCopy()` : `isAbandoned()` aux lignes 302 et 323, revérifiée sous le verrou du bien sur la réservation relue | Refusé : « Aucun contrat n'attend votre signature pour le moment. » Le fichier n'est pas stocké. | **Risque écarté (reproduit)** |
| Dépôt ou reclassement par G (`fileCopyFromManager`, `:415-484`, appelé par `RentalManagementController.php:2201` et `:2537`) | Seulement `mayHoldItsDates()`, vrai dès que les dates sont libres | **Accepté.** La copie devient « en attente » et `pendingCopy()` la renvoie. | **Confirmé (reproduit)** → A |
| Refus (`refuseCopy`, `:494-553`, via `pendingCopyOf`, `:803-837`) | Aucune lecture du statut | **Accepté**, et l'e-mail « copie refusée, déposez-en une autre » **part** (`sendCopyRefused`). L reçoit donc un appel à agir impossible. | **Confirmé (reproduit)** → A |
| Contresignature (`countersign`, `:568-767`) | Aucune lecture du statut (`pendingCopyOf` regarde la copie, le projet et le contrat final) | **Accepté** : contrat final classé, e-mail « contrat signé » envoyé et marqué parti. Il suffit d'une page ouverte avant l'annulation : le tableau de bord masque l'étape d'une réservation abandonnée (`BookingMilestones.php:154`). | **Confirmé (reproduit)** → A |
| Contrat final sur une réservation abandonnée | Téléchargement par le jeton (`downloadSignedContract`) sans condition de statut | Reste téléchargeable | **Intentionnel** (§3 de la feuille de route), à garder sous test → A |
| Copie d'un remplacement sur une réservation abandonnée | `changeStatus()` annule le projet dans la même transaction (`cancelActiveFor`, `RentalModificationRepository.php:157-169`). `pendingCopyOf` refuse un projet qui n'est pas SENT. | Refusé | **Risque écarté** |

**Décision technique (lot A).** La garde porte sur `isAbandoned()` et non sur `isFinal()`. Une location CLOSED peut encore légitimement recevoir sa copie papier et la contresigner après le séjour. Côté G, le reclassement en « Copie signée » est refusé sur une réservation abandonnée ; les autres types de document restent permis.

### 2.2 Point 3.3 : version du contrat rattachée à chaque copie

| Étape | Mécanisme | Verdict |
|---|---|---|
| Dépôt par L ou par G | `copyTarget()` (`:1763-1771`), calculé sous le verrou sur la réservation relue : le remplacement SENT, sinon `sentContract()` (la plus haute version envoyée qui compte pour la réservation). L'identifiant est écrit dans `contract_document_id` et `modification_id`. | **Risque écarté** dans l'usage normal : après le premier envoi, l'interface n'offre plus de nouvelle version (`_contract_step.html.twig:27`, `_documents.html.twig:86`). Exception : un contrat « hérité », sans empreinte ou sans fichier. |
| Nouvelle version du contrat en vigueur après le premier envoi | `generateDocument()` (`:2311`) et `sendDocument()` n'ont **aucune garde serveur**. Un POST, ou le cas hérité, envoie une v2 pendant qu'une copie de la v1 attend. La v2 ne pourra jamais être signée : `finalContract()` bloque une fois la v1 contresignée. | **Amélioration** (N6) → A : refuser côté serveur la génération et l'envoi d'une nouvelle version du contrat en vigueur tant qu'une copie attend une réponse, avec un renvoi vers Modifications (#927 §2.3 : « seule la contresignature d'un projet remplace un contrat »). |
| Remplacement envoyé dont l'e-mail a échoué | La copie de L est refusée (`whyNoCopy`, `:307-309`). Une copie déposée par G se rattache au remplacement. | **Intentionnel** (#927, tableau du lot D : « aucune ne se rattache au contrat remplacé ») |
| Refus | Porte sur la ligne de la copie. Le blocage de la réservation n'est prolongé que si `modificationId === null` (`:541-543`). | **Risque écarté** — `testARefusedCopyHoldsTheDatesThreeDaysMore` |
| Contresignature | La version, sa date d'envoi et l'empreinte du contrat que la copie concerne sont imprimées sur la page ajoutée (`whatIsCountersigned`, `:925-976`). Une copie remplacée (`isSuperseded`) est refusée. | **Risque écarté** — `testTheAddedPageNamesTheContractTheCopyAnswers`, `testAReplacedCopyCanNeitherBeCountersignedNorRefused` |
| Modification annulée | Ses documents passent « Remplacé » (`RentalModificationService::cancel`, `:535-582`, et `cancelActiveFor`), le projet passe CAS `status IN ('draft','sent')`, et la copie en attente ne compte plus. | **Risque écarté** — `testACopyNeverAnswersTheContractAReplacementIsReplacing`, `testExpiringABookingCancelsItsModificationInProgress` |
| Renvoi d'un e-mail portant un contrat | `resendEmail()` (`:1560-1640`) refuse un document remplacé (`:1601-1606`), puis appelle `markSent()` et **`contractSent()` pour tout document de type CONTRACT, remplacement compris** | **Confirmé** (N5) → A. Renvoyer depuis Courrier l'e-mail en échec d'un contrat de remplacement déclenche les effets du premier contrat sur la réservation : passage RECEIVED → CONTRACT_SENT, blocage allongé sur les anciennes dates avec l'historique « Blocage prolongé à l'envoi du contrat », et `assertContractMayHold()` évalué sur les anciennes dates. Renvoyer depuis la page Modification (`resendReplacementContract`, `mailContract`, `:860-898`) ne le fait pas. Il manque aussi un test du refus d'un document remplacé au renvoi. |

### 2.3 Point 3.6 : renvoi d'un e-mail en échec devenu obsolète

`RentalBookingMailService::resend()` (`:255-318`) et `resendEmail()` contrôlent ceci : la réservation, l'état « en échec », le lien de suivi actuel, les pièces jointes existantes, un document non remplacé, `assertContractMayHold`, et le double envoi par `claimForRetry` (CAS). **Aucun contrôle ne porte sur la pertinence.** Le texte stocké repart tel quel, bloc « Et maintenant ? » compris, avec ses dates. Le bouton « Renvoyer » s'affiche pour tout e-mail en échec (`booking_mail.html.twig:270`).

| Type (`kind`) | Cas devenu obsolète | Aujourd'hui | Verdict, lot E (D12 b) |
|---|---|---|---|
| `rental.contract` (initial) | Réservation annulée, refusée ou expirée | Le contrat part. `contractSent()` sort tôt (statut final) mais `markSent()` est posé. | **Confirmé** → non renvoyable |
| `rental.contract` (initial) | Contrat déjà contresigné, ou copie reçue depuis | Repart | **Confirmé** → non renvoyable |
| `rental.copy_refused` | Nouvelle copie reçue, contresignature faite, ou réservation abandonnée | Repart (« déposez-en une autre ») | **Confirmé** → non renvoyable |
| `rental.signed_copy_reminder` | Copie reçue, ou réservation abandonnée | Repart | **Confirmé** → non renvoyable |
| `rental.decision` (précision, D2) | Le statut a changé, ou D2 est passé | Repart (« répondez depuis votre page de suivi ») | **Confirmé** → non renvoyable dès le lot C (la ligne existe encore) |
| `rental.contract` (remplacement) | Projet annulé ou appliqué | Refusé (document remplacé) | **Risque écarté** ; test manquant |
| Informatif (`acknowledgement`, `practical_info`, `modification_cancelled`, `signed_contract`, `document`) | Échéance passée dans « Et maintenant ? » | Repart avec l'échéance périmée | **Confirmé**. Décision technique : un e-mail dont le « Et maintenant ? » stocké annonce une échéance passée ou une action qui n'est plus attendue est traité comme un appel à agir (D12 b). Le texte de G n'est jamais réécrit. |
| Tous | Double clic, deux gestionnaires en même temps | `claimForRetry` (CAS) | **Risque écarté** — `SentEmailLogTest::testARenvoyerThatFailsAgainAddsNoSecondEntry`, `RentalManagementControllerTest::testRenvoyerThatTheTransportRefusesAgainSaysSoAndChangesNothing` |

### 2.4 Point 3.2 : concurrence (SQL réellement émis)

| Écrivain | Verrou | Relit sous verrou | Écriture (SQL) | CAS |
|---|---|---|---|---|
| Demande publique | Bien | Disponibilité | `INSERT rental_bookings` | — |
| `placeOption` (`RentalOperationsService.php:512-554`) | Bien | `findById`, `isFinal`, `datesAreFree` | `setHold`: `UPDATE … SET hold_until=?, hold_origin=? … WHERE id=?` | non (sûr tant que **tous** les écrivains prennent le verrou) |
| `contractSent` (`:216-271`) | Bien | `findById` | `compareAndSetStatus`, puis `setHold` | statut oui |
| `confirm` (`:414-500`) | Bien | `findById`, transition, `datesAreFree` | `UPDATE … SET status=? WHERE id=? AND status IN (…)`, puis `clearHold` | oui |
| `changeStatus` (`:123-190`) | Bien | non (CAS sur le statut que la page a affiché) | CAS statut, `clearHold`, `cancelActiveFor` (CAS projet) ; **`abandonAmount` après le commit** | oui |
| `receiveCopy` (`RentalSignedContractService.php:350-406`) | Bien | `fresh()`, `whyNoCopy` avec le bien | `INSERT rental_documents` (le blocage ferme est **dérivé** de cette ligne) | — |
| `refuseCopy` | Bien, puis réservation (`FOR UPDATE`) | `pendingCopyOf` | `UPDATE rental_documents SET refused_at … WHERE id=? AND refused_at IS NULL`, puis `setHold` | oui |
| `countersign` | Bien, puis réservation | `pendingCopyOf` | `INSERT` du contrat final ; `markApplied` : `… WHERE id=? AND status IN ('sent')` | oui |
| **`expireLapsedHolds`** (`RentalBookingService.php:804-854`) | **SELECT hors verrou** (`findWithLapsedHold`). Option : verrou du bien **sans relecture**. Blocage automatique : **aucun verrou**. | **non** | Option : `setStatus`, `UPDATE … SET status='expired', final_at=? WHERE id=?`, puis `clearHold` et `cancelActiveFor`, puis `abandonAmount`. Automatique : `releaseLapsedHold`, `UPDATE … SET hold_lapsed_at = hold_until, hold_until = NULL … WHERE id=?` | **non** |
| `clearHold` manuel (`:556-570`) | **aucun** | non | `UPDATE … SET hold_until=NULL … WHERE id=?` | non |

| Concurrence | Verdict | Preuve |
|---|---|---|
| Tâche × **confirmation** (option échue, G confirme entre le SELECT et l'écriture) | **Confirmé, reproduit (N1a)** : la réservation confirmée finit **EXPIRED**. Ses dates sont libérées, son projet annulé, sa créance ramenée à 0. | Test jetable sur MariaDB : `confirm()` sur une 2ᵉ connexion validée, puis la tâche continue → `status=expired` |
| Tâche × **copie reçue** (option échue) | **Confirmé, reproduit (N1a)** : EXPIRED alors qu'une copie signée tient les dates fermement (`signed_copy_received_at` non nul) | Idem, avec une copie insérée sur la 2ᵉ connexion |
| Tâche × **renouvellement** (blocage automatique échu, G pose une option jusqu'au 01/03) | **Confirmé, reproduit (N1b)** : `hold_until = NULL`, et `hold_lapsed_at` vaut **01/03**, la nouvelle échéance | Idem, `placeOption()` sur la 2ᵉ connexion |
| Tâche × renouvellement d'une option, × `contractSent`, × annulation | **Confirmé par lecture**, même mécanisme : une option renouvelée ou un contrat envoyé (devenu CONTRACT_SENT) expirent quand même. Une annulation voit son statut et son `final_at` réécrits. | `setStatus()` sans condition |
| Confirmation × confirmation, demande × demande | **Risque écarté** | `ExclusiveDatesOnMysqlTest::testTwoSimultaneousConfirmationsCannotBothLand`, `testTwoSimultaneousRequestsForAFreshAssetCannotBothLand` |
| Copie × copie (deux dépôts) | **Risque écarté** (verrou + `whyNoCopy` relu) | `RentalRequestControllerTest::testACopyRefusedUnderTheLockLeavesNoFileBehind` |
| Copie × annulation | **Risque écarté** (verrou du bien + `fresh()` + `isAbandoned`) | Lecture ; test manquant à deux connexions → A |
| Refus × contresignature, contresignature × contresignature | **Risque écarté** (verrou de la réservation + CAS `refused_at`, `finalContract` relu, `markApplied`) | `testTheCountersignatureOfTheReplacementCopyAppliesTheProjectOnce` (SQLite) ; test manquant à deux connexions → A |
| Annulation de modification × dépôt ou contresignature du remplacement | **Risque écarté** (verrou du bien ; `replacementOut` et `pendingCopyOf` relus) | Lecture |
| `clearHold` manuel × `placeOption` d'un autre gestionnaire | **Confirmé par lecture (N14)** : une page périmée efface l'option posée entre-temps, et l'historique note l'ancienne échéance | `clearHold()` hors verrou et sans condition |
| Renvoi × renvoi | **Risque écarté** (`claimForRetry`) | `SentEmailLogTest` |

**Correctif retenu (lot A, décision technique).** Pour chaque ligne, la tâche relit la réservation sous le verrou du bien et ne décide qu'à partir de cette relecture. Les écritures deviennent conditionnelles : `… WHERE id=? AND status=? AND hold_until=?` (l'échéance lue) `AND <aucune copie ferme>`. Sinon on passe à la ligne suivante. `releaseLapsedHold` passe sous le même verrou avec `AND hold_until <= ?`. `clearHold` manuel passe sous le verrou avec `AND hold_until = ?` (l'échéance affichée). Tests à deux connexions sur MariaDB pour les trois cas reproduits, en reprenant le schéma de `ExclusiveDatesOnMysqlTest`, avec un dépôt dérivé de `RentalBookingRepository` qui agit entre le SELECT et l'écriture.

## 3. Matrice des parcours

Verdicts : **C** confirmé · **É** risque écarté · **I** intentionnel · **A+** amélioration. « Tests » nomme les tests existants ; *manque* signale ce qui est à écrire.

### 3.1 Statut × blocage

| # | Cas (état initial → déclencheur) | Acteur · action | L voit / G voit | E-mail | Dates · docs · € | Échec · répétition · concurrence | Tests | Verdict → lot |
|---|---|---|---|---|---|---|---|---|
| S1 | Demande reçue, blocage auto → échéance passée | Tâche · `releaseLapsedHold` | L : plus d'échéance dès la date, sans attendre la tâche (`hold()` lit `holdIsActive`) / G : « Les dates ne sont plus bloquées depuis… » | — | Dates libres | Renouvellement concurrent effacé (N1b) | `testALapsedAutomaticHoldReleasesTheDatesWithoutEndingTheBooking`, `testALapsedHoldFreesItsDatesOnTheVeryNextPageLoad`, `testTheCapKeysAreForgottenWhenAnAutomaticHoldLapses` | É (affichage) ; C N1b → A |
| S2 | Option de G échue | Tâche · expiration | L : « cette demande a expiré » / G : Expirée | aucun (I) | Dates libres, projet annulé, créance à 0 | **Aucune ligne d'historique** : journal seulement, `rental_booking_expired` (N3). Écrasement concurrent (N1a). Échec Finances : voir F4 | `testALapsedManagerHoldExpiresTheBooking`, `testExpiringIsIdempotent`, `RentalSingleReceivableTest::testAnExpiredOptionKeepsItsReceivableAtZero`, `ExpireRentalHoldsHandlerTest::testALapsedManagerOptionExpiresTheBooking` | C N1a, N3 → A |
| S3 | Option échue sur « Contrat envoyé » | Tâche | L et G : dates plus garanties, réservation vivante | — | Dates libres | idem N1b | `testALapsedOptionOnAContractSentReleasesTheDatesOnly` | É ; C N1b → A |
| S4 | Copie reçue (blocage ferme), `hold_until` futur | — | L : « réservées jusqu'au … » (C4) / G : « Dates bloquées fermement » | — | Dates fermes ; la tâche n'y touche pas | — | `testACopyReceivedHoldsTheDatesFirmlyAndNoTaskFreesThem`, `ExclusiveDatesTest::testTheExpirySweepTouchesNoFirmHold`, `ExclusiveDatesOnMysqlTest::testTheFirmHoldIsDerivedFromTheCopiesOnThisEngine` ; *manque* `RenterNextStepTest` avec un blocage ferme | C C4 → A |
| S5 | Contrat envoyé, blocage échu, tâche pas encore passée | — | L : boîte contrat « restent bloquées jusqu'au <date passée> » (`tracking.html.twig:149-151`, pas de `holdIsActive`) / G : juste | — | — | — | *manque* | C (N11) → A |
| S6 | Blocage échu et dates reprises par une autre réservation | L · ouvre sa page, dépose | L : invité à déposer (`tracking()` appelle `acceptsCopy($booking)` **sans le bien**, `RentalRequestController.php:659`), puis refus au dépôt (`DATES_NO_LONGER_HELD`) | — | Rien n'est stocké | — | `testACopyIsRefusedWhenItsDatesWentToSomebodyElse` (service) ; *manque* le rendu de la page | C → A (feuille de route) |
| S7 | Demande reçue ou contrat envoyé → « Demander une précision » | G | L : « répondez depuis votre page » sans formulaire (C1) / G : Informations demandées | `rental.decision` | Aucun | Renvoi obsolète (§2.3) | `RenterNextStepTest::testAQuestionIsTheRentersWhateverTheNextStep` (à inverser au lot C) | C C1, C2 → C (D2), F |
| S8 | Contrat envoyé → « Remettre en attente » | G · `changeStatus` CAS | L : la prochaine étape suit le parcours (copie, contresignature) / G : Demande reçue | — | Copie et blocage ferme gardés | CAS | `RentalOperationsServiceTest::testAStaleCopyCannotWinOnAnOrdinaryTransitionEither`, `BookingTransitionTest` | I (IT-13) ; garder un test de la phrase de L → C |
| S9 | Toute étape vivante → annulation ou refus, y compris après paiement ou copie | G · `changeStatus` | L : « annulée » ; boîte contrat « Nous la vérifions » (C7) / G : message « ramenée à 0 € » (C8) | e-mail de décision | Blocage levé, projet annulé, créance à 0 **après le commit** | CAS ; échec Finances : F2 | `testCancellingABookingBringsItsReceivableToZeroAndSaysSo`, `RentalSingleReceivableTest::testACancelledBookingKeepsItsReceivableAtZero`, `testAFullyPaidBookingCancelledStillHoldsItsSecurityDeposit` | C C7, C8 → A, B |
| S10 | Confirmation | G · `confirm` | L et G : Confirmée | e-mail de décision | Blocage vidé ; créance levée si absente ; inventaire figé | Verrou + CAS + disponibilité ; tâche concurrente (N1a) | `ExclusiveDatesOnMysqlTest::testTwoSimultaneousConfirmationsCannotBothLand`, `testAStaleCopyOfTheBookingCannotWinOverALaterChange` | É ; C N1a → A |
| S11 | Pose ou renouvellement d'une option | G · `placeOption` | G : l'échéance | — | Blocage | Verrou ; « Lever » sur une page périmée l'efface (N14) | `ExclusiveDatesTest` | É ; A+ N14 → A |
| S12 | Lien de suivi faux, régénéré ou d'une autre réservation | L | 404, la même réponse dans tous les cas | — | — | — | `testTheTrackingTokenNeverReachesTheJournal`, `testTheSignedContractDownloadsWithTheTokenAndOnlyOnceCountersigned` | É |

### 3.2 Documents et signatures

Les lignes sont numérotées DS1 à DS14, pour ne pas les confondre avec les décisions D1 à D12 de la feuille de route.

| # | Cas | Acteur · action | L voit / G voit | E-mail | Effet | Échec · répétition · concurrence | Tests | Verdict → lot |
|---|---|---|---|---|---|---|---|---|
| DS1 | Contrat impossible à générer (adresse manquante) | G | Refus avant tout (#977) | — | Rien | — | `RentalDocumentServiceTest` (#977), `testAContractCanBeGeneratedFromWhatTheRequestGaveWithoutAskingAgain` | É |
| DS2 | Envoi du contrat initial en échec | G | L : pas de boîte contrat (`sent` nul) / G : l'étape « Envoyer » reste à faire, « Non envoyé » dans Courrier | échec journalisé | Pas de `sent_at` | Renvoi depuis Courrier : `markSent` + `contractSent` | `testAnEmailThatFailedIsMarkedAndOffersRenvoyer`, `testRenvoyerSendsItAgainWithTheBookingsCurrentLink` | É |
| DS3 | Dépôt par L | L | L : « reçue, nous la vérifions » / G : notification `copie signée reçue` après le commit | — | Blocage ferme (dérivé) | Verrou ; doublon refusé et fichier jeté ; notification en échec journalisée | `testARenterSendsTheirSignedCopyFromTheirPage`, `testACopyRefusedUnderTheLockLeavesNoFileBehind`, `testACopyIsReceivedWhenTheManagersCannotBeLookedUp` | É |
| DS4 | Dépôt par G, ou pièce jointe reçue par e-mail puis reclassée | G | G : « Document ajouté / reclassé » ; rien ne dit à quel contrat la copie est rattachée | — | Rattachée par `copyTarget` | Accepté sur une réservation abandonnée (§2.1) | `testACopyAManagerFiledIsFlattenedInTheBrowserAsTheRentersOwn` ; *manque* le cas abandonné | C → A |
| DS5 | Refus de copie | G | L : motif + nouveau dépôt / G : `<details>` replié (C3) | `rental.copy_refused` | Blocage ≥ refus + 3 jours | CAS `refused_at` ; échec de l'e-mail dit à G ; accepté sur abandonnée (§2.1) | `testARefusedCopyStaysOnFileTheRenterIsToldWhyAndMaySendAnother`, `testARefusalWhoseEmailFailsStandsAndSaysSo`, `testARefusalNeedsAReasonOfAtMostThreeHundredCharacters`, `testARefusedCopyHoldsTheDatesThreeDaysMore`, `testTheRefusalHoldIsCappedAtTheStayAndNeverShortened` | C C3 → D ; C 3.1 → A |
| DS6 | Contresignature | G | L : contrat final téléchargeable / G : message flash selon l'envoi | `rental.signed_contract` | Contrat final ; projet appliqué (remplacement) | Verrous ; échec d'assemblage → rien d'écrit, PDF supprimé ; accepté sur abandonnée (§2.1) | `testACountersignatureThatFailsLeavesTheCopyWaiting`, `testACountersignatureThatFailsAfterFilingTheContractLeavesNoPdfOnDisk`, `testARememberingWhoseCountersignatureFailsIsRolledBack` | É ; C 3.1 → A |
| DS7 | Contresignature faite, e-mail final en échec (3.7) | — | L : « Vous l'avez reçu par e-mail » (C6) / G : message flash juste, **aucune ligne « À traiter »** | échec journalisé | Pas de `sent_at` ; renvoi par Documents ou Courrier, sans nouveau document | — | `testTheRentersEmailFailingStillNotifiesTheSigner` ; *manque* le rendu de la page | C C6 → A ; « À traiter » → ticket T2 |
| DS8 | Copie d'un contrat devenu caduc (IT-20) | G | Refus explicite | — | — | — | `testAReplacedCopyCanNeitherBeCountersignedNorRefused` | É |
| DS9 | Copie PDF illisible ou hors limites (#1532, #1947, #1955) | G | Message « refusez-la… » | — | Rien de classé | Reprise : refus puis nouveau dépôt | `testAnUnreadableCopyThatStartsLikeAPdfIsRefusedAndNothingIsFiled`, `testAPdfBeyondAHundredPagesIsRefusedWithTheLimitsNamed` | É (durcissement hors périmètre) |
| DS10 | Nouvelle version du contrat en vigueur après le premier envoi | G (POST ou cas hérité) | Deux versions « envoyées » ; la copie se rattache à la plus haute | `rental.contract` | La v2 ne peut jamais être signée | — | *manque* | A+ N6 → A |
| DS11 | Réservation abandonnée avec copie en attente | — | L : « Nous la vérifions » (C7) / G : étape masquée | — | — | — | *manque* | C → A |
| DS12 | Réservation abandonnée, contrat envoyé, aucune copie | — | L : carte « Votre contrat » **vide** (titre seul : aucune branche ne s'applique) | — | — | — | *manque* | C (N12) → A |
| DS13 | Réservation abandonnée avec contrat final | — | L : « signé par les deux parties », téléchargeable | — | — | — | `testTheSignedContractDownloadsWithTheTokenAndOnlyOnceCountersigned` (hors abandon) | I ; test → A |
| DS14 | Parcours papier ou manuel (copie sans contrat du site, étape cochée à la main) | G | Page ajoutée « aucun contrat du site » (`NO_CONTRACT`) | — | — | — | `testACopyAManagerFiledIsFlattenedInTheBrowserAsTheRentersOwn`, `RentalMilestoneMarkServiceTest` | É |

### 3.3 Modification (#927)

| # | Cas | Acteur · action | L voit / G voit | E-mail | Effet | Échec · répétition · concurrence | Tests | Verdict → lot |
|---|---|---|---|---|---|---|---|---|
| M1 | Projet en préparation | G | L : rien / G : « En préparation » | — | Nouvelles dates tenues par le projet | Un seul projet (clé `active_booking_id`) | `RentalModificationRepositoryOnMysqlTest`, `testAProjectRowTheEngineRefusesIsNotToldAsAProjectAlreadyInProgress` | I |
| M2 | Remplacement envoyé avec succès | G · `sendReplacementContract` | L : « signez le nouveau contrat » + formulaire / G : copie attendue | `rental.contract` | Projet SENT, CAS `status='draft'` | Double clic : « déjà envoyé » | `testTheTrackingPageAsksForTheCopyOfTheReplacementContract`, `testWhileAReplacementIsOutTheSignedContractStaysDownloadable` | É |
| M3 | Remplacement préparé, e-mail en échec (C5) | G | L : prochaine étape « signez » ≠ boîte « pas parvenu » / G : tableau de bord « copie attendue » ≠ Documents « Pas encore envoyé » | échec journalisé | Projet SENT sans `sent_at` ; dépôt de L refusé | — | `testAReplacementContractWhoseEmailFailsIsReadyAndSaysToResendIt`, `RenterNextStepTest::testAReplacementContractToSignIsTheRenters` (à corriger) | C C5, N10 → A |
| M4 | Renvoi du remplacement | G · page Modification ou Courrier | Après succès : attente de copie | `rental.contract` | Modification : `markSent` seul (É) ; Courrier : + `contractSent()` sur la réservation (N5) | `claimForRetry` (Courrier) | *manque* (Courrier) | C N5 → A |
| M5 | Copie du remplacement refusée | G | L : motif, nouveau dépôt du même contrat | `rental.copy_refused` | Blocage de la réservation inchangé | CAS | `testACopyNeverAnswersTheContractAReplacementIsReplacing` | É |
| M6 | Contresignature du remplacement | G | L : nouveau contrat final / G : « modification appliquée » | `rental.signed_contract` | Séjour, prix, ancien contrat « Remplacé », créance → nouveau montant | Appliqué une fois (CAS) ; **échec Finances avalé** (`moveReceivable`, `:817-855`, N7) | `testTheCountersignatureOfTheReplacementCopyAppliesTheProjectOnce` | É ; C N7 → B |
| M7 | Modification annulée (avec ou sans copie en attente) | G · `cancel` | L : contrat en vigueur | `rental.modification_cancelled` s'il était parti | Documents du projet « Remplacé » | CAS projet | `RentalModificationServiceOnMysqlTest` | É |
| M8 | Réservation abandonnée ou expirée pendant une modification | G ou tâche | — | — | Projet annulé dans la même transaction | — | `testExpiringABookingCancelsItsModificationInProgress` | É |

### 3.4 Finances

| # | Cas | Acteur | L voit / G voit | Effet | Échec · reprise | Tests | Verdict → lot |
|---|---|---|---|---|---|---|---|
| F1 | Abandon, Finances répondent | G ou tâche | L : « Aucun paiement n'est attendu **pour l'instant** » + « Utilisez toujours la communication … pour l'acompte, le solde et la caution » (N9), ou trop-perçu / G : message « ramenée à 0 € » | Créance à 0, communication gardée | — | `testAnAbandonedBookingThatWasPaidSaysTheMoneyComesBack`, `testAnAbandonedBookingBringsTheReceivableToZeroAndKeepsIt` | C N9 → B |
| F2 | Abandon, Finances en échec (C8) | G | L : **montant + QR** (`instructionsFrom`, `:1684`, aucune lecture du statut) / G : « ramenée à 0 € » ; une ligne d'historique, rien dans « À traiter » | Créance inchangée | Pas de « Réessayer » | `testAnAbandonmentWhoseAmountFinanceRefusesIsJournaledAndWrittenInTheHistory` ; *manque* la page, le message, la reprise | C → B |
| F3 | Abandon, processus interrompu entre le commit et `abandonAmount` | G | Rien du tout (ni journal ni historique) | Créance inchangée | — | *manque* | C (N8) → B : « À traiter » dérivé de la **lecture** de Finances (réservation abandonnée et montant ≠ 0), jamais d'un indicateur d'échec stocké (décision technique) |
| F4 | Expiration par la tâche, Finances en échec | Tâche | Comme F2, sans message | — | — | *manque* | C → B |
| F5 | Décompte validé, ou clôture « solde non recouvré », Finances en échec | G | L (CLOSED) : montant et QR possibles / G : message de succès | Créance inchangée | `settleAmount` avale l'erreur (`:598-614`, `RentalClosureService.php:270`, `RentalStayService.php:1142`) | `RentalClosureOnMysqlTest` (cas nominal) | C (N7) → B |
| F6 | Changement de montant (modification ou changement direct), Finances en échec | G | G : ligne d'historique « vérifiez son montant » | — | Avalé (`moveReceivable`) | `RentalSingleReceivableTest::testADirectChangeFinanceRefusesToFollowIsWrittenInTheHistory` | C (N7) → B |
| F7 | Paiement reçu après abandon | Finances | L : trop-perçu remboursé | Trop-perçu | — | `testARefusedBookingWithAPaymentKeepsItsReceivableAtZero` | É |
| F8 | Caution, réservation abandonnée | — | — | Caution reçue gardée « retenue » | — | `testAFullyPaidBookingCancelledStillHoldsItsSecurityDeposit`, `testAPartlyPaidBookingCancelledDoesNotClaimItsSecurityDeposit` | É |
| F9 | Finances absentes ou paiements coupés | — | Pas de bloc Paiement | — | — | `testWithoutFinanceThereIsNoPaymentBlock`, `testThePaymentBlockWaitsForTheReceivable` | É |

### 3.5 Courrier

Voir le §2.3 pour le renvoi. Autres cas :

| # | Cas | Verdict |
|---|---|---|
| E1 | Réponse de L par e-mail sans Courrier entrant | Elle n'arrive dans aucun fil (D5) → C, F |
| E2 | Renvoi avec un lien de suivi régénéré entre-temps | Part avec le lien actuel : É (`testRenvoyerSendsTheSameTextWithTheCurrentLink`) |
| E3 | Renvoi sans lien de suivi disponible | Refusé en français : É (`testRenvoyerWithoutALinkToPutBackIsRefusedInFrench`) |
| E4 | Pièce jointe disparue | Refusé : É (`testRenvoyerAttachesTheDocumentsAgain` couvre le cas nominal ; *manque* la pièce absente) |

## 4. Nouveaux constats et lot de correction

| # | Constat | Gravité | Lot |
|---|---|---|---|
| N1 | Tâche d'expiration : lecture hors verrou puis écriture sans condition. (a) Une option échue passe EXPIRED par-dessus une confirmation, un contrat envoyé, une copie reçue ou une option renouvelée entre-temps, puis sa créance est ramenée à 0. (b) Le relâchement d'un blocage automatique efface un blocage renouvelé. **Reproduit sur MariaDB.** | Haute | A |
| N2 | Dépôt par G, reclassement, refus et contresignature acceptés sur une réservation abandonnée ; le refus et la contresignature envoient leur e-mail. **Reproduit.** | Haute | A |
| N3 | Une expiration par la tâche n'écrit aucune ligne d'historique (`BookingAudit`), seulement le journal | Basse | A (avec N1) |
| N4 | Renvoi sans contrôle de pertinence : contrat sur une réservation abandonnée, refus de copie ou rappel devenus sans objet, « Et maintenant ? » périmé | Moyenne | E (D12 b) |
| N5 | Renvoi depuis Courrier d'un contrat de remplacement → `contractSent()` sur la réservation (effets du premier contrat) | Moyenne | A |
| N6 | Aucune garde serveur contre une nouvelle version du contrat en vigueur après le premier envoi | Basse | A |
| N7 | `settleAmount()` et `moveReceivable()` avalent un échec de Finances comme `abandonAmount()` | Moyenne | B |
| N8 | `abandonAmount()` tourne hors de la transaction de la transition : une interruption ne laisse aucune trace | Moyenne | B |
| N9 | Page de suivi d'une réservation abandonnée : « pour l'instant » et le rappel de la communication pour l'acompte, le solde et la caution | Basse | B |
| N10 | C5 côté G : le titre de « Prochaine action » pendant un remplacement non reçu ; « À traiter » ne le signale pas (`waitsOnTheUnit()` faux) | Moyenne | A |
| N11 | Boîte contrat : échéance affichée sans `holdIsActive` (`tracking.html.twig:149`) | Basse | A |
| N12 | Réservation abandonnée avec contrat envoyé et sans copie : carte « Votre contrat » vide | Basse | A |
| N13 | D2 : dépendances absentes de la liste de la feuille de route : `BookingJourney.php:216`, `RentalOperationsService.php:244` (statuts « en réponse »), `RentalBookingRepository.php:688` (statuts provisoires, à garder pour lire l'ancien), `BookingStatus::needsAttention()` (`:134`, lu par `BookingAttention`), `booking.html.twig:44`, `_status_badge.html.twig`, `RenterNextStepTest::testAQuestionIsTheRentersWhateverTheNextStep` | — | C |
| N14 | « Lever le blocage » hors verrou et sans condition : une page périmée efface une option posée entre-temps | Basse | A (avec N1) |

**Décisions techniques prises ici** (pour éviter une question) :
- N2 : garde sur `isAbandoned()` (§2.1).
- N1 et N14 : relecture sous le verrou et écritures conditionnelles (§2.4).
- F3 : « À traiter » dérivé de Finances.
- N4 : « Et maintenant ? » périmé = appel à agir (§2.3).
- N6 : refus serveur tant qu'une copie attend.
- N5 : le renvoi depuis Courrier d'un e-mail de remplacement suit `resendReplacementContract()` (`markSent` seul).

## 5. Tests à écrire, par lot (en plus du § 5 de la feuille de route)

- **A.**
  - Sur MariaDB à deux connexions : tâche × confirmation, tâche × copie, tâche × renouvellement, « Lever » × option ; refus × contresignature ; copie × annulation.
  - `RentalSignedContractServiceTest` : dépôt par G, refus et contresignature refusés sur une réservation abandonnée, sans e-mail ; contresignature acceptée sur CLOSED.
  - `RenterNextStepTest` : blocage ferme sans échéance ; remplacement non reçu ; correction de `testAReplacementContractToSignIsTheRenters`.
  - Rendu de `tracking.html.twig` : DS7, DS11, DS12, DS13, S5, S6.
  - Renvoi depuis Courrier d'un remplacement sans `contractSent` ; renvoi d'un document remplacé refusé ; nouvelle version refusée tant qu'une copie attend.
- **B.** Échec puis réessai de `abandonAmount`, `settleAmount` et `moveReceivable` ; interruption après le commit visible dans « À traiter » ; page de suivi d'une réservation abandonnée sans montant ni QR, avec ou sans échec de Finances.
- **C.** Les tests de N13 ; une réservation INFO_REQUESTED migrée garde sa copie et son blocage ferme.
- **E.** Un test par ligne du tableau du §2.3 (refusé ou permis, raison affichée à la place du bouton, protection contre le double envoi gardée).

## 6. Arbitrages nécessaires

Aucun. Chaque cas relevé est couvert par D1 à D12 ou réglé par une décision technique notée au §4.

## 7. Tickets séparés proposés (hors périmètre)

| # | Titre | En une ligne |
|---|---|---|
| T1 | Locations : la tâche d'expiration en lots verrouillés et reprenables | Au-delà de la correction de N1 au lot A : traiter les lots sous verrou ligne par ligne, avec reprise après interruption, sans que 200 appels à Finances allongent la fenêtre du SELECT. |
| T2 | Locations : « À traiter » pour un e-mail d'action en échec | Contrat final, contrat de remplacement ou refus de copie en échec : aujourd'hui seulement visibles dans le message flash et dans Courrier ; à faire remonter dans « À traiter » (D7 ne couvre que les messages du locataire, D12 a que Finances). |
