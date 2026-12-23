<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Config\AppClock;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Pdf\PdfCompressor;
use Core\Signature\AccountSignature;
use Core\Signature\PersonalSignatureService;
use Core\View\DateFilterExtension;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\BookingPage;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Document\CountersignedContract;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Document\PdfBeyondLimits;
use Modules\Rental\Document\PdfStructure;
use Modules\Rental\Document\PdfStructureUnreadable;
use Modules\Rental\Document\RentalDocument;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Support;

/**
 * The contract's two signatures (#708, IT-16).
 *
 * 1. The contract leaves unsigned (`RentalDocumentService`, IT-13).
 * 2. The renter signs it and sends a copy from their tracking page — a PDF,
 *    a scan or a photo: signing a PDF on an Android phone is the hard part
 *    of this whole journey, and a photo of a printed, signed sheet has to
 *    be enough. The managers are notified.
 * 3. A manager checks it and, in one gesture, either countersigns it or
 *    refuses it with a short reason the renter is sent.
 * 4. Countersigning files the renter's copy with one page added — who
 *    signed for the unit, when, their signature, and what it countersigns:
 *    the contract sent (version, date, total, SHA-256) and the file the
 *    renter sent (SHA-256) — as the contract signed by both parties, and
 *    mails it to the renter.
 *
 * **What the manager reviews is what is countersigned** (#1532). A PDF
 * copy is opened, and assembled, as its review copy: the renter's pages
 * with their annotations and filled form fields drawn in by Ghostscript
 * (`PdfCompressor::rewriteForImport()`), made once and kept
 * (`rental_documents.review_file_id`). FPDI, which assembles, imports a
 * page's content and nothing else — a signature placed with a « fill and
 * sign » tool vanished from the contract signed by both parties, and a box
 * covering « 50,00 EUR » with « 500,00 EUR » showed the manager one price
 * and countersigned the other. The file the renter sent stays on file as
 * it came. Without Ghostscript, or when it fails on the file, the review
 * copy is the pages as FPDI
 * imports them, annotations left out: the manager must have opened it,
 * and confirms it in the signature dialog, before anything is filed.
 *
 * **The manager's signature is applied here and nowhere else**: never on a
 * copy the renter has not signed, never by anyone but its owner. It comes
 * from the core (`Core\Signature`, issue #926): the signature the
 * countersigning account keeps in Mon compte, or one it traced or imported
 * in the signature dialog for this contract alone — and, when it ticked
 * « Mémoriser », kept in its account in the same transaction as the signed
 * contract, so a countersignature that fails keeps nothing. The account
 * that signed is then notified, and nobody else (issue #926, decision Q1):
 * its own trace of every document its signature went on.
 */
class RentalSignedContractService
{
    /** The notification a copy arriving raises. */
    public const NOTIFICATION = 'rental.signed_contract_received';

    /**
     * The notification the signing account receives once its signature is
     * on a contract (issue #926, decision Q1).
     */
    public const SIGNED_NOTIFICATION = 'rental.document_signed';

    /** What the renter is told when a copy is refused, at most. */
    public const MAX_REFUSAL_LENGTH = 300;

    /** What a renter may send: a PDF, or a photo or scan of the paper. */
    public const COPY_MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    /** 15 MB — a phone photo of a signed contract, with room to spare. */
    public const MAX_COPY_BYTES = 15 * 1024 * 1024;

    /**
     * 20 MB — the most a review copy, or the contract signed by both
     * parties, may weigh (#1532). It goes to the renter as an attachment,
     * and a mailbox commonly refuses more than 20 to 25 MB. A copy within
     * MAX_COPY_BYTES stays well below: re-written by Ghostscript, a PDF's
     * images are carried over as they are; a photo is re-encoded as a JPEG.
     */
    public const MAX_SIGNED_CONTRACT_BYTES = 20 * 1024 * 1024;

    /** What the added page says of a copy that answers no contract the site sent. */
    private const NO_CONTRACT = "Aucun contrat envoyé par le site ne se rattache à cette copie.";

    /** Who drew a signed copy's review copy (#1947, `rental_documents.review_source`). */
    public const REVIEW_GHOSTSCRIPT = 'ghostscript';
    public const REVIEW_BROWSER = 'browser';
    /** Both engines failed: the pages without their annotations, by the manager's choice. */
    public const REVIEW_PAGES = 'pages';
    /**
     * What `review_source` said of a file Ghostscript ran out of time on,
     * before `review_gs_timed_out` held that mark (#1995): read, never
     * written.
     */
    public const REVIEW_GHOSTSCRIPT_TIMED_OUT = 'gs_timeout';

    /**
     * What countersigning a review copy asks the manager to confirm
     * (reviewConfirmation()): the pages without their annotations, or pages
     * a browser drew.
     */
    public const CONFIRM_PAGES = 'pages';
    public const CONFIRM_BROWSER = 'browser';

    /** What the manager is told on opening a PDF only their browser can flatten (#1947). */
    private const NEEDS_BROWSER_FLATTENING = "Cette copie doit d'abord être préparée dans votre navigateur, "
        . 'avec JavaScript activé : sur la page de la réservation, cliquez sur « Ouvrir la copie reçue ».';

    /** What the manager is told when the flattening their browser sent back cannot be used (#1947). */
    private const BROWSER_REVIEW_UNUSABLE = "La copie préparée par votre navigateur n'est pas exploitable. "
        . 'Réessayez, ou contresignez la copie sans ses annotations.';

    /** What the manager is told when the copy changed under the page that prepared it (#1947). */
    private const COPY_CHANGED = 'La copie reçue a changé depuis le chargement de la page : rechargez-la.';

    /** What the manager is told when a copy cannot be made into pages to countersign. */
    private const UNREADABLE_PDF = "Ce PDF n'a pas pu être repris pour y ajouter la contresignature. Refusez la copie "
        . 'en demandant au locataire une photo ou un scan du contrat signé.';

    /** A PDF beyond CountersignedContract's limits (issue #1955), said with them. */
    private const PDF_BEYOND_LIMITS = 'Ce PDF dépasse ce que ScoutMagic reprend pour un contrat : '
        . CountersignedContract::MAX_PAGES . ' pages au plus, de 3 m de côté au plus. Refusez la copie en demandant '
        . 'au locataire le contrat seul, signé.';

    public function __construct(
        private RentalDocumentService $documents,
        private RentalDocumentRepository $documentRepository,
        private PersonalSignatureService $signatures,
        private BookingAudit $bookingAudit,
        private RentalBookingMailService $mail,
        private PdfCompressor $pdfRewriter,
        private JournalService $journal,
        private ?NotificationService $notifications = null,
        private ?ManagerRecipientResolver $recipients = null,
        /**
         * Reads the renter's tracking token, so an e-mail can link back to
         * their page. Null leaves the e-mails without the link.
         *
         * @var (\Closure(int): ?string)|null
         */
        private ?\Closure $trackingToken = null,
        /**
         * The asset's lock and its availability check (#927, chantier
         * §2.1): a copy received holds the dates firmly, a copy refused
         * holds them a few days more, and both are writes of an occupation.
         * Null leaves both unguarded — a fixture's shortcut, never a
         * screen's.
         */
        private ?RentalOccupancyGuard $occupancy = null,
        /**
         * A booking's modification in progress (#927, chantier §2.3): its
         * replacement contract is the one awaiting a copy while it is out,
         * and its countersignature applies the modification. Null leaves
         * every booking with its first contract only.
         */
        private ?RentalModificationService $modifications = null
    ) {
    }

    /** What a renter is told when their dates went to somebody else before their copy arrived. */
    public const DATES_NO_LONGER_HELD = "Vos dates ne sont plus bloquées pour vous et ne sont plus libres : "
        . "contactez l'unité avant d'envoyer votre copie signée.";

    // ── Where the contract stands ───────────────────────────────────────

    /**
     * The latest contract in force sent to the renter, or null while none
     * has gone. A replacement contract still waiting for its
     * countersignature is not it (`replacement()`).
     */
    public function sentContract(int $bookingId): ?RentalDocument
    {
        $found = null;
        foreach ($this->documentRepository->findForBooking($bookingId) as $document) {
            if ($document->type === DocumentType::CONTRACT && $document->sentAt !== null
                && $document->countsForTheBooking()
                && ($found === null || $document->version > $found->version)
            ) {
                $found = $document;
            }
        }

        return $found;
    }

    /**
     * The contract the renter is to sign now, as it was sent to them — the
     * PDF their tracking page offers to download beside the form for their
     * copy (#1945) — or null when none is.
     *
     * The same contract a copy filed now answers (`copyTarget()`), and only
     * once it has gone to the renter: a replacement contract out for
     * signature once its e-mail left (never one frozen but not received,
     * which the renter cannot sign), else the latest contract in force
     * sent — never a draft generated since, nor a version superseded. Null
     * once the contract is signed by both parties with no replacement out
     * (the renter downloads that one, `finalContract()`), and for a booking
     * refused, cancelled or expired: no copy is filed for those, and their
     * page offers nothing to sign.
     */
    public function contractToSign(RentalBooking $booking): ?RentalDocument
    {
        if ($booking->status->isAbandoned()) {
            return null;
        }
        $replacement = $this->replacementOut($booking->id);
        if ($replacement !== null) {
            return $replacement->contract?->sentAt !== null ? $replacement->contract : null;
        }
        if ($this->finalContract($booking->id) !== null) {
            return null;
        }

        return $this->sentContract($booking->id);
    }

    /** The copy waiting for a manager's answer, or null. */
    public function pendingCopy(int $bookingId): ?RentalDocument
    {
        if ($this->finalContract($bookingId) !== null) {
            return null;
        }

        return $this->latest(
            $bookingId,
            DocumentType::SIGNED_COPY,
            static fn(RentalDocument $d): bool => !$d->isRefused()
        );
    }

    /**
     * The last copy refused, for the renter's page to say why — while a
     * copy can still be sent: once the contract is signed by both parties,
     * « send another » is no longer true, on either side.
     */
    public function lastRefusedCopy(int $bookingId): ?RentalDocument
    {
        if ($this->finalContract($bookingId) !== null) {
            return null;
        }

        return $this->latest(
            $bookingId,
            DocumentType::SIGNED_COPY,
            static fn(RentalDocument $d): bool => $d->isRefused()
        );
    }

    /**
     * The contract signed by both parties — the one document the renter
     * may download from their page.
     */
    public function finalContract(int $bookingId): ?RentalDocument
    {
        return $this->latest($bookingId, DocumentType::SIGNED_CONTRACT, static fn(): bool => true);
    }

    /**
     * The booking's modification in progress with its replacement contract
     * and the copies of it (#927, chantier §2.3), or null.
     */
    public function replacement(int $bookingId): ?\Modules\Rental\Booking\ModificationProgress
    {
        return $this->modifications?->progress($bookingId);
    }

    /**
     * What a renter is told while a replacement contract has not reached
     * them — the words of the maquette of #1966, which their next step
     * echoes (`RenterNextStep`): nothing to sign until the send succeeds.
     */
    public const REPLACEMENT_NOT_RECEIVED = "Le nouveau contrat ne vous est pas encore parvenu : nous vous l'envoyons "
        . "dès que possible. Rien à signer pour l'instant.";

    /**
     * The same, once its replacement contract is generated and the project
     * frozen (`sent`) — **whether or not the e-mail left**. From then on
     * every copy answers that contract and never the one in force: a copy
     * filed against the old contract would hold the booking's dates
     * firmly, and a refusal of it would lengthen the booking's hold, for a
     * contract about to be replaced (CodeRabbit on #976). The renter, who
     * may not have received it, is kept from filing anything until they
     * have (`whyNoCopy()`).
     */
    private function replacementOut(int $bookingId): ?\Modules\Rental\Booking\ModificationProgress
    {
        $replacement = $this->replacement($bookingId);

        return $replacement !== null && $replacement->contract !== null
            && $replacement->modification->status === \Modules\Rental\Booking\ModificationStatus::SENT
            ? $replacement
            : null;
    }

    /**
     * Whether the renter may send a copy now: a contract has gone, none is
     * signed by both parties yet, none is waiting for an answer, and the
     * booking is still alive.
     */
    public function acceptsCopy(RentalBooking $booking): bool
    {
        return $this->whyNoCopy($booking) === null;
    }

    /**
     * Why the renter may not send a copy now, in words for them — null
     * when they may.
     *
     * Given the asset, it also asks whether the copy could hold the dates
     * (#927, chantier §2.1): a signed copy holds them firmly, so one sent
     * after the hold lapsed and somebody else took the week is refused
     * before its file is stored, rather than handing the same dates to two
     * renters.
     */
    public function whyNoCopy(
        RentalBooking $booking,
        ?RentalAsset $asset = null,
        ?\DateTimeImmutable $now = null
    ): ?string {
        // A replacement contract out for signature is the one a copy
        // answers (chantier §2.3). Its new dates are held by its project, so
        // nothing about the booking's own hold is asked.
        $replacement = $this->replacementOut($booking->id);
        if ($replacement !== null && $replacement->contract !== null) {
            if ($booking->status->isAbandoned()) {
                return "Aucun contrat n'attend votre signature pour le moment.";
            }
            // Its e-mail failed: the renter holds only the contract in
            // force, and a copy of THAT one must not land on the
            // replacement, nor on the contract being replaced.
            if ($replacement->contract->sentAt === null) {
                return self::REPLACEMENT_NOT_RECEIVED;
            }

            return $replacement->pendingCopy !== null
                ? 'Votre copie signée du nouveau contrat a déjà été reçue : elle est en cours de vérification.'
                : null;
        }

        if ($this->finalContract($booking->id) !== null) {
            return 'Votre contrat est déjà signé par les deux parties.';
        }
        if ($this->pendingCopy($booking->id) !== null) {
            return 'Votre copie signée a déjà été reçue : elle est en cours de vérification.';
        }
        if ($booking->status->isAbandoned() || $this->sentContract($booking->id) === null) {
            return "Aucun contrat n'attend votre signature pour le moment.";
        }
        if ($asset !== null && $this->occupancy !== null
            && !$this->occupancy->mayHoldItsDates($booking, $asset, $now ?? new \DateTimeImmutable())
        ) {
            return self::DATES_NO_LONGER_HELD;
        }

        return null;
    }

    /**
     * Refuses a new version of the contract in force — generated, or sent
     * for the first time — while a signed copy waits for an answer (#1966,
     * N6): that copy answers the version before, and the new one could
     * never be signed once it is countersigned. Only a modification
     * replaces a contract (#927, chantier §2.3).
     *
     * @throws RentalException
     */
    public function assertNoNewContractWhileACopyWaits(int $bookingId): void
    {
        if ($this->pendingCopy($bookingId) !== null) {
            throw new RentalException(
                "Une copie signée du contrat attend votre réponse : contresignez-la ou refusez-la avant qu'un "
                . 'nouveau contrat parte. Pour changer les conditions, passez par Modifications.'
            );
        }
    }

    // ── 2. The renter's copy ────────────────────────────────────────────

    /**
     * Files the copy a renter sent from their page, and tells the managers.
     *
     * **From this moment the dates are held firmly** (#927, chantier §2.1):
     * a signed copy not refused is the renter's commitment, and their dates
     * no longer lapse while the unit checks it. Taking them for good is a
     * write of an occupation, so it is decided under the asset's lock — the
     * booking read again, and its dates free of everybody else when its own
     * hold has lapsed. Nothing changes the status: confirming stays the
     * unit's decision.
     *
     * @throws RentalException when no copy is expected now
     */
    public function receiveCopy(
        RentalBooking $booking,
        RentalAsset $asset,
        int $fileId,
        ?\DateTimeImmutable $now = null
    ): RentalDocument {
        $now ??= new \DateTimeImmutable();
        $file = function () use ($booking, $asset, $fileId, $now): array {
            $current = $this->occupancy?->fresh($booking) ?? $booking;
            $refusal = $this->whyNoCopy($current, $asset, $now);
            if ($refusal !== null) {
                throw new RentalException($refusal);
            }

            [$contractId, $modificationId] = $this->copyTarget($current);
            $documentId = $this->documentRepository->create(
                $current->id,
                $fileId,
                DocumentType::SIGNED_COPY,
                1,
                false,
                null,
                null,
                RentalDocument::SOURCE_MANUAL,
                $contractId,
                $modificationId
            );

            $this->bookingAudit->record(
                $current->id,
                BookingAudit::STATUS_CHANGED,
                null,
                DocumentType::SIGNED_COPY->label(),
                $modificationId !== null
                    ? 'Copie signée du contrat de remplacement déposée par le locataire'
                    : 'Copie signée déposée par le locataire',
                null
            );

            return [$documentId, $modificationId !== null];
        };
        [$documentId, $ofReplacement] = $this->occupancy !== null
            ? $this->occupancy->onAsset($asset->id, $file)
            : $file();

        // After the commit: a notification that fails must not take the
        // copy back with it.
        $this->notifyManagers($booking, $asset, $ofReplacement);

        return $this->documentRepository->findById($documentId)
            ?? throw new RentalException("Votre copie n'a pas pu être enregistrée.");
    }

    /**
     * Files a signed copy a manager brought in — uploaded by hand, or an
     * e-mail's attachment reclassified (`$existingDocumentId`) — **through
     * the same guard as the renter's** (#927, chantier §2.1): under the
     * asset's lock, refused when it would hold dates somebody else took
     * since this booking's hold lapsed, and tied to the contract it
     * answers — the replacement contract out for signature, else the
     * contract in force. No notification: the manager is the one filing it.
     * Returns the document's id.
     *
     * @throws RentalException
     */
    public function fileCopyFromManager(
        RentalBooking $booking,
        RentalAsset $asset,
        ?int $fileId,
        ?int $existingDocumentId,
        bool $isForRenter,
        ?int $actorMemberId,
        ?\DateTimeImmutable $now = null
    ): int {
        $now ??= new \DateTimeImmutable();
        $file = function () use (
            $booking,
            $asset,
            $fileId,
            $existingDocumentId,
            $isForRenter,
            $actorMemberId,
            $now
        ): int {
            $current = $this->occupancy?->fresh($booking) ?? $booking;
            self::assertStillAlive($current);
            [$contractId, $modificationId] = $this->copyTarget($current);
            if ($modificationId === null && $this->occupancy !== null
                && !$this->occupancy->mayHoldItsDates($current, $asset, $now)
            ) {
                throw new RentalException(
                    'Les dates de cette réservation ne sont plus bloquées et sont occupées par ailleurs : '
                    . 'une copie signée ne peut plus les bloquer. Changez les dates ou refusez la demande.'
                );
            }

            $existing = $existingDocumentId !== null ? $this->documentRepository->findById($existingDocumentId) : null;
            if ($existing !== null) {
                $this->documentRepository->updateType($existing->id, DocumentType::SIGNED_COPY, $isForRenter);
                $this->documentRepository->attachToContract($existing->id, $contractId, $modificationId);
                $documentId = $existing->id;
            } else {
                $documentId = $this->documentRepository->create(
                    $current->id,
                    (int) $fileId,
                    DocumentType::SIGNED_COPY,
                    1,
                    $isForRenter,
                    null,
                    $actorMemberId,
                    RentalDocument::SOURCE_MANUAL,
                    $contractId,
                    $modificationId
                );
            }

            $this->bookingAudit->record(
                $current->id,
                BookingAudit::STATUS_CHANGED,
                $existing?->type->label(),
                DocumentType::SIGNED_COPY->label(),
                $existing !== null ? 'Document reclassé' : 'Document ajouté',
                $actorMemberId
            );

            return $documentId;
        };

        $documentId = $this->occupancy !== null ? $this->occupancy->onAsset($asset->id, $file) : $file();
        // A photo reclassified as the signed copy is encrypted now (#1733).
        $this->documents->encryptIfNowADocument($documentId);

        return $documentId;
    }

    // ── 3. The manager's answer ─────────────────────────────────────────

    /**
     * Refuses a copy with the reason the renter is sent; they may send
     * another. The copy stays on file. Returns whether the e-mail saying
     * so went out — the refusal stands either way, and the renter's page
     * says it.
     *
     * @throws RentalException
     */
    public function refuseCopy(
        RentalBooking $booking,
        RentalAsset $asset,
        int $documentId,
        string $reason,
        ?int $actorMemberId,
        \DateTimeImmutable $now
    ): bool {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RentalException('Dites au locataire pourquoi sa copie est refusée.');
        }
        if (mb_strlen($reason) > self::MAX_REFUSAL_LENGTH) {
            throw new RentalException('Le motif tient en ' . self::MAX_REFUSAL_LENGTH . ' caractères au plus.');
        }

        // Decided and written under the booking's lock: a countersignature
        // of the same copy cannot slip in between the check and the write.
        // Inside the asset's lock, and never around it (Repository\AssetLock):
        // the refusal ends the firm hold the copy gave and lengthens the
        // provisional one, which is a write of an occupation (#927, §2.1).
        $refuse = function () use ($booking, $documentId, $reason, $actorMemberId, $now): void {
            $this->documentRepository->withBookingLocked($booking->id, function () use (
                $booking,
                $documentId,
                $reason,
                $actorMemberId,
                $now
            ): void {
                // Read again under the locks: a booking abandoned since the
                // page was drawn sends no « déposez-en une autre » (#1966, N2).
                self::assertStillAlive($this->occupancy?->fresh($booking) ?? $booking);
                $copy = $this->pendingCopyOf($booking, $documentId);
                if (!$this->documentRepository->markRefused($copy->id, $reason, $now)) {
                    // Another manager answered first: one refusal, one e-mail.
                    throw new RentalException('Cette copie a déjà reçu une réponse.');
                }

                $this->bookingAudit->record(
                    $booking->id,
                    BookingAudit::STATUS_CHANGED,
                    DocumentType::SIGNED_COPY->label(),
                    'Refusée',
                    'Copie signée refusée',
                    $actorMemberId
                );

                // A copy of a replacement contract held nothing of the
                // booking's: its project holds its own dates, refused copy
                // or not (chantier §2.3).
                if ($copy->modificationId === null) {
                    $this->holdAfterRefusal($booking, $actorMemberId, $now);
                }
            });
        };
        if ($this->occupancy !== null) {
            $this->occupancy->onAsset($asset->id, $refuse);
        } else {
            $refuse();
        }

        return $this->mail->sendCopyRefused($booking, $asset, $reason, $this->tokenOf($booking));
    }

    /**
     * Countersigns a copy with the signature of the account signing — the
     * session's, already read and decoded by
     * `PersonalSignatureService::forSigning()` before any lock — files the
     * contract signed by both parties and mails it to the renter.
     *
     * When the signature was given for this contract with « Mémoriser »
     * ticked, it is kept in the account inside the booking's transaction,
     * before anything is assembled: a copy that cannot be countersigned
     * rolls the remembering back with everything else.
     *
     * @throws RentalException
     */
    public function countersign(
        RentalBooking $booking,
        RentalAsset $asset,
        int $documentId,
        AccountSignature $signature,
        ?int $actorMemberId,
        \DateTimeImmutable $now,
        bool $reviewConfirmed = false,
        ?int $expectedReviewFileId = null
    ): RentalDocument {
        // The account's own name, never a totem (issue #825); « un
        // gestionnaire » when the account has none.
        $actorName = $signature->signerName ?? 'un gestionnaire';
        $fileName = 'contrat-signe-' . $booking->reference . '.pdf';

        // The review copy, made before any lock (#1532): Ghostscript may
        // take seconds on a long scan, and nothing has to wait for it. Made
        // here only when Ghostscript draws it — otherwise the manager must
        // have prepared it first (#1947). The copy is checked again, and its
        // review read again, under the locks.
        self::assertStillAlive($booking);
        $pending = $this->pendingCopyOf($booking, $documentId);
        $pendingPath = $this->copyPath($pending);
        if (self::isPdf($pendingPath) && $this->usableReview($pending) === null) {
            $this->ghostscriptReview($booking, $pending, $pendingPath);
        }

        // Decided, assembled and filed under the booking's lock: a second
        // countersignature, or a refusal, of the same copy waits, then finds
        // it answered. Nothing is written before the signed contract itself,
        // so a copy that cannot be assembled is left exactly as it was.
        //
        // Inside the asset's lock (Repository\AssetLock): countersigning a
        // replacement contract moves the booking's dates (#927, §2.3).
        //
        // The signed PDF on disk is not part of that transaction: it is
        // remembered here and deleted if the transaction does not commit,
        // as an inventory's is (#805) — the rows go, and the bytes carry
        // the renter's name, address and both signatures.
        $writtenPath = null;
        $finalSha256 = null;
        $countersign = function () use (
            $booking,
            $asset,
            $documentId,
            $signature,
            $actorName,
            $actorMemberId,
            $now,
            $fileName,
            $reviewConfirmed,
            $expectedReviewFileId,
            &$writtenPath,
            &$finalSha256
        ): RentalDocument {
            return $this->documentRepository->withBookingLocked(
                $booking->id,
                function () use (
                    $booking,
                    $asset,
                    $documentId,
                    $signature,
                    $actorName,
                    $actorMemberId,
                    $now,
                    $fileName,
                    $reviewConfirmed,
                    $expectedReviewFileId,
                    &$writtenPath,
                    &$finalSha256
                ): RentalDocument {
                    // Read again under the locks: a cancellation that landed
                    // since the page was drawn wins (#1966, N2).
                    self::assertStillAlive($this->occupancy?->fresh($booking) ?? $booking);
                    $copy = $this->pendingCopyOf($booking, $documentId);
                    // « Signer et mémoriser » is one act: kept here, in this
                    // transaction, so that anything failing below — a file
                    // gone, a PDF that cannot be read — keeps nothing.
                    $this->signatures->rememberIfAsked($signature, $now);
                    $path = $this->copyPath($copy);
                    $review = $this->reviewToCountersign($copy, $path, $reviewConfirmed, $expectedReviewFileId);

                    // A replacement contract signs the project's terms, not the
                    // booking's: its countersignature page says those.
                    $modifications = $this->modifications;
                    $modification = $copy->modificationId !== null
                        ? $modifications?->find($booking, $copy->modificationId)
                        : null;
                    $signed = $modification !== null
                        ? $booking->withTerms(
                            $modification->arrivalDate,
                            $modification->departureDate,
                            $modification->units,
                            $modification->persons,
                            $modification->price
                        )
                        : $booking;

                    $pdf = $this->assemble(
                        $path,
                        $review,
                        $signed,
                        $asset,
                        $copy,
                        $signature->png->bytes(),
                        $actorName,
                        $now
                    );
                    $finalSha256 = hash('sha256', $pdf);
                    $final = $this->documents->attachPdf(
                        $booking,
                        $pdf,
                        DocumentType::SIGNED_CONTRACT,
                        $fileName,
                        true,
                        $actorMemberId,
                        $copy->contractDocumentId,
                        $copy->modificationId
                    );
                    $writtenPath = $this->documents->storedPath($final);

                    $this->bookingAudit->record(
                        $booking->id,
                        BookingAudit::STATUS_CHANGED,
                        DocumentType::SIGNED_COPY->label(),
                        DocumentType::SIGNED_CONTRACT->label(),
                        $modification !== null ? 'Contrat de remplacement contresigné' : 'Contrat contresigné',
                        $actorMemberId,
                        // The account that signed, the session's — not the one
                        // a member's address would resolve to.
                        $signature->accountId
                    );

                    // **The countersignature finalises the modification**, in this
                    // very transaction (chantier §2.3): no button of its own, and
                    // nothing half-applied if anything below fails.
                    if ($modification !== null) {
                        $modifications->applyOnCountersignature(
                            $modification,
                            $this->occupancy?->fresh($booking) ?? $booking,
                            $asset,
                            $actorMemberId,
                            $now
                        );
                    }

                    return $final;
                }
            );
        };
        try {
            $final = $this->occupancy !== null ? $this->occupancy->onAsset($asset->id, $countersign) : $countersign();
        } catch (\Throwable $e) {
            if ($writtenPath !== null && is_file($writtenPath)) {
                @unlink($writtenPath);
            }
            throw $e;
        }
        // The act, in the core's journal, once the contract exists: which
        // document, by which account, its SHA-256 as filed (#1532), never a
        // pixel.
        $this->signatures->recordSigning(
            $signature,
            'rental',
            DocumentType::SIGNED_CONTRACT->value,
            $final->id,
            $booking->id,
            $now,
            $finalSha256
        );
        // The signer's own trace, whatever becomes of the renter's e-mail.
        $this->notifySigner($signature, $booking, $asset, $final, $now);
        // The renter's e-mail says the booking as it now stands.
        $booking = $this->occupancy?->fresh($booking) ?? $booking;

        try {
            // Inside the try: a copy that cannot be decrypted is a send that
            // did not happen, journaled like one (issue #1733).
            $finalPath = $this->documents->readablePath($final)
                ?? throw new \RuntimeException('The signed contract could not be read back.');
            $this->mail->sendSignedContract(
                $booking,
                $asset,
                $finalPath,
                $fileName,
                $this->tokenOf($booking),
                $final->id
            );
            $this->documents->markSent($final->id, $now);
        } catch (\Throwable) {
            // Countersigned and filed either way: the renter can
            // download it from their page, and a manager can resend it
            // from Documents. The journal says it did not go.
            $this->journal->log(
                'rental',
                'rental_signed_contract_send_failed',
                'warning',
                "Le contrat signé n'a pas pu être envoyé pour " . $booking->reference,
                ['booking_id' => $booking->id]
            );
        }

        return $this->documentRepository->findById($final->id) ?? $final;
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * A refused, cancelled or expired booking files no signed copy, refuses
     * none and countersigns none (#1966, N2): each would put a renter to
     * work, or send them a contract, for a booking that no longer exists.
     * A closed one still may — a paper copy countersigned after the stay.
     * Its contract signed by both parties, if any, stays downloadable.
     *
     * @throws RentalException
     */
    private static function assertStillAlive(RentalBooking $booking): void
    {
        if ($booking->status->isAbandoned()) {
            throw new RentalException(
                'Cette réservation est ' . mb_strtolower($booking->status->label())
                . ' : sa copie signée ne se traite plus.'
            );
        }
    }

    /**
     * The renter's copy refused, the dates fall back to a provisional hold
     * — lasting at least `RentalOccupancyGuard::REFUSED_COPY_GRACE_DAYS`
     * more, capped at the start of the stay, never shortened (chantier
     * §2.1): time to send a correct copy, which holds them firmly again.
     */
    private function holdAfterRefusal(RentalBooking $booking, ?int $actorMemberId, \DateTimeImmutable $now): void
    {
        if ($this->occupancy === null) {
            return;
        }

        $current = $this->occupancy->fresh($booking);
        $before = $current->holdIsActive($now) ? $current->holdUntil : null;
        $until = $this->occupancy->holdAfterRefusedCopy($current, $now);
        if ($until === null) {
            return;
        }

        $this->bookingAudit->record(
            $current->id,
            BookingAudit::HOLD_EXTENDED,
            $before?->format('d/m/Y H:i'),
            $until->format('d/m/Y H:i'),
            'Blocage prolongé après le refus de la copie signée',
            $actorMemberId
        );
    }

    /**
     * @throws RentalException
     */
    private function pendingCopyOf(RentalBooking $booking, int $documentId): RentalDocument
    {
        $copy = $this->documentRepository->findById($documentId);
        if ($copy === null || $copy->bookingId !== $booking->id || $copy->type !== DocumentType::SIGNED_COPY) {
            throw new RentalException("Cette copie n'existe pas.");
        }
        if ($copy->isRefused()) {
            throw new RentalException('Cette copie a déjà reçu une réponse.');
        }
        if ($copy->modificationId !== null) {
            // A copy of a replacement contract is answered while its
            // project is out for signature, and only then.
            $modification = $this->modifications?->find($booking, $copy->modificationId);
            if ($modification === null || $modification->status !== \Modules\Rental\Booking\ModificationStatus::SENT) {
                throw new RentalException(
                    $modification !== null && $modification->status->isApplied()
                        ? 'Cette copie a déjà reçu une réponse.'
                        : "Cette modification n'est plus en cours : sa copie ne se contresigne plus."
                );
            }
        } elseif ($this->finalContract($booking->id) !== null) {
            throw new RentalException('Cette copie a déjà reçu une réponse.');
        }
        // Signed from a contract the booking has outgrown (#708, IT-20) —
        // a page opened before the change still posts its id. Countersigned,
        // it would file a contract « signed by both parties » on terms that
        // no longer hold, which nothing could void afterwards.
        if ($copy->isSuperseded()) {
            throw new RentalException(
                'Cette copie a été remplacée : la réservation a changé depuis. Un nouveau contrat doit partir.'
            );
        }

        return $copy;
    }

    /**
     * The renter's copy — its review copy for a PDF, the photo or scan
     * fitted on a page otherwise — and the page the unit signs on, as one
     * PDF.
     *
     * @param array{fileId: int, path: string, flattened: bool, source: ?string}|null $review
     * @throws RentalException when the copy cannot be read, or the result is too heavy to send
     */
    private function assemble(
        string $path,
        ?array $review,
        RentalBooking $booking,
        RentalAsset $asset,
        RentalDocument $copy,
        string $signature,
        string $actorName,
        \DateTimeImmutable $now
    ): string {
        $document = new CountersignedContract();
        if ($review !== null) {
            try {
                $document->addPdfPages($review['path']);
            } catch (PdfBeyondLimits $e) {
                // A review copy kept before the limits existed (#1955): the
                // message says to refuse the copy and ask for a new one.
                throw new RentalException(self::PDF_BEYOND_LIMITS, 0, $e);
            } catch (\Throwable $e) {
                // @catch-unreachable the review copy was written by CountersignedContract itself (FPDF), a
                // classic PDF this FPDI always reads; only a file altered on disk since would land here.
                throw new RentalException(self::UNREADABLE_PDF, 0, $e);
            }
        } else {
            $document->addImagePage(self::asJpeg((string) file_get_contents($path)));
        }

        $landlord = $this->documents->landlordFor($asset);
        [$terms, $contractFooter] = $this->whatIsCountersigned($copy, $booking);
        $footer = [
            'Réservation ' . $booking->reference . ' — ' . $asset->name . ', du '
                . self::frenchDate($booking->arrivalDate)
                . ' au ' . self::frenchDate($booking->departureDate) . '.',
            'Copie signée du locataire reçue le ' . $copy->createdAt->format('d/m/Y') . '.',
            ...$contractFooter,
            'Empreinte SHA-256 du fichier reçu du locataire :',
            (string) hash_file('sha256', $path),
        ];
        if ($review !== null) {
            $footer[] = $review['flattened']
                ? "Les pages qui précèdent reproduisent la copie du locataire telle qu'un écran l'affiche, "
                    . 'annotations et champs remplis compris.'
                : 'Les pages qui précèdent reproduisent la copie du locataire sans ses annotations ni ses champs '
                    . 'de formulaire : le gestionnaire les a relues et confirmées sous cette forme.';
        }

        $document->addCountersignaturePage(
            'Contresigné pour le bailleur',
            [
                'Contresigné pour ' . $landlord->name . ' par ' . $actorName . ', le ' . $now->format('d/m/Y') . '.',
                'Cette page complète le contrat signé par le locataire, ' . $booking->renterName
                    . ', qui la précède.',
                ...$terms,
            ],
            $signature,
            $footer
        );

        $pdf = $document->render();
        self::assertSendable($pdf);

        return $pdf;
    }

    /**
     * What the unit countersigns, in words for the added page (#1532): the
     * contract the copy answers — the replacement contract for a copy of
     * one — its version and the day it was sent, the total, deposit and
     * security deposit it printed (`generated_snapshot`, the figures frozen
     * at its generation, as `RentalDocumentService::billedCents()` reads
     * an invoice's), and the SHA-256 of the PDF the unit generated, as
     * filed. A copy answering no contract of the site (one signed on
     * paper, filed by a manager) says so, and the booking's total stands
     * in for the contract's.
     *
     * @return array{0: list<string>, 1: list<string>} the lines above the
     *   signature, and those of the footer
     */
    private function whatIsCountersigned(RentalDocument $copy, RentalBooking $booking): array
    {
        $contract = $copy->contractDocumentId !== null
            ? $this->documentRepository->findById($copy->contractDocumentId)
            : null;
        if ($contract === null) {
            $total = $booking->effectiveTotalCents();

            return [
                $total !== null
                    ? [self::NO_CONTRACT, 'Prix total de la réservation : ' . Support::euros($total) . '.']
                    : [self::NO_CONTRACT],
                [],
            ];
        }

        $kind = $copy->modificationId !== null ? 'Contrat de remplacement' : 'Contrat';
        $terms = [
            $kind . ' contresigné : version ' . $contract->version
                . ($contract->sentAt !== null ? ', envoyée le ' . $contract->sentAt->format('d/m/Y') : '') . '.',
        ];
        $printed = $this->documentRepository->findSnapshot($contract->id) ?? [];
        foreach (['prix_total' => 'Prix total', 'acompte' => 'Acompte', 'caution' => 'Caution'] as $key => $label) {
            $value = $printed[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $terms[] = $label . ' : ' . trim($value) . '.';
            }
        }

        $contractPath = $this->documents->readablePath($contract);

        return [
            $terms,
            [
                'Empreinte SHA-256 du contrat envoyé (version ' . $contract->version . ') :',
                $contractPath !== null ? (string) hash_file('sha256', $contractPath) : 'fichier introuvable',
            ],
        ];
    }

    // ── The review copy (#1532, #1947) ──────────────────────────────────

    /**
     * The file a manager opens to review a copy waiting for an answer
     * (#1532): its review copy for a PDF — drawn now by Ghostscript when it
     * does not exist yet and the host has it — and the file itself for a
     * photo or a scan. A PDF Ghostscript cannot draw is flattened in the
     * manager's browser instead (#1947), which this GET cannot do: the
     * manager is sent back to the page that can.
     *
     * @throws RentalException when the copy is no longer waiting, cannot be
     *         read, or must first be prepared in the browser
     */
    public function reviewFileOf(RentalBooking $booking, int $documentId): int
    {
        $prepared = $this->prepareForReview($booking, $documentId);
        if ($prepared['fileId'] === null) {
            throw new RentalException(self::NEEDS_BROWSER_FLATTENING);
        }

        return $prepared['fileId'];
    }

    /**
     * Prepares a copy for its review (#1947), and says what the page does
     * next.
     *
     * A photo or a scan is reviewed as it came: `ready`, its own file. A
     * PDF is `ready` with a usable review copy — kept from before, or drawn
     * now by Ghostscript. When Ghostscript is absent or fails, the answer is
     * `browser`: the page flattens the original with MuPDF.js and sends the
     * result to keepBrowserReview(). FPDI is never asked first to read the
     * original: a file it cannot read is exactly one the browser may still
     * flatten. Only with `$withoutAnnotations` — the manager's choice once
     * both engines failed — are the pages imported as they are, kept
     * unflattened (`REVIEW_PAGES`) and countersigned after a confirmation.
     *
     * @return array{
     *     state: 'ready'|'browser', fileId: ?int, flattened: bool, confirmation: ?string, originalFileId: int
     * }
     * @throws RentalException
     */
    public function prepareForReview(RentalBooking $booking, int $documentId, bool $withoutAnnotations = false): array
    {
        $copy = $this->pendingCopyOf($booking, $documentId);
        $path = $this->copyPath($copy);
        if (!self::isPdf($path)) {
            return [
                'state' => 'ready',
                'fileId' => $copy->fileId,
                'flattened' => true,
                'confirmation' => null,
                'originalFileId' => $copy->fileId,
            ];
        }

        // Ghostscript first, even for the last resort: the page offers it
        // after any failure, a network one included, and the pages kept
        // without their annotations are never replaced by a drawing.
        $review = $this->usableReview($copy) ?? $this->ghostscriptReview($booking, $copy, $path);
        if ($review === null && $withoutAnnotations) {
            $review = $this->keepReview(
                $booking,
                $copy,
                $this->importedPages(null, $path),
                false,
                self::REVIEW_PAGES
            );
        }
        if ($review === null) {
            return [
                'state' => 'browser',
                'fileId' => null,
                'flattened' => false,
                'confirmation' => null,
                'originalFileId' => $copy->fileId,
            ];
        }

        return [
            'state' => 'ready',
            'fileId' => $review['fileId'],
            'flattened' => $review['flattened'],
            'confirmation' => self::confirmationOf($review),
            'originalFileId' => $copy->fileId,
        ];
    }

    /**
     * Keeps the review copy the manager's browser flattened with MuPDF.js
     * (#1947), and answers it as prepareForReview() does.
     *
     * The bytes are untrusted: the page that sent them could have sent
     * anything. What is checked is what can be: the copy is still waiting
     * and is still the file the browser was given (`$originalFileId`), the
     * bytes are a PDF within the size a signed contract may weigh, they
     * carry no optional content (FPDI would show a hidden layer; the
     * worker re-writes such a file), and FPDI imports every page of them —
     * the pages kept are FPDI's own re-rendering, as for Ghostscript's
     * output. None of that proves the pages show what the renter's do: the
     * manager opens this review copy before countersigning it, and the
     * original stays beside it, untouched.
     *
     * A flattened review copy already kept — Ghostscript's, or another
     * manager's browser's — is kept rather than replaced. An unflattened
     * one (made before #1947, or the pages without their annotations) is
     * replaced: the countersignature then refuses a page that opened the
     * previous one (`$expectedReviewFileId`).
     *
     * @return array{state: 'ready', fileId: int, flattened: bool, confirmation: ?string, originalFileId: int}
     * @throws RentalException
     */
    public function keepBrowserReview(
        RentalBooking $booking,
        int $documentId,
        int $originalFileId,
        string $bytes
    ): array {
        $copy = $this->pendingCopyOf($booking, $documentId);
        if ($copy->fileId !== $originalFileId) {
            throw new RentalException(self::COPY_CHANGED);
        }
        if (!self::isPdf($this->copyPath($copy))) {
            throw new RentalException("Cette copie n'est pas un PDF : elle se relit telle qu'elle est arrivée.");
        }
        if (
            strlen($bytes) > self::MAX_SIGNED_CONTRACT_BYTES
            || !str_starts_with($bytes, '%PDF-')
            || !self::carriesNothingActive($bytes)
        ) {
            throw new RentalException(self::BROWSER_REVIEW_UNUSABLE);
        }
        // The browser's pages only where the server cannot draw its own:
        // on a host where Ghostscript draws this copy, its drawing is kept
        // and the bytes posted are not.
        $drawn = $this->usableReview($copy) ?? $this->ghostscriptReview($booking, $copy, $this->copyPath($copy));
        if ($drawn !== null && $drawn['flattened']) {
            return [
                'state' => 'ready',
                'fileId' => $drawn['fileId'],
                'flattened' => true,
                'confirmation' => self::confirmationOf($drawn),
                'originalFileId' => $copy->fileId,
            ];
        }
        try {
            $pdf = $this->importedPages($bytes);
        } catch (RentalException $e) {
            throw new RentalException(self::BROWSER_REVIEW_UNUSABLE, 0, $e);
        }
        $this->assertSamePages($this->copyPath($copy), $bytes);

        $review = $this->keepReview($booking, $copy, $pdf, true, self::REVIEW_BROWSER);
        $this->journal->log(
            'rental',
            'rental_signed_copy_flattened_in_browser',
            'info',
            "Une copie signée a été aplatie dans le navigateur du gestionnaire (MuPDF.js) : Ghostscript était "
                . 'absent ou en échec.',
            [
                'booking_id' => $copy->bookingId,
                'document_id' => $copy->id,
                'review_file_id' => $review['fileId'],
                'review_sha256' => hash_file('sha256', $review['path']) ?: null,
            ]
        );

        return [
            'state' => 'ready',
            'fileId' => $review['fileId'],
            'flattened' => $review['flattened'],
            'confirmation' => self::confirmationOf($review),
            'originalFileId' => $copy->fileId,
        ];
    }

    /**
     * What the countersignature step shows of a waiting copy (#1947),
     * without making anything: whether it is a PDF, and the review copy it
     * already has that can be countersigned — flattened, or the pages
     * without their annotations once the manager chose so. A review copy
     * made unflattened before #1947 is not one: the copy is prepared again.
     *
     * @return array{pdf: bool, reviewFileId: ?int, flattened: bool}
     */
    public function reviewState(RentalDocument $copy): array
    {
        $path = $this->documents->readablePath($copy);
        $pdf = $path !== null && self::isPdf($path);
        try {
            $review = $pdf ? $this->usableReview($copy) : null;
        } catch (RentalException) {
            // Stored but unreadable for now: not prepared again over it —
            // opening it or countersigning says what is wrong.
            $review = ['fileId' => (int) $copy->reviewFileId, 'flattened' => $copy->reviewFlattened];
        }

        return [
            'pdf' => $pdf,
            'reviewFileId' => $review !== null ? $review['fileId'] : null,
            'flattened' => $review !== null && $review['flattened'],
        ];
    }

    /**
     * What countersigning this copy asks the manager to confirm about the
     * review copy they opened (#1532, #1947), or null when nothing:
     * `CONFIRM_PAGES` for the pages without their annotations and fields,
     * which the manager chose once neither Ghostscript nor their browser
     * could draw them; `CONFIRM_BROWSER` for pages a manager's browser
     * drew — bytes the server cannot check against the renter's, which
     * another manager may have sent.
     */
    public function reviewConfirmation(RentalDocument $copy): ?string
    {
        if ($copy->reviewFileId === null || !self::isUsableReview($copy)) {
            return null;
        }

        return self::confirmationOf(['flattened' => $copy->reviewFlattened, 'source' => $copy->reviewSource]);
    }

    /**
     * What a review copy asks to be confirmed, as reviewConfirmation() says.
     *
     * @param array{flattened: bool, source: ?string} $review
     */
    private static function confirmationOf(array $review): ?string
    {
        if (!$review['flattened']) {
            return self::CONFIRM_PAGES;
        }

        return $review['source'] === self::REVIEW_BROWSER ? self::CONFIRM_BROWSER : null;
    }

    /**
     * A review copy that can be reviewed and countersigned: flattened by
     * either engine, or kept unflattened by the manager's choice. An
     * unflattened one with no source was made before #1947, when a host
     * without Ghostscript imported the pages silently: never reused.
     */
    private static function isUsableReview(RentalDocument $copy): bool
    {
        return $copy->reviewFlattened || $copy->reviewSource === self::REVIEW_PAGES;
    }

    /**
     * The usable review copy a copy has, when its file is still there.
     *
     * @return array{fileId: int, path: string, flattened: bool, source: ?string}|null
     * @throws RentalException
     */
    private function usableReview(RentalDocument $copy): ?array
    {
        return self::isUsableReview($copy) ? $this->existingReview($copy) : null;
    }

    /**
     * A review copy drawn by Ghostscript and kept, or null when the host
     * has none or it failed on this file — said in the journal then.
     *
     * @return array{fileId: int, path: string, flattened: bool, source: ?string}|null
     * @throws RentalException
     */
    private function ghostscriptReview(RentalBooking $booking, RentalDocument $copy, string $path): ?array
    {
        if (
            $copy->ghostscriptTimedOut
            || $copy->reviewSource === self::REVIEW_GHOSTSCRIPT_TIMED_OUT
            || !$this->pdfRewriter->ghostscriptAvailable()
        ) {
            return null;
        }
        $drawn = $this->pdfRewriter->rewriteForImport((string) file_get_contents($path));
        if ($drawn === null) {
            if ($this->pdfRewriter->rewriteTimedOut()) {
                $this->documentRepository->noteGhostscriptTimedOut($copy->id);
            }
            $this->noteNotFlattened($copy);

            return null;
        }

        return $this->keepReview($booking, $copy, $this->importedPages($drawn), true, self::REVIEW_GHOSTSCRIPT);
    }

    /**
     * Stores a review copy made outside every lock, then keeps it under the
     * booking's: two managers preparing the copy at once keep the first
     * flattened one, and the other's file goes. A flattened copy replaces
     * an unflattened one — the browser's, not Ghostscript's over the pages
     * the manager chose; an unflattened one replaces nothing usable. The
     * copy must still be waiting for its answer then — a countersignature,
     * a refusal or a change of the booking finished meanwhile leaves the
     * review it had alone.
     *
     * @return array{fileId: int, path: string, flattened: bool, source: ?string}
     * @throws RentalException
     */
    private function keepReview(
        RentalBooking $booking,
        RentalDocument $copy,
        string $pdf,
        bool $flattened,
        string $source
    ): array {
        $fileId = $this->documents->storeReviewCopy($pdf, 'copie-relue-' . $copy->id . '.pdf', $copy->bookingId);

        // Every file stored here ends up linked to its copy or removed: a
        // copy gone or changed meanwhile, a write that fails, or a review
        // copy another opening kept first leaves nothing behind.
        $replaced = null;
        try {
            $kept = $this->documentRepository->withBookingLocked(
                $copy->bookingId,
                function () use ($booking, $copy, $fileId, $flattened, $source, &$replaced): ?array {
                    // Still waiting for its answer, checked again: the work
                    // before this lock took seconds. A copy moved to another
                    // booking meanwhile (RentalCommunicationService) keeps
                    // the checks that need no booking.
                    $fresh = $this->documentRepository->findById($copy->id);
                    if ($fresh === null || $fresh->type !== DocumentType::SIGNED_COPY || $fresh->isRefused()) {
                        throw new RentalException("Cette copie n'existe pas.");
                    }
                    if ($fresh->bookingId === $booking->id) {
                        $fresh = $this->pendingCopyOf($booking, $copy->id);
                    } elseif ($fresh->isSuperseded() || $this->finalContract($fresh->bookingId) !== null) {
                        throw new RentalException('Cette copie a déjà reçu une réponse.');
                    }
                    if ($fresh->fileId !== $copy->fileId) {
                        throw new RentalException(self::COPY_CHANGED);
                    }
                    $theirs = $this->usableReview($fresh);
                    // Ghostscript's drawing, begun before the manager chose
                    // the pages without their annotations, does not replace
                    // them: a form that never saw it, which posts no review
                    // id, would countersign it unseen.
                    $chosenOnThePage = $source === self::REVIEW_GHOSTSCRIPT
                        && $fresh->reviewSource === self::REVIEW_PAGES;
                    if ($theirs !== null && ($theirs['flattened'] || !$flattened || $chosenOnThePage)) {
                        return $theirs;
                    }
                    // The file was stored for the booking the copy had when
                    // it was read; setReview() hands it to the booking the
                    // copy has now, in the same statement that links it —
                    // a copy moved in between (RentalCommunicationService)
                    // must not leave it readable by the booking it left.
                    $this->documentRepository->setReview($copy->id, $fileId, $flattened, $source);
                    $replaced = $fresh->reviewFileId;

                    return null;
                }
            );
        } catch (\Throwable $e) {
            $this->documents->discardUnusedUpload($fileId);
            throw $e;
        }
        if ($kept !== null) {
            $this->documents->discardUnusedUpload($fileId);

            return $kept;
        }
        // The review copy this one replaces — gone, unflattened, or made
        // before #1947 — goes with its row.
        if ($replaced !== null && $replaced !== $fileId) {
            $this->documents->discardUnusedUpload($replaced);
        }

        return [
            'fileId' => $fileId,
            'path' => (string) $this->documents->readableFilePath($fileId),
            'flattened' => $flattened,
            'source' => $source,
        ];
    }

    /**
     * The review copy a copy has, when its file is still there.
     *
     * @return array{fileId: int, path: string, flattened: bool, source: ?string}|null
     */
    private function existingReview(RentalDocument $copy): ?array
    {
        if ($copy->reviewFileId === null) {
            return null;
        }
        $path = $this->documents->readableFilePath($copy->reviewFileId);
        if ($path === null && $this->documents->hasStoredFile($copy->reviewFileId)) {
            // There, but unreadable (a key or disk refusal): replacing it
            // would discard the review the manager may already have opened.
            throw new RentalException(
                "La copie de relecture n'a pas pu être relue. Réessayez plus tard ou contactez un administrateur."
            );
        }

        return $path !== null
            ? [
                'fileId' => $copy->reviewFileId,
                'path' => $path,
                'flattened' => $copy->reviewFlattened,
                'source' => $copy->reviewSource,
            ]
            : null;
    }

    /**
     * The review copy a countersignature assembles, under the locks: the
     * usable one kept — drawn by Ghostscript before them, or prepared when
     * the manager opened the copy. It must be the one the manager's page
     * opened (`$expectedReviewFileId`, when the page says), so a review copy
     * replaced meanwhile — a browser's flattening of a copy another manager
     * had opened unflattened — is never signed unseen. Unflattened, it is
     * countersigned only once confirmed, as is one a browser drew. Null for
     * a photo or a scan.
     *
     * @return array{fileId: int, path: string, flattened: bool, source: ?string}|null
     * @throws RentalException
     */
    private function reviewToCountersign(
        RentalDocument $copy,
        string $path,
        bool $confirmed,
        ?int $expectedReviewFileId
    ): ?array {
        if (!self::isPdf($path)) {
            return null;
        }
        $review = $this->usableReview($copy);
        if ($review === null) {
            throw new RentalException(
                $copy->reviewFileId !== null
                    ? 'Cette copie doit être préparée à nouveau : ouvrez-la, relisez-la, puis contresignez-la.'
                    : "Ouvrez d'abord la copie reçue : vous contresignez la copie telle qu'elle s'affiche alors."
            );
        }
        // A review copy the manager's browser made, or the pages without
        // their annotations, is countersigned only from the page that
        // opened it: a form loaded before it was prepared carries no id.
        // Ghostscript's is the server's own drawing of the original, made
        // by countersign() itself where nobody opened it.
        $boundToThePage = in_array($copy->reviewSource, [self::REVIEW_BROWSER, self::REVIEW_PAGES], true);
        if (
            ($expectedReviewFileId === null && $boundToThePage)
            || ($expectedReviewFileId !== null && $expectedReviewFileId !== $review['fileId'])
        ) {
            throw new RentalException(
                "La copie à contresigner a changé depuis que vous l'avez ouverte : rechargez la page, rouvrez-la et "
                    . 'relisez-la avant de signer.'
            );
        }
        $confirmation = self::confirmationOf($review);
        if ($confirmation !== null && !$confirmed) {
            throw new RentalException(
                $confirmation === self::CONFIRM_BROWSER
                    ? "Confirmez avoir ouvert la copie préparée par votre navigateur et l'avoir comparée à la "
                        . "copie reçue : c'est elle qui sera contresignée."
                    : "Confirmez avoir relu la copie telle qu'elle sera contresignée : ni le serveur ni votre "
                        . "navigateur n'ont pu y dessiner ses annotations et ses champs remplis, qui n'y figurent pas."
            );
        }

        return $review;
    }

    /**
     * Pages imported by FPDI, from bytes or from a file.
     *
     * @throws RentalException
     */
    private function importedPages(?string $bytes, ?string $path = null): string
    {
        $temporary = null;
        if ($bytes !== null) {
            $temporary = tempnam(sys_get_temp_dir(), 'rental-copy-');
            if ($temporary === false || file_put_contents($temporary, $bytes) === false) {
                if (is_string($temporary)) {
                    @unlink($temporary);
                }
                throw new RentalException(self::UNREADABLE_PDF);
            }
            $path = $temporary;
        }

        try {
            $pages = new CountersignedContract();
            $pages->addPdfPages((string) $path);
            $pdf = $pages->render();
        } catch (PdfBeyondLimits $e) {
            throw new RentalException(self::PDF_BEYOND_LIMITS, 0, $e);
        } catch (\Throwable $e) {
            // A PDF FPDI's free parser refuses — the compressed
            // cross-references of a phone's scanner — that Ghostscript did
            // not re-write.
            throw new RentalException(self::UNREADABLE_PDF, 0, $e);
        } finally {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
        }
        self::assertSendable($pdf);

        return $pdf;
    }

    /**
     * How far a page's side may move between the original and the
     * browser's copy, in points (issue #1955): rounding of a box written
     * again, never a different paper size (A4 and Letter differ by 17).
     */
    private const PAGE_SIZE_TOLERANCE = 1.0;

    /**
     * The browser's pages are as many as the original's, and each of the
     * same size, where FPDI can read the original: a worker that dropped,
     * added or resized a page, or a POST made without one, is refused. An
     * original FPDI cannot read — why Ghostscript was needed — is not
     * compared, and the manager's comparison remains. Neither check says
     * the pages show the same thing: that is what the manager compares.
     *
     * @throws RentalException
     */
    private function assertSamePages(string $originalPath, string $copy): void
    {
        try {
            $original = PdfStructure::pageSizesOf(
                (string) file_get_contents($originalPath),
                CountersignedContract::MAX_PAGES
            );
        } catch (PdfStructureUnreadable) {
            // FPDI cannot read the original — the case the browser exists
            // for. The copy's own count and sides were limited when FPDI
            // re-imported it (CountersignedContract); nothing compares it
            // with an original nobody here can read.
            return;
        } catch (PdfBeyondLimits $e) {
            throw new RentalException(self::PDF_BEYOND_LIMITS, 0, $e);
        }
        try {
            $sizes = PdfStructure::pageSizesOf($copy);
        } catch (PdfStructureUnreadable $e) {
            throw new RentalException(self::BROWSER_REVIEW_UNUSABLE, 0, $e);
        }
        if (count($sizes) !== count($original)) {
            throw new RentalException(
                "La copie préparée par votre navigateur n'a pas le même nombre de pages que la copie reçue. "
                    . 'Réessayez, ou contresignez la copie sans ses annotations.'
            );
        }
        foreach ($original as $index => [$width, $height]) {
            if (
                abs($sizes[$index][0] - $width) > self::PAGE_SIZE_TOLERANCE
                || abs($sizes[$index][1] - $height) > self::PAGE_SIZE_TOLERANCE
            ) {
                throw new RentalException(
                    'La page ' . ($index + 1) . " de la copie préparée par votre navigateur n'a pas les dimensions "
                        . 'de celle de la copie reçue. Réessayez, ou contresignez la copie sans ses annotations.'
                );
            }
        }
    }

    /**
     * Whether the browser's copy carries none of what a flattened copy
     * must not (PdfStructure::activeEntriesOf()): layers, a form, actions,
     * scripts, attached files, annotations. A copy FPDI's parser cannot
     * read is not taken for a clean one, and one beyond
     * CountersignedContract::MAX_PAGES is refused with the limits named
     * before any of its pages is read.
     *
     * @throws RentalException beyond the page limit
     */
    private static function carriesNothingActive(string $bytes): bool
    {
        try {
            return PdfStructure::activeEntriesOf($bytes, CountersignedContract::MAX_PAGES) === [];
        } catch (PdfStructureUnreadable) {
            return false;
        } catch (PdfBeyondLimits $e) {
            throw new RentalException(self::PDF_BEYOND_LIMITS, 0, $e);
        }
    }

    /**
     * Ghostscript is there and failed on this copy: said in the journal,
     * ids only, so a host where it always fails is noticed.
     */
    private function noteNotFlattened(RentalDocument $copy): void
    {
        $this->journal->log(
            'rental',
            'rental_signed_copy_not_flattened',
            'warning',
            "Ghostscript n'a pas pu dessiner les annotations d'une copie signée : elle est relue et "
                . 'contresignée sans elles, après confirmation.',
            ['booking_id' => $copy->bookingId, 'document_id' => $copy->id]
        );
    }

    /**
     * @throws RentalException
     */
    private function copyPath(RentalDocument $copy): string
    {
        return $this->documents->readablePath($copy) ?? throw new RentalException(
            'Le fichier de cette copie est introuvable. Demandez-en une autre au locataire.'
        );
    }

    private static function isPdf(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = fread($handle, 5);
        fclose($handle);

        return $head === '%PDF-';
    }

    /**
     * @throws RentalException
     */
    private static function assertSendable(string $pdf): void
    {
        if (strlen($pdf) > self::MAX_SIGNED_CONTRACT_BYTES) {
            throw new RentalException(
                'Cette copie donnerait un contrat de plus de ' . intdiv(self::MAX_SIGNED_CONTRACT_BYTES, 1024 * 1024)
                    . ' Mo, trop lourd à envoyer par e-mail. Refusez-la en demandant au locataire un scan plus léger.'
            );
        }
    }

    /**
     * A photo or scan re-encoded as JPEG, the one image format every PDF
     * reader shows the same way.
     *
     * @throws RentalException
     */
    private static function asJpeg(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RentalException(
                "Cette copie n'a pas pu être lue. Refusez-la en demandant au locataire un PDF ou une photo JPEG."
            );
        }

        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private function notifyManagers(RentalBooking $booking, RentalAsset $asset, bool $ofReplacement = false): void
    {
        if ($this->notifications === null || $this->recipients === null) {
            return;
        }

        try {
            $recipients = $this->recipients->recipientsFor($asset->id, 'copie signée reçue');
            if ($recipients === []) {
                return;
            }

            // The asset and the reference, never the renter (#708, IT-05).
            // A replacement contract is countersigned on Documents, beside
            // the contract in force (#927, chantier §2.4).
            $this->notifications->dispatch(self::NOTIFICATION, $recipients, [
                'title' => 'Contrat signé reçu — ' . $asset->name,
                'body' => $ofReplacement
                    ? 'La copie signée du contrat de remplacement de ' . $booking->reference
                        . ' attend votre contresignature.'
                    : 'La copie signée de ' . $booking->reference . ' attend votre contresignature.',
                'url' => '/mes-locations/' . rawurlencode($asset->slug) . '/reservations/' . $booking->id
                    . ($ofReplacement ? '/documents' : ''),
            ]);
        } catch (\Throwable $e) {
            // The booking's page still shows the copy; a failed
            // notification must not surface to the renter as their problem —
            // but nobody was told, and that is said (#1221).
            $this->noteManagerNotificationFailure($e, $booking);
        }
    }

    /**
     * The journal line of managers who could not be told of a copy — and,
     * should the journal fail too, the server's log instead: this runs after
     * the copy is stored, and an error escaping here would turn a received
     * copy into an error page for the renter. The kind of failure and the
     * booking, never a name or an address.
     */
    private function noteManagerNotificationFailure(\Throwable $e, RentalBooking $booking): void
    {
        $cause = (new \ReflectionClass($e))->getShortName();
        try {
            $this->journal->log(
                'rental',
                'rental_manager_notification_failed',
                'warning',
                'Les gestionnaires n\'ont pas pu être prévenus d\'une copie signée reçue (' . $cause . ').',
                ['booking_id' => $booking->id]
            );
        } catch (\Throwable $journalError) {
            error_log(sprintf(
                'ScoutMagic: managers could not be told of a signed copy (%s) and neither could the journal (%s):'
                    . ' booking #%d',
                $cause,
                $journalError::class,
                $booking->id
            ));
        }
    }

    /**
     * Tells the account that signed — that account alone, never the
     * managers a member's address would resolve to — which document its
     * signature went on and when, with a link to the booking's Documents
     * page, which holds it (issue #926, decision Q1). The asset, the
     * reference and the time: no renter, no tracking link, no file.
     *
     * Not dispatched as the actor's own action on purpose: a notification
     * whose actor is its recipient gets no push and no e-mail, and the
     * whole point of this one is to reach the signer's devices, so that a
     * signature applied from a session they did not hold does not go
     * unseen. A dispatch that fails is journaled with ids only, and changes
     * nothing of the countersignature, which is committed by then.
     */
    private function notifySigner(
        AccountSignature $signature,
        RentalBooking $booking,
        RentalAsset $asset,
        RentalDocument $final,
        \DateTimeImmutable $now
    ): void {
        if ($this->notifications === null) {
            return;
        }

        $replacement = $final->modificationId !== null;
        $at = DateFilterExtension::datetimeFr($now->setTimezone(AppClock::zone()));
        $bookingUrl = '/mes-locations/' . rawurlencode($asset->slug) . '/reservations/' . $booking->id;

        try {
            $this->notifications->dispatch(
                self::SIGNED_NOTIFICATION,
                [['userAccountId' => $signature->accountId, 'memberId' => null]],
                [
                    'title' => ($replacement ? 'Contrat de remplacement signé' : 'Contrat signé')
                        . ' — ' . $asset->name,
                    'body' => 'Vous avez contresigné ' . ($replacement ? 'le contrat de remplacement' : 'le contrat')
                        . ' de ' . $booking->reference . ' avec votre signature, le ' . $at
                        . '. Il est rangé dans les Documents de la réservation.',
                    'url' => BookingPage::DOCUMENTS->url($bookingUrl),
                ]
            );
        } catch (\Throwable $e) {
            $this->noteSignerNotificationFailure($e, $signature, $booking, $final);
        }
    }

    /**
     * The journal line of a signer notification that failed — and, should
     * the journal fail too, the server's log instead: this runs after the
     * commit, before the renter's e-mail, and an error escaping here would
     * keep the renter from receiving a contract that is signed.
     */
    private function noteSignerNotificationFailure(
        \Throwable $e,
        AccountSignature $signature,
        RentalBooking $booking,
        RentalDocument $final
    ): void {
        $cause = (new \ReflectionClass($e))->getShortName();
        try {
            $this->journal->log(
                'rental',
                'rental_signer_notification_failed',
                'warning',
                "La notification au signataire d'un contrat n'a pas pu être créée (" . $cause . ').',
                ['booking_id' => $booking->id, 'document_id' => $final->id],
                $signature->accountId
            );
        } catch (\Throwable $journalError) {
            error_log(sprintf(
                'ScoutMagic: a signer notification failed (%s) and so did its journal line (%s):'
                    . ' booking #%d, document #%d',
                $cause,
                $journalError::class,
                $booking->id,
                $final->id
            ));
        }
    }

    /**
     * The contract a copy filed now answers, and the modification it
     * belongs to: the replacement contract out for signature, else the
     * contract in force (null when none was sent — a copy of a contract
     * signed on paper).
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function copyTarget(RentalBooking $booking): array
    {
        $replacement = $this->replacementOut($booking->id);
        if ($replacement !== null && $replacement->contract !== null) {
            return [$replacement->contract->id, $replacement->modification->id];
        }

        return [$this->sentContract($booking->id)?->id, null];
    }

    private function tokenOf(RentalBooking $booking): ?string
    {
        return $this->trackingToken !== null ? ($this->trackingToken)($booking->id) : null;
    }

    /**
     * @param \Closure(RentalDocument): bool $keep
     */
    private function latest(int $bookingId, DocumentType $type, \Closure $keep): ?RentalDocument
    {
        $found = null;
        foreach ($this->documentRepository->findForBooking($bookingId) as $document) {
            // A document the booking has outgrown is on file, and nothing
            // else (#708, IT-20); one of a modification still out for
            // signature is its project's, not yet the booking's (#927).
            if ($document->type === $type && $document->countsForTheBooking() && $keep($document)
                && ($found === null || $document->id > $found->id)
            ) {
                $found = $document;
            }
        }

        return $found;
    }

    private static function frenchDate(string $isoDate): string
    {
        return \Core\Service\DateInput::iso($isoDate)?->format('d/m/Y') ?? $isoDate;
    }
}
