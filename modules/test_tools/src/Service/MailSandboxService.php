<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Service;

use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use Modules\TestTools\Repository\CapturedEmailRepository;

/**
 * The mail sandbox's business layer (ARCHITECTURE.md §8.63): the arm
 * switch, the browsable list, and the raw message a detail page shows.
 *
 * Nothing here touches $_POST or $_SESSION — the Controller reads the
 * request, this class decides.
 */
class MailSandboxService
{
    public const MODULE_ID = 'test_tools';

    /** The arm switch. Registered non-editable, toggled only from here. */
    public const SETTING_ARMED = 'mail_capture_armed';

    /**
     * The exception by category: whether the sign-in link still leaves the
     * server while everything else is captured. Registered non-editable and
     * toggled only from here, exactly like the arm switch — it changes what
     * does and does not reach a real inbox. Independent of the allowed
     * recipients (issue #1702), which are the exception by address.
     */
    public const SETTING_DELIVER_MAGIC_LINKS = 'mail_capture_deliver_magic_links';

    /** How many captured messages are kept — see purge() below. */
    public const SETTING_RETENTION = 'mail_capture_retention';

    public const DEFAULT_RETENTION = 500;

    /**
     * The word an operator has to type to empty the sandbox by hand.
     * French, because it is UI text the operator reads and retypes; the
     * comparison is server-side and exact (§8.18's danger-zone pattern).
     */
    public const CONFIRMATION_WORD = 'EFFACER';

    /**
     * How many addresses the allowed-recipient list may hold (issue #1702).
     * A test installation needs a handful of inboxes the team controls; a
     * list long enough to approach a mailing list has stopped being one.
     */
    public const MAX_ALLOWED_RECIPIENTS = 50;

    /** RFC 5321's limit on a forward path, which is what an address must fit in. */
    private const MAX_ADDRESS_LENGTH = 254;

    /**
     * @param AllowedRecipientRepository|null $allowedRecipients The
     *   allowed-recipient list. Nullable for the callers that never touch
     *   it (the retention purge); reading it without one answers an empty
     *   list, and saving without one is refused.
     */
    public function __construct(
        private CapturedEmailRepository $repository,
        private SettingService $settingService,
        private EncryptedFileStorageService $fileStorage,
        private JournalService $journalService,
        private ?AllowedRecipientRepository $allowedRecipients = null
    ) {
    }

    /**
     * The addresses that still receive their mail while the capture is
     * armed, in the order the dialog lists them.
     *
     * @return list<string>
     */
    public function allowedRecipients(): array
    {
        return $this->allowedRecipients?->addresses() ?? [];
    }

    /**
     * The same list for the page, or null when it cannot be read — a row
     * whose ciphertext no longer decrypts, a key that changed. The page
     * must still open then: the capture switch and the sign-in-link
     * setting are on it, and so is the one way to replace the damaged
     * list. Sending is unaffected meanwhile: CaptureTransport matches
     * recipients on the blind index and never decrypts, so a damaged
     * address still lets its own mail through — the list stays in force,
     * it just cannot be shown. Saving it again re-encrypts every row.
     *
     * @return list<string>|null
     */
    public function readableAllowedRecipients(): ?array
    {
        try {
            return $this->allowedRecipients();
        } catch (\Throwable) {
            return null;
        }
    }

    public function allowedRecipientCount(): int
    {
        return $this->allowedRecipients?->count() ?? 0;
    }

    /**
     * Replaces the whole allowed-recipient list with $submitted, or changes
     * nothing and says why.
     *
     * One decision for the whole list, as the dialog's « Enregistrer »
     * promises: a single invalid line refuses the save outright rather
     * than keeping the valid half, because an operator who reads « liste
     * enregistrée » must be looking at exactly the list now in force.
     *
     * Journaled at `security`, like the two switches above it: the list
     * decides which real inboxes the captured site can still reach. The
     * entry carries the two counts and the account, never an address.
     *
     * @param array<array-key, mixed> $submitted
     * @return list<string> The errors, in French; empty when the list was saved.
     */
    public function saveAllowedRecipients(array $submitted, ?int $userId = null): array
    {
        if ($this->allowedRecipients === null) {
            throw new \LogicException('MailSandboxService was built without the allowed-recipient repository.');
        }

        ['addresses' => $addresses, 'errors' => $errors] = self::normalizedRecipients($submitted);
        if ($errors !== []) {
            return $errors;
        }

        $change = $this->allowedRecipients->replaceAll($addresses);
        if ($change === null) {
            return ['La liste est en cours de modification par ailleurs. Réessayez dans un instant.'];
        }

        $this->journalService->log(
            self::MODULE_ID,
            'mail_capture_allowed_recipients_saved',
            'security',
            'Destinataires autorisés du bac à sable modifiés : ' . $change['added'] . ' ajoutée(s), '
                . $change['removed'] . ' retirée(s), ' . count($addresses) . ' au total.',
            ['added' => $change['added'], 'removed' => $change['removed'], 'total' => count($addresses)],
            $userId
        );

        return [];
    }

    /**
     * Validates and normalises a submitted list: blank lines dropped,
     * every address trimmed and lower-cased the way every blind index in
     * this codebase spells it (EncryptionService::normalizeEmailForIndex()),
     * duplicates and malformed addresses reported, the size bounded.
     *
     * Strict on purpose. An exact address, nothing else — no wildcard, no
     * bare domain, no pattern: `filter_var()` refuses all three, and it
     * refuses a non-ASCII address too, which is what keeps an
     * internationalised domain (whose envelope form PHPMailer only decides
     * at send time) from ever matching.
     *
     * @param array<array-key, mixed> $submitted
     * @return array{addresses: list<string>, errors: list<string>}
     */
    public static function normalizedRecipients(array $submitted): array
    {
        $addresses = [];
        $errors = [];

        foreach ($submitted as $value) {
            if (!is_string($value)) {
                $errors[] = 'La liste envoyée est mal formée.';
                continue;
            }

            $normalized = EncryptionService::normalizeEmailForIndex($value);
            if ($normalized === '') {
                continue;
            }

            // `*`, `?` and `%` are legal in a local part, and nothing here
            // would ever read them as a pattern — but an operator who typed
            // `*@exemple.be` meant one, and accepting it would let them
            // believe a whole domain is allowed when only that literal
            // address is.
            if (
                strlen($normalized) > self::MAX_ADDRESS_LENGTH
                || strpbrk($normalized, '*?%') !== false
                || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false
            ) {
                $errors[] = '« ' . mb_substr(trim($value), 0, 80) . ' » n\'est pas une adresse e-mail valide.';
                continue;
            }

            if (in_array($normalized, $addresses, true)) {
                $errors[] = '« ' . $normalized . ' » figure deux fois dans la liste.';
                continue;
            }

            $addresses[] = $normalized;
        }

        if (count($addresses) > self::MAX_ALLOWED_RECIPIENTS) {
            $errors[] = 'La liste ne peut pas dépasser ' . self::MAX_ALLOWED_RECIPIENTS . ' adresses.';
        }

        sort($addresses, SORT_STRING);

        return ['addresses' => array_values(array_unique($addresses)), 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Whether capture is armed right now.
     *
     * Static so the composition root can ask the question before any of
     * this module's services exist — it has to decide whether to inject the
     * transport into MailService, and that happens long before a route is
     * ever resolved.
     */
    public static function isArmed(SettingService $settingService): bool
    {
        return (string) ($settingService->get(self::SETTING_ARMED, self::MODULE_ID) ?? '0') === '1';
    }

    public function armed(): bool
    {
        return self::isArmed($this->settingService);
    }

    /**
     * Whether a sign-in link is exempted from the capture right now.
     *
     * Static for the same reason as isArmed(): the composition root has to
     * answer it before any of this module's services exist.
     *
     * The exemption exists because the sandbox otherwise deadlocks the
     * installation it is meant to make testable — armed, the sign-in
     * e-mail lands on the sandbox page instead of in an inbox, so nobody
     * can sign in to the site being tested. It says nothing on its own:
     * with the capture disarmed, every e-mail leaves anyway.
     */
    public static function deliversMagicLinks(SettingService $settingService): bool
    {
        return (string) ($settingService->get(self::SETTING_DELIVER_MAGIC_LINKS, self::MODULE_ID) ?? '0') === '1';
    }

    public function magicLinksDelivered(): bool
    {
        return self::deliversMagicLinks($this->settingService);
    }

    /**
     * Lets sign-in links through, or captures them like everything else.
     *
     * Journaled at level `security` in both directions, for the same
     * reason as the arm switch: it decides whether a live sign-in link
     * reaches a real inbox. No address ever appears in the entry.
     */
    public function setMagicLinksDelivered(bool $delivered, ?int $userId = null): void
    {
        // setInternal(), like the arm switch: registered non-editable so it
        // never renders as a row on Configuration > Paramètres.
        $this->settingService->setInternal(
            self::SETTING_DELIVER_MAGIC_LINKS,
            $delivered ? '1' : '0',
            self::MODULE_ID
        );

        $this->journalService->log(
            self::MODULE_ID,
            $delivered ? 'mail_capture_magic_links_delivered' : 'mail_capture_magic_links_captured',
            'security',
            $delivered
                ? 'Liens de connexion exemptés de la capture : ils repartent vers leur destinataire.'
                : 'Liens de connexion à nouveau capturés, sauf vers un destinataire autorisé.',
            [],
            $userId
        );
    }

    /**
     * Arms or disarms the capture.
     *
     * Journaled at level `security` every single time, in both directions:
     * this switch changes the sending behaviour of the whole site, and an
     * operator finding no mail arriving needs the journal to say when it
     * was turned on and by whom. No address ever appears in the entry.
     */
    public function setArmed(bool $armed, ?int $userId = null): void
    {
        // setInternal(), not set(): the switch is deliberately registered
        // non-editable so it never renders as a row on Configuration >
        // Paramètres. It is toggled here and only here.
        $this->settingService->setInternal(self::SETTING_ARMED, $armed ? '1' : '0', self::MODULE_ID);

        $this->journalService->log(
            self::MODULE_ID,
            $armed ? 'mail_capture_armed' : 'mail_capture_disarmed',
            'security',
            $armed
                ? 'Capture des e-mails sortants activée : seuls les e-mails autorisés quittent encore le serveur.'
                : 'Capture des e-mails sortants désactivée : les messages repartent normalement.',
            [],
            $userId
        );
    }

    /**
     * @param array<int, int>|null $ids restrict to these ids (a body search's result)
     * @return array<int, CapturedEmail>
     */
    public function page(
        int $limit,
        int $offset,
        ?string $subject = null,
        ?string $recipient = null,
        ?array $ids = null
    ): array {
        return $this->repository->findPage($limit, $offset, $subject, $recipient, $ids);
    }

    /**
     * @param array<int, int>|null $ids
     */
    public function count(?string $subject = null, ?string $recipient = null, ?array $ids = null): int
    {
        return $this->repository->countAll($subject, $recipient, $ids);
    }

    public function find(int $id): ?CapturedEmail
    {
        return $this->repository->findById($id);
    }

    /**
     * The stored raw RFC 5322 message, or null when assembly had failed and
     * there is nothing to show.
     */
    public function rawMessage(CapturedEmail $email): ?string
    {
        return $this->retrieve($email->mimeFileId);
    }

    /**
     * The message's own HTML half, or null when it had none.
     *
     * Stored at capture time straight off the PHPMailer instance, so
     * nothing here parses MIME. The caller renders it inside a sandboxed
     * iframe and never inline — see the detail template.
     */
    public function htmlBody(CapturedEmail $email): ?string
    {
        return $this->retrieve($email->bodyHtmlFileId);
    }

    /** The message's plain-text half, or null when it had none. */
    public function textBody(CapturedEmail $email): ?string
    {
        return $this->retrieve($email->bodyTextFileId);
    }

    /**
     * The message's header block: everything up to the first empty line of
     * the raw message.
     *
     * A split on the header/body separator RFC 5322 defines, not a parser —
     * no folding is unfolded, no field is interpreted, nothing is looked
     * up. The tab shows the headers exactly as the library wrote them.
     */
    public function headers(CapturedEmail $email): ?string
    {
        $message = $this->rawMessage($email);
        if ($message === null) {
            return null;
        }

        foreach (["\r\n\r\n", "\n\n"] as $separator) {
            $position = strpos($message, $separator);
            if ($position !== false) {
                return substr($message, 0, $position);
            }
        }

        // A message with no body at all is all headers.
        return $message;
    }

    /**
     * The ids of the retained messages whose plain-text body contains
     * $needle, scanned newest first and **bounded**.
     *
     * Every body is encrypted at rest, so there is no index to search and
     * no LIKE to push down: each candidate has to be read and decrypted.
     * The bound is what keeps that affordable, and it is stated in the
     * interface rather than hidden — a search that quietly stopped looking
     * would be worse than one that says where it stopped.
     *
     * @return array<int, int>
     */
    public function searchBodies(string $needle, int $bound): array
    {
        $needle = trim($needle);
        if ($needle === '') {
            return [];
        }

        $matches = [];
        foreach ($this->repository->findRecentIds($bound) as $id) {
            $email = $this->repository->findById($id);
            if ($email === null) {
                continue;
            }

            foreach ([$this->textBody($email), $this->htmlBody($email)] as $body) {
                if ($body !== null && mb_stripos($body, $needle) !== false) {
                    $matches[] = $id;
                    continue 2;
                }
            }
        }

        return $matches;
    }

    private function retrieve(?int $fileId): ?string
    {
        if ($fileId === null) {
            return null;
        }

        try {
            return $this->fileStorage->retrieve($fileId);
        } catch (\RuntimeException) {
            // The row outlived its file (a manual deletion, a restored
            // backup). The sandbox says so rather than erroring out.
            return null;
        }
    }

    /**
     * Deletes a captured message: its metadata rows AND every encrypted
     * file they reference, never one without the other.
     *
     * The files go first: a run interrupted between the two leaves a row
     * pointing at a file that is gone (a detail page that says so, and
     * which the next purge removes anyway), never a file no row references
     * and nothing will ever delete again.
     *
     * A file the disk will not release (issue #1705) does not stop the
     * message: tryDelete() keeps its record, locked, and the row goes — a
     * purge that stopped on it would stay on the same message at the head
     * of the queue on every run, and an emptying would skip its journal
     * entry.
     */
    public function delete(int $id): void
    {
        foreach ($this->repository->findFileIds($id) as $fileId) {
            $this->fileStorage->tryDelete($fileId);
        }

        $this->repository->delete($id);
    }

    /**
     * How many captured messages this installation keeps.
     *
     * A non-numeric or non-positive setting falls back to the default
     * rather than disabling retention: "0" typed into the field must not
     * silently mean "keep everything for ever".
     */
    public function retentionLimit(): int
    {
        $configured = (int) ($this->settingService->get(self::SETTING_RETENTION, self::MODULE_ID) ?? 0);

        return $configured > 0 ? $configured : self::DEFAULT_RETENTION;
    }

    /**
     * Drops everything past the retention limit, **oldest first**, up to
     * $maxPerRun messages. Returns how many were deleted.
     *
     * Bounded by count rather than by age on purpose (see
     * Modules\TestTools\Task\PurgeCapturedEmailsHandler).
     */
    public function purge(int $maxPerRun): int
    {
        $deleted = 0;
        foreach ($this->repository->findIdsBeyond($this->retentionLimit(), $maxPerRun) as $id) {
            $this->delete($id);
            $deleted++;
        }

        return $deleted;
    }

    /**
     * Empties the sandbox: every captured message, and every encrypted
     * file any of them references. Returns how many were deleted.
     *
     * Journaled at `security`, like the arm switch — this is the operator
     * destroying the evidence they were collecting, and the journal is the
     * only place that will still say it happened.
     */
    public function empty(?int $userId = null): int
    {
        $deleted = 0;
        foreach ($this->repository->findAllIds() as $id) {
            $this->delete($id);
            $deleted++;
        }

        $this->journalService->log(
            self::MODULE_ID,
            'mail_capture_emptied',
            'security',
            'Bac à sable e-mail vidé : ' . $deleted . ' message(s) supprimé(s).',
            ['count' => $deleted],
            $userId
        );

        return $deleted;
    }
}
