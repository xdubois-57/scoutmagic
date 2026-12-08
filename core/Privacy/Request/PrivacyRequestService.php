<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Member\Service\MemberSearchService;
use Core\Privacy\Request\Copy\PrivacyExportArchive;
use Core\Privacy\Request\Copy\PrivacyExportRepository;
use Core\Privacy\PrivacySubjectRepository;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\Service\DateInput;
use Core\Service\IntegerInput;
use Core\View\SearchPickerResult;

/**
 * Configuration › RGPD › Demandes (chantier RGPD, IT-10): the requests a
 * data subject made by another channel, filed and followed by a
 * superadmin, and the only writer of `privacy_requests`.
 *
 * - **A request is tracked here, not executed.** Its copy and its erasure
 *   are IT-11's (Copy\PrivacyExportService, PrivacyRequestErasureService);
 *   a rectification is made in the existing screens and in Desk, and the
 *   page says so — the site has no tool of its own for it (« Décidé »).
 * - **A copy of the data does not outlive its request** (IT-11): closing a
 *   request, or giving it a type that has no copy, deletes its copy in the
 *   transaction of the change, and its archive once that transaction holds.
 * - **The person is a member, an account or an address** — what
 *   {@see \Core\Privacy\PrivacySubjectResolver} starts from —, and is also
 *   noted in words at reception, encrypted, so the request still says who
 *   it was about once that record is erased.
 * - **The deadline is computed, never typed**: one month from reception,
 *   two more once the person was told of the extension within the first
 *   ({@see PrivacyRequestDeadline}).
 * - **A page shown before another change cannot overwrite it.** Every
 *   change moves the request's revision on; a follow-up posts the revision
 *   its page showed, and is compared under a locking read in the
 *   transaction of the write ({@see update()}), an unchanged form included.
 *   A note is only ever added, so it needs no revision.
 * - **A request is deleted only by mistake** (IT-12): while it is
 *   « Reçue » and has no note ({@see delete()}); anything further along is
 *   closed, and kept as the proof the unit answered.
 * - **Nothing typed reaches the journal or a message**: a save answers
 *   with a {@see PrivacyRequestChange} — id, type, status, field keys —,
 *   and every refusal ({@see PrivacyRequestInputException}) names a field,
 *   never its content.
 */
class PrivacyRequestService
{
    /** The requester: a name and a relation, not a letter. */
    public const REQUESTER_MAX_LENGTH = 500;

    /** The content of a request, or one note: a few paragraphs. */
    public const TEXT_MAX_LENGTH = 4000;

    /** The member search answers with no more rows than a picker can show. */
    public const SEARCH_LIMIT = 20;

    /** Under this many characters, the member search does not run: every year would be decrypted for nothing. */
    public const SEARCH_MIN_LENGTH = 2;

    /** {@see deletionStep()}: the deletion form is offered. */
    public const DELETION_ALLOWED = 'delete';

    /** {@see deletionStep()}: a copy of the data must be deleted first. */
    public const DELETION_AFTER_COPY = 'copy_first';

    public function __construct(
        private readonly PrivacyRequestRepository $requests,
        private readonly PrivacySubjectRepository $subjects,
        private readonly UserAccountRepository $accounts,
        private readonly ?MemberSearchService $memberSearch = null,
        private readonly ?PrivacyExportRepository $exports = null,
        private readonly ?PrivacyExportArchive $archives = null
    ) {
    }

    /**
     * Every request, the open ones first by their deadline — the most
     * urgent on top —, then the closed ones, the latest closed first.
     *
     * @return list<PrivacyRequest>
     */
    public function requests(): array
    {
        $requests = $this->requests->findAll();
        usort($requests, static function (PrivacyRequest $a, PrivacyRequest $b): int {
            if ($a->isOpen() !== $b->isOpen()) {
                return $a->isOpen() ? -1 : 1;
            }
            if ($a->isOpen()) {
                return [$a->dueOn()->format('Y-m-d'), $a->id] <=> [$b->dueOn()->format('Y-m-d'), $b->id];
            }

            return [$b->closedAt?->format('Y-m-d H:i:s'), $b->id] <=> [$a->closedAt?->format('Y-m-d H:i:s'), $a->id];
        });

        return $requests;
    }

    public function request(int $id): ?PrivacyRequest
    {
        return $this->requests->find($id);
    }

    /** @return list<PrivacyRequestNote> */
    public function notes(int $id): array
    {
        return $this->requests->notes($id);
    }

    /**
     * Files a request received by another channel.
     *
     * @param array<string, mixed> $input the form: `type`, `subject_kind`,
     *        `subject_member_id`, `subject_email`, `requester`, `details`,
     *        `received_on`, `extension_notified_on`
     * @throws PrivacyRequestInputException when a field cannot be kept as it is
     */
    public function create(array $input, \DateTimeImmutable $at): PrivacyRequestChange
    {
        $type = self::type($input['type'] ?? null);
        $subject = $this->subject($input);
        $texts = self::texts($input);
        $receivedOn = self::receivedOn($input['received_on'] ?? null, $at);
        $extension = self::extension($input['extension_notified_on'] ?? null, $receivedOn, $at);

        $id = $this->requests->create([
            'type' => $type,
            ...$subject,
            ...$texts,
            'received_on' => $receivedOn,
            'extension_notified_on' => $extension,
        ], $at);

        return new PrivacyRequestChange($id, $type, PrivacyRequestStatus::Received, [], false, true);
    }

    /**
     * The follow-up of one request: its type, its reception date, the
     * requester, its content, the extension, its status. Refused when the
     * request changed since the page showed revision $revision — even when
     * the form changes nothing, so that two saves of one page in a row
     * never both go through.
     *
     * Closing records the moment (the three years of decision D5 run from
     * it); moving between two closed statuses keeps it; reopening clears it.
     * Closing, or a type that has no copy, also deletes the request's copy
     * of the data (IT-11): the row here, the archive after the commit.
     *
     * @param array<string, mixed> $input the form: `type`, `status`,
     *        `requester`, `details`, `received_on`, `extension_notified_on`
     * @throws PrivacyRequestInputException when a field cannot be kept as it
     *         is, the request is gone, or it changed since the page showed it
     *         ({@see PrivacyRequestStaleException})
     */
    public function update(int $id, int $revision, array $input, \DateTimeImmutable $at): PrivacyRequestChange
    {
        $type = self::type($input['type'] ?? null);
        $status = PrivacyRequestStatus::tryFrom(is_string($input['status'] ?? null) ? $input['status'] : '')
            ?? throw new PrivacyRequestInputException('Choisissez le statut de la demande dans la liste.');
        $texts = self::texts($input);
        $receivedOn = self::receivedOn($input['received_on'] ?? null, $at);
        $extension = self::extension($input['extension_notified_on'] ?? null, $receivedOn, $at);

        $discardedArchive = null;
        $change = $this->requests->atomically(function () use (
            $id,
            $revision,
            $type,
            $status,
            $texts,
            $receivedOn,
            $extension,
            $at,
            &$discardedArchive
        ): PrivacyRequestChange {
            $previous = $this->requests->findForUpdate($id)
                ?? throw new PrivacyRequestInputException('Cette demande n\'existe plus : rien n\'a été enregistré.');
            if ($previous->revision !== $revision) {
                throw new PrivacyRequestStaleException(
                    'Cette demande a été modifiée depuis l\'affichage de la page : rien n\'a été enregistré. '
                        . 'Relisez-la telle qu\'elle est maintenant, puis recommencez.'
                );
            }

            $fields = [];
            if ($previous->type !== $type) {
                $fields[] = 'type';
            }
            if ($previous->receivedOn->format('Y-m-d') !== $receivedOn->format('Y-m-d')) {
                $fields[] = 'received_on';
            }
            if ($previous->extensionNotifiedOn?->format('Y-m-d') !== $extension?->format('Y-m-d')) {
                $fields[] = 'extension_notified_on';
            }
            foreach (['requester' => $previous->requester, 'details' => $previous->details] as $field => $before) {
                if ($before !== $texts[$field]) {
                    $fields[] = $field;
                }
            }
            $statusChanged = $previous->status !== $status;
            if (!$statusChanged && $fields === []) {
                return new PrivacyRequestChange($id, $type, $status);
            }

            $closedAt = null;
            if ($status->isClosed()) {
                $closedAt = $previous->closedAt ?? $at;
            }
            $this->requests->update($id, [
                'type' => $type,
                'status' => $status,
                ...$texts,
                'received_on' => $receivedOn,
                'extension_notified_on' => $extension,
                'closed_at' => $closedAt,
            ], $at);
            if ($this->exports !== null
                && ($status->isClosed()
                    || ($type !== PrivacyRequestType::Access && $type !== PrivacyRequestType::Portability))
            ) {
                $discardedArchive = $this->exports->deleteForRequest($id);
            }

            return new PrivacyRequestChange($id, $type, $status, $fields, $statusChanged);
        });
        $this->archives?->delete($discardedArchive);

        return $change;
    }

    /**
     * Adds a follow-up note. It never rewrites one: a note is the record of
     * what the unit did, and two superadmins writing at once each keep theirs.
     *
     * @throws PrivacyRequestInputException when the note is empty or too
     *         long, or the request is gone
     */
    public function addNote(int $id, mixed $text, \DateTimeImmutable $at): PrivacyRequestChange
    {
        $note = self::text($text, self::TEXT_MAX_LENGTH, 'Note de suivi');
        if ($note === '') {
            throw new PrivacyRequestInputException('Écrivez la note avant de l\'ajouter.');
        }

        return $this->requests->atomically(function () use ($id, $note, $at): PrivacyRequestChange {
            // Locked, so that the request cannot go (the retention purge)
            // between the check and the note.
            $request = $this->requests->findForUpdate($id)
                ?? throw new PrivacyRequestInputException(
                    'Cette demande n\'existe plus : la note n\'a pas été ajoutée.'
                );
            $this->requests->addNote($id, $note, $at);

            return new PrivacyRequestChange($id, $request->type, $request->status, ['note']);
        });
    }

    /**
     * Whether a request may still be deleted by hand (chantier RGPD,
     * IT-12): only while it is « Reçue » and has no note — a request filed
     * by mistake, on which nothing was done yet. Once its follow-up has
     * begun, it is the record that the unit answered (decision D5): a
     * mistake is then closed « Retirée par la personne », never deleted.
     */
    public static function isDeletable(PrivacyRequest $request, int $noteCount): bool
    {
        return $request->status === PrivacyRequestStatus::Received && $noteCount === 0;
    }

    /**
     * What the request's page offers for deleting it, read when the page
     * is drawn: {@see DELETION_ALLOWED} while the request is deletable and
     * no copy of the data exists for it, {@see DELETION_AFTER_COPY} while
     * it would be but a copy exists (prepared, failed or ready: the copy
     * is deleted first, on its own page), null otherwise. Advisory only —
     * {@see delete()} checks all of it again under the request's lock.
     *
     * @return self::DELETION_*|null
     */
    public function deletionStep(PrivacyRequest $request, int $noteCount): ?string
    {
        if (!self::isDeletable($request, $noteCount)) {
            return null;
        }

        return $this->exports?->findByRequest($request->id) !== null
            ? self::DELETION_AFTER_COPY
            : self::DELETION_ALLOWED;
    }

    /**
     * Deletes a request filed by mistake — {@see isDeletable()} decides,
     * read again under a locking read of the request in the transaction of
     * the deletion, so that a note, a status change, a copy or an erasure
     * landing meanwhile (each of which locks the same row first) is either
     * seen here or refused afterwards. Refused, too, when the page showed
     * another revision, and while a copy of the data exists for the
     * request: the superadmin deletes it first, on its own page.
     *
     * @return PrivacyRequestChange the request as it was deleted: its id,
     *         type and status — what the journal may say
     * @throws PrivacyRequestInputException when the request is gone, changed
     *         since the page showed it ({@see PrivacyRequestStaleException}),
     *         or is not deletable
     */
    public function delete(int $id, int $revision): PrivacyRequestChange
    {
        return $this->requests->atomically(function () use ($id, $revision): PrivacyRequestChange {
            $request = $this->requests->findForUpdate($id)
                ?? throw new PrivacyRequestInputException('Cette demande n\'existe plus : rien n\'a été supprimé.');
            if ($request->revision !== $revision) {
                throw new PrivacyRequestStaleException(
                    'Cette demande a été modifiée depuis l\'affichage de la page : elle n\'a pas été supprimée. '
                        . 'Relisez-la telle qu\'elle est maintenant.'
                );
            }
            if ($request->status !== PrivacyRequestStatus::Received) {
                throw new PrivacyRequestInputException(
                    'Seule une demande au statut « Reçue » peut être supprimée. Une demande dont le suivi a '
                        . 'commencé garde la trace de la réponse : si elle a été enregistrée par erreur, '
                        . 'clôturez-la « Retirée par la personne ».'
                );
            }
            if (!self::isDeletable($request, $this->requests->noteCount($id))) {
                throw new PrivacyRequestInputException(
                    'Une demande qui a une note de suivi ne peut pas être supprimée : la note garde la trace de '
                        . 'ce qui a été fait. Si elle a été enregistrée par erreur, clôturez-la « Retirée par la '
                        . 'personne ».'
                );
            }
            if ($this->exports?->findByRequest($id, true) !== null) {
                throw new PrivacyRequestInputException(
                    'Une copie des données existe pour cette demande : supprimez-la d\'abord depuis la page de la '
                        . 'copie, puis supprimez la demande.'
                );
            }
            $this->requests->delete($id);

            return new PrivacyRequestChange($id, $request->type, $request->status);
        });
    }

    /**
     * The members whose name, in any scout year, contains $query — the
     * picker of the form. Former members included: a request is often
     * theirs. Nothing below {@see SEARCH_MIN_LENGTH} characters, and at
     * most {@see SEARCH_LIMIT} rows.
     *
     * @return list<SearchPickerResult>
     */
    public function searchMembers(string $query): array
    {
        $query = trim($query);
        if ($this->memberSearch === null || mb_strlen($query) < self::SEARCH_MIN_LENGTH) {
            return [];
        }
        $results = [];
        foreach ($this->memberSearch->searchAllYears($query, MemberSearchService::SCOPE_ALL, 0) as $member) {
            $latest = $member->latest;
            $results[] = new SearchPickerResult(
                $member->memberId,
                trim($latest->firstName . ' ' . $latest->lastName),
                'Dernière année : ' . $latest->scoutYearLabel
                    . ($latest->sectionName !== null && $latest->sectionName !== '' ? ' — ' . $latest->sectionName : '')
            );
            if (count($results) >= self::SEARCH_LIMIT) {
                break;
            }
        }

        return $results;
    }

    /**
     * The member a refused form had chosen, to put back in its picker; null
     * when it is not a member any more.
     *
     * @return array{id: int, label: string}|null
     */
    public function memberChoice(mixed $memberId): ?array
    {
        $id = IntegerInput::id($memberId);
        $persistent = $id === null ? null : $this->subjects->persistentMemberId($id);
        if ($persistent === null) {
            return null;
        }
        $year = $this->requests->memberLatestYear($persistent);

        return [
            'id' => $persistent,
            'label' => $year !== null
                ? trim($year['first_name'] . ' ' . $year['last_name'])
                : 'Fiche de membre n° ' . $persistent,
        ];
    }

    /**
     * The address of the member's page a request points at — where a
     * rectification is made —, or null when the record is gone.
     */
    public function memberPage(PrivacyRequest $request): ?string
    {
        if ($request->subjectMemberId === null) {
            return null;
        }
        $year = $this->requests->memberLatestYear($request->subjectMemberId);

        return $year === null ? null : '/admin/members/' . $year['member_year_id'];
    }

    /**
     * Who the request is about, checked against the site: a member that
     * exists (the record it was merged into, when it was), an account that
     * signs in with the address, or a well-formed address.
     *
     * @param array<string, mixed> $input
     * @return array{
     *     subject_kind: PrivacyRequestSubjectKind,
     *     subject_member_id: int|null,
     *     subject_user_account_id: int|null,
     *     subject_email: string|null,
     *     subject_label: string
     * }
     */
    private function subject(array $input): array
    {
        $kind = PrivacyRequestSubjectKind::tryFrom(
            is_string($input['subject_kind'] ?? null) ? $input['subject_kind'] : ''
        ) ?? throw new PrivacyRequestInputException(
            'Dites qui la demande concerne : un membre, un compte ou une adresse e-mail.'
        );

        if ($kind === PrivacyRequestSubjectKind::Member) {
            $memberId = IntegerInput::id($input['subject_member_id'] ?? null);
            $persistent = $memberId === null ? null : $this->subjects->persistentMemberId($memberId);
            if ($persistent === null) {
                throw new PrivacyRequestInputException('Choisissez le membre concerné dans la liste.');
            }
            $name = $this->requests->memberLatestYear($persistent);

            return [
                'subject_kind' => $kind,
                'subject_member_id' => $persistent,
                'subject_user_account_id' => null,
                'subject_email' => null,
                'subject_label' => $name !== null
                    ? trim($name['first_name'] . ' ' . $name['last_name'])
                    : 'Fiche de membre n° ' . $persistent,
            ];
        }

        $email = self::email($input['subject_email'] ?? null);
        if ($kind === PrivacyRequestSubjectKind::Email) {
            return [
                'subject_kind' => $kind,
                'subject_member_id' => null,
                'subject_user_account_id' => null,
                'subject_email' => $email,
                'subject_label' => $email,
            ];
        }

        $account = $this->accounts->findByEmail($email)
            ?? throw new PrivacyRequestInputException(
                'Aucun compte du site n\'utilise cette adresse e-mail. Choisissez « Une adresse e-mail » si la '
                    . 'personne n\'a pas de compte.'
            );
        $name = trim(($account->firstName ?? '') . ' ' . ($account->lastName ?? ''));

        return [
            'subject_kind' => $kind,
            'subject_member_id' => null,
            'subject_user_account_id' => $account->id,
            'subject_email' => $email,
            'subject_label' => $name !== '' ? $name . ' (' . $email . ')' : $email,
        ];
    }

    private static function type(mixed $value): PrivacyRequestType
    {
        return PrivacyRequestType::tryFrom(is_string($value) ? $value : '')
            ?? throw new PrivacyRequestInputException('Choisissez le type de la demande dans la liste.');
    }

    /**
     * @param array<string, mixed> $input
     * @return array{requester: string, details: string}
     */
    private static function texts(array $input): array
    {
        return [
            'requester' => self::text(
                $input['requester'] ?? '',
                self::REQUESTER_MAX_LENGTH,
                PrivacyRequest::TEXT_FIELDS['requester']
            ),
            'details' => self::text(
                $input['details'] ?? '',
                self::TEXT_MAX_LENGTH,
                PrivacyRequest::TEXT_FIELDS['details']
            ),
        ];
    }

    private static function email(mixed $value): string
    {
        $email = EncryptionService::normalizeEmailForIndex(is_string($value) ? $value : '');
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new PrivacyRequestInputException('Écrivez une adresse e-mail valable pour la personne concernée.');
        }

        return $email;
    }

    /** The reception date: a real date, and not in the future. */
    private static function receivedOn(mixed $value, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $date = DateInput::iso(is_string($value) ? trim($value) : '')
            ?? throw new PrivacyRequestInputException('Indiquez la date de réception de la demande.');
        if ($date->format('Y-m-d') > $today->format('Y-m-d')) {
            throw new PrivacyRequestInputException('La date de réception ne peut pas être dans le futur.');
        }

        return $date;
    }

    /**
     * The day the person was told of the extension, if they were: within
     * the first month (article 12.3), and not in the future. Told later, the
     * extension does not hold, and the site will not pretend it does.
     */
    private static function extension(
        mixed $value,
        \DateTimeImmutable $receivedOn,
        \DateTimeImmutable $today
    ): ?\DateTimeImmutable {
        $raw = is_string($value) ? trim($value) : '';
        if ($raw === '') {
            return null;
        }
        $date = DateInput::iso($raw)
            ?? throw new PrivacyRequestInputException('La date d\'information de la prolongation n\'est pas une date.');
        $day = $date->format('Y-m-d');
        $initial = PrivacyRequestDeadline::initial($receivedOn);
        if ($day < $receivedOn->format('Y-m-d') || $day > $initial->format('Y-m-d')) {
            throw new PrivacyRequestInputException(sprintf(
                'La prolongation doit être annoncée à la personne dans le mois qui suit la réception, entre le %s '
                    . 'et le %s.',
                $receivedOn->format('d/m/Y'),
                $initial->format('d/m/Y')
            ));
        }
        if ($day > $today->format('Y-m-d')) {
            throw new PrivacyRequestInputException(
                'La date d\'information de la prolongation ne peut pas être dans le futur.'
            );
        }

        return $date;
    }

    /**
     * A field as it is stored: trimmed, lines ending in `\n`, no control
     * character but the line break and the tab — the register's rule.
     */
    private static function text(mixed $value, int $max, string $label): string
    {
        $text = is_string($value) ? $value : '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        if ($cleaned === null) {
            // Not UTF-8: refused, never stored as an empty field in silence.
            throw new PrivacyRequestInputException(
                sprintf('Le champ « %s » contient des caractères illisibles.', $label)
            );
        }
        $text = trim($cleaned);
        if (mb_strlen($text) > $max) {
            throw new PrivacyRequestInputException(
                sprintf('Le champ « %s » ne peut dépasser %d caractères.', $label, $max)
            );
        }

        return $text;
    }
}
