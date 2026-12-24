<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

use Core\Database\AdvisoryLock;
use Core\Member\Household\HouseholdKey;
use Core\Member\Household\HouseholdRepository;
use Core\Member\NameDobKey;
use Core\Security\CapabilityToken;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\Registration\Service\TrackingLinkValidity;

/**
 * All identity data is encrypted at rest (SECURITY.md §5) — this is the
 * only class that ever calls EncryptionService::encrypt()/decrypt() for a
 * registration request. Blind indexes exist for the exact-match lookups
 * the module spec calls for: email (tracking-page linkage), the normalized
 * name+birth-date triple (Desk reconciliation, Service\
 * ReconciliationService), and the normalized address (household fee count,
 * Api\HouseholdRegistrationCountProvider) — never used to refuse a
 * submission.
 */
class RegistrationRequestRepository
{
    private const CTX_TRACKING_TOKEN = 'registration_requests.tracking_token';

    /**
     * Requests `r` and `x` name the same child, whatever the spelling
     * (issue #2029). The exact index is the fallback for a row whose
     * spelling index could not be computed (fillMissingSpellingIndexes()):
     * NULL equals nothing, and it must not hide an identical child.
     */
    private const SAME_CHILD_ANY_SPELLING = '(x.name_dob_spelling_blind_index = r.name_dob_spelling_blind_index'
        . ' OR x.name_dob_blind_index = r.name_dob_blind_index)';

    /**
     * A declared sibling, under the identity it was merged into when it
     * was (issue #914) — over `registration_request_siblings s` joined to
     * `members m` on `s.member_id`.
     */
    private const RESOLVED_SIBLING = 'COALESCE(m.merged_into_member_id, s.member_id)';

    /**
     * What verifyTrackingToken() compares against when the request does not
     * exist: 64 hex characters, the shape of a CapabilityToken::hash(), that
     * no SHA-256 output is expected to equal. An unknown id then goes through
     * the same hash-and-compare as a known one (issue #1126).
     */
    private const UNKNOWN_REQUEST_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private HouseholdRepository $households;

    private DecisionEmailRepository $decisionEmails;

    /**
     * $households is the core's, and the only thing here that knows how an
     * address becomes a household (issue #630). Built from the same
     * connection when the caller passes none, so the repository cannot be
     * constructed in a state where it would have to derive a key itself.
     *
     * $decisionEmails likewise (issue #843, IT-05): a status change
     * supersedes the decision e-mails of the old decision in the same
     * transaction (updateStatus()), and every request read here carries
     * the date its current decision's e-mail first went out — so both
     * must be on this repository's own connection.
     */
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        ?HouseholdRepository $households = null,
        ?DecisionEmailRepository $decisionEmails = null
    ) {
        $this->households = $households ?? new HouseholdRepository($pdo, $encryption);
        $this->decisionEmails = $decisionEmails ?? new DecisionEmailRepository($pdo);
    }

    /**
     * `previous_unit_answer`/`previous_unit_name` are OPTIONAL keys, not
     * missing ones: a caller that predates issue #331 — the reference
     * dataset's own seeder among them — files a request on which the
     * question was never put, which is exactly the NULL schema.sql
     * describes. The public form always supplies the answer.
     *
     * @param array{
     *   parent_name: string, child_last_name: string, child_first_name: string,
     *   gender: string, birth_date: string, street: string, number: string,
     *   postal_code: string, city: string, email: string, phone1: string,
     *   phone2: ?string, remarks: ?string,
     *   previous_unit_answer?: ?string, previous_unit_name?: ?string
     * } $fields
     * @param array<int> $siblingMemberIds
     * @param int $trackingValidityMonths how long the tracking link works,
     *        from $receivedAt (Service\TrackingLinkValidity); frozen on the
     *        row, so a later change of the setting never reaches it
     * @param \DateTimeImmutable|null $receivedAt the moment of filing, now
     *        when null — written explicitly rather than left to the column
     *        default, so the expiry and `received_at` share one instant
     * @return array{id: int, tracking_token: string} the raw tracking token,
     *         generated here and only here (issue #932): it is stored hashed
     *         and encrypted, and every later e-mail reads it back through
     *         trackingTokenOf() rather than minting another.
     */
    public function create(
        int $scoutYearId,
        array $fields,
        ?int $desiredSectionId,
        array $siblingMemberIds,
        int $trackingValidityMonths = TrackingLinkValidity::DEFAULT_MONTHS,
        ?\DateTimeImmutable $receivedAt = null
    ): array {
        $receivedAt ??= new \DateTimeImmutable();
        $trackingToken = CapabilityToken::generate();
        $trackingTokenHash = CapabilityToken::hash($trackingToken);
        $trackingTokenEncrypted = $this->encryption->encrypt($trackingToken, self::CTX_TRACKING_TOKEN);
        $trackingExpiresAt = TrackingLinkValidity::expiresAt($receivedAt, $trackingValidityMonths);

        $nameDobBlind = $this->encryption->blindIndex(
            self::normalizeForNameDobBlindIndex(
                $fields['child_last_name'],
                $fields['child_first_name'],
                $fields['birth_date']
            ),
            'registration_name_dob'
        );
        $spellingBlind = $this->spellingBlindIndex(
            $fields['child_last_name'],
            $fields['child_first_name'],
            $fields['birth_date']
        );

        // The household is the core's to derive (issue #630): this module
        // stores the identity it is handed and never learns how an address
        // becomes one. It used to normalize and blind-index the address
        // itself, a second derivation of the core's key that would have
        // stopped matching, silently, the day either side changed.
        $addressBlind = $this->households->keyForAddress(
            $fields['street'],
            $fields['number'],
            null,
            $fields['postal_code']
        )?->storable();

        // The request row and its sibling links are one single unit of work:
        // a failing link (a member id that vanished between the form being
        // rendered and submitted, a full disk...) used to leave a request
        // created but link-less, with the exception escaping before Service\
        // RegistrationService::submit() could send the receipt email — so the
        // family got nothing at all for a request that did exist. Same
        // begin/commit/rollBack shape as Service\MigrationService::migrate() —
        // through transactional(), so that a caller already holding a
        // transaction (the import of an old site's requests, chantier
        // #1142, writes each one inside the data migration module's own)
        // decides, rather than a nested BEGIN failing.
        return $this->transactional(function () use (
            $scoutYearId,
            $fields,
            $nameDobBlind,
            $spellingBlind,
            $desiredSectionId,
            $trackingTokenHash,
            $trackingTokenEncrypted,
            $receivedAt,
            $trackingExpiresAt,
            $addressBlind,
            $siblingMemberIds,
            $trackingToken
        ): array {
            $id = $this->insertRequestAndSiblings([
                $scoutYearId,
                $this->encryption->encrypt($fields['parent_name'], 'registration_requests.parent_name'),
                $this->encryption->encrypt($fields['child_last_name'], 'registration_requests.child_last_name'),
                $this->encryption->encrypt($fields['child_first_name'], 'registration_requests.child_first_name'),
                $this->encryption->encrypt($fields['gender'], 'registration_requests.gender'),
                $this->encryption->encrypt($fields['birth_date'], 'registration_requests.birth_date'),
                $this->encryption->encrypt($fields['street'], 'registration_requests.street'),
                $this->encryption->encrypt($fields['number'], 'registration_requests.number'),
                $this->encryption->encrypt($fields['postal_code'], 'registration_requests.postal_code'),
                $this->encryption->encrypt($fields['city'], 'registration_requests.city'),
                $this->encryption->encrypt($fields['email'], 'registration_requests.email'),
                $this->encryption->blindIndex(self::normalizeEmail($fields['email']), 'registration_email'),
                $this->encryption->encrypt($fields['phone1'], 'registration_requests.phone1'),
                $fields['phone2'] !== null
                    ? $this->encryption->encrypt($fields['phone2'], 'registration_requests.phone2')
                    : null,
                $fields['remarks'] !== null && $fields['remarks'] !== ''
                    ? $this->encryption->encrypt($fields['remarks'], 'registration_requests.remarks')
                    : null,
                $nameDobBlind,
                $spellingBlind,
                NameDobKey::SPELLING_VERSION,
                $desiredSectionId,
                RegistrationRequest::STATUS_PENDING,
                $trackingTokenHash,
                $trackingTokenEncrypted,
                $receivedAt->format('Y-m-d H:i:s'),
                $trackingExpiresAt->format('Y-m-d H:i:s'),
                $addressBlind,
                self::normalizePreviousUnitAnswer($fields['previous_unit_answer'] ?? null),
                // Only ever stored with a « oui »: a name left over from a
                // family who changed their answer back to « non » would say
                // the opposite of what they told the unit.
                ($fields['previous_unit_answer'] ?? null) === RegistrationRequest::PREVIOUS_UNIT_YES
                    && ($fields['previous_unit_name'] ?? null) !== null
                    && $fields['previous_unit_name'] !== ''
                        ? $this->encryption->encrypt(
                            (string) $fields['previous_unit_name'],
                            'registration_requests.previous_unit_name'
                        )
                        : null,
            ], $siblingMemberIds);

            return ['id' => $id, 'tracking_token' => $trackingToken];
        });
    }

    /**
     * @param array<int, mixed> $requestParams
     * @param array<int> $siblingMemberIds
     */
    private function insertRequestAndSiblings(array $requestParams, array $siblingMemberIds): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO registration_requests (
                scout_year_id, parent_name_encrypted, child_last_name_encrypted, child_first_name_encrypted,
                gender_encrypted, birth_date_encrypted, street_encrypted, number_encrypted,
                postal_code_encrypted, city_encrypted, email_encrypted, email_blind_index,
                phone1_encrypted, phone2_encrypted, remarks_encrypted, name_dob_blind_index,
                name_dob_spelling_blind_index, name_dob_spelling_version, desired_section_id, status,
                tracking_token_hash, tracking_token_encrypted, received_at, tracking_expires_at,
                address_normalized_blind_index, previous_unit_answer, previous_unit_name_encrypted
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute($requestParams);

        $id = (int) $this->pdo->lastInsertId();

        if ($siblingMemberIds !== []) {
            $siblingStmt = $this->pdo->prepare(
                'INSERT INTO registration_request_siblings (registration_request_id, member_id) VALUES (?, ?)'
            );
            foreach (array_unique($siblingMemberIds) as $memberId) {
                $siblingStmt->execute([$id, $memberId]);
            }
        }

        return $id;
    }

    public function findById(int $id): ?RegistrationRequest
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_requests WHERE id = ?');
        $stmt->execute([$id]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC))[0] ?? null;
    }

    /**
     * Verifies a presented tracking token against request $id's stored
     * hash — a SHA-256 compared in constant time (Core\Security\
     * CapabilityToken::verifyAgainstHash(), SECURITY.md §30: the token is
     * 256 random bits, so a slow KDF would add nothing) — and that the link
     * has not expired (issue #932): valid if and only if the
     * request exists, the token is the right one and $now is strictly
     * before `tracking_expires_at`. A row with no expiry (from before the
     * column) is expired.
     *
     * The hash is checked first and in every case, so an expired link, a
     * wrong token and an unknown request cost the caller the same, and
     * answer the same: false.
     */
    public function verifyTrackingToken(int $id, string $token, ?\DateTimeImmutable $now = null): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT tracking_token_hash, tracking_expires_at FROM registration_requests WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $matches = CapabilityToken::verifyAgainstHash(
            $token,
            $row === false ? self::UNKNOWN_REQUEST_HASH : (string) $row['tracking_token_hash']
        );
        if ($row === false) {
            return false;
        }
        $expiresAt = DateInput::fromStorage(
            $row['tracking_expires_at'] !== null ? (string) $row['tracking_expires_at'] : null
        );

        return $matches && $expiresAt !== null && ($now ?? new \DateTimeImmutable()) < $expiresAt;
    }

    /**
     * The request's tracking link as the e-mails to its family need it: the
     * token in the clear, and when the link expires — or null when the
     * request is gone, predates the stored token, or the token cannot be
     * read back (a key rotated without re-encrypting).
     *
     * The one call that hands the credential back out. Callers put it into
     * the URL of a message addressed to the family and nowhere else: never a
     * journal entry, a flash message, a template variable staff can see, or
     * a log (SECURITY.md).
     *
     * @return array{token: string, expires_at: ?\DateTimeImmutable}|null
     */
    public function trackingLinkOf(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT tracking_token_encrypted, tracking_expires_at FROM registration_requests WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false || $row['tracking_token_encrypted'] === null || $row['tracking_token_encrypted'] === '') {
            return null;
        }

        try {
            $token = $this->encryption->decrypt((string) $row['tracking_token_encrypted'], self::CTX_TRACKING_TOKEN);
        } catch (\Throwable) {
            return null;
        }

        return [
            'token' => $token,
            'expires_at' => DateInput::fromStorage(
                $row['tracking_expires_at'] !== null ? (string) $row['tracking_expires_at'] : null
            ),
        ];
    }

    /**
     * Every request whose primary email blind-indexes to $email — the
     * tracking-page linkage lookup (Service\TrackingService). Blind index
     * on purpose: the alternative (decrypt every row to compare) doesn't
     * scale and isn't needed for an exact match.
     *
     * @return array<RegistrationRequest>
     */
    public function findAllByEmailBlindIndex(string $blindIndex): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_requests WHERE email_blind_index = ?');
        $stmt->execute([$blindIndex]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Whether $scoutYearId already holds a LIVE request — pending,
     * accepted or encoded — of the child named by these three values: the
     * « doublon possible » Service\RecommendationService flags on the
     * management list (the same child, `name_dob_blind_index`, filed twice
     * in one year). Read by the import of an old site's requests (chantier
     * #1142, lot H) to announce it in the preview; it never refuses or
     * merges anything, exactly as the public form never does.
     */
    public function hasLiveRequestForChild(
        int $scoutYearId,
        string $childLastName,
        string $childFirstName,
        string $birthDate
    ): bool {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM registration_requests
             WHERE scout_year_id = ? AND name_dob_blind_index = ? AND status IN ('pending', 'accepted', 'encoded')
             LIMIT 1"
        );
        $stmt->execute([
            $scoutYearId,
            $this->encryption->blindIndex(
                self::normalizeForNameDobBlindIndex($childLastName, $childFirstName, $birthDate),
                'registration_name_dob'
            ),
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Every request for $scoutYearId, oldest first ("premier arrivé,
     * premier servi" — module spec) — Controller\RegistrationConfigController's
     * management list.
     *
     * @return array<RegistrationRequest>
     */
    public function findAllForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_requests WHERE scout_year_id = ? ORDER BY received_at '
            . 'ASC, id ASC');
        $stmt->execute([$scoutYearId]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * « Demandes en attente » on the management dashboard: requests still
     * waiting for a decision, in the given scout years.
     *
     * @param array<int> $scoutYearIds
     */
    public function countPendingForYears(array $scoutYearIds): int
    {
        $scoutYearIds = self::distinctIds($scoutYearIds);
        if ($scoutYearIds === []) {
            return 0;
        }
        $placeholders = self::placeholdersFor($scoutYearIds);

        return $this->countRows(
            "SELECT COUNT(*) FROM registration_requests
             WHERE scout_year_id IN ({$placeholders}) AND status = 'pending'",
            $scoutYearIds
        );
    }

    /**
     * « E-mails de décision à envoyer » on the management dashboard: every
     * decision whose e-mail has not left yet, in the given scout years.
     *
     * The definition is the one the family's own page applies
     * (Service\RequestStatusService::visibleStatus()): an acceptance —
     * still `accepted`, or already `encoded` in Desk — or a refusal stays
     * invisible to the family until an e-mail of THAT decision, not
     * superseded by a later status change, has been sent
     * (`registration_decision_emails`, issue #843 IT-05) — or was
     * communicated by the old site the request was imported from (chantier
     * #1142, D2), which no e-mail of this site owes. So this counts
     * exactly the decisions a family cannot see yet, whatever their e-mail
     * is doing — scheduled, failed, or never planned. Withdrawn requests
     * send nothing and are never counted.
     *
     * @param array<int> $scoutYearIds
     */
    public function countDecisionEmailsToSendForYears(array $scoutYearIds): int
    {
        $scoutYearIds = self::distinctIds($scoutYearIds);
        if ($scoutYearIds === []) {
            return 0;
        }
        $placeholders = self::placeholdersFor($scoutYearIds);

        return $this->countRows(
            "SELECT COUNT(*) FROM registration_requests r
             WHERE r.scout_year_id IN ({$placeholders})
               AND r.status IN ('accepted', 'encoded', 'refused')
               AND NOT EXISTS (
                   SELECT 1 FROM registration_decision_emails e
                   WHERE e.registration_request_id = r.id
                     AND e.state IN ('sent', 'communicated_elsewhere') AND e.superseded_at IS NULL
                     AND e.decision = CASE WHEN r.status = 'refused' THEN 'refused' ELSE 'accepted' END
               )",
            $scoutYearIds
        );
    }

    /**
     * « Acceptées, pas encore dans Desk » on the management dashboard:
     * accepted requests that no Desk import (nor a manual link) has turned
     * into a member yet — `encoded` is the state that means "in Desk".
     *
     * @param array<int> $scoutYearIds
     */
    public function countAcceptedNotEncodedForYears(array $scoutYearIds): int
    {
        $scoutYearIds = self::distinctIds($scoutYearIds);
        if ($scoutYearIds === []) {
            return 0;
        }
        $placeholders = self::placeholdersFor($scoutYearIds);

        return $this->countRows(
            "SELECT COUNT(*) FROM registration_requests
             WHERE scout_year_id IN ({$placeholders}) AND status = 'accepted'",
            $scoutYearIds
        );
    }

    /**
     * The requests for $scoutYearId still waiting on the staff, in one
     * pass — Api\ScoutYearRegistrationReviewProvider::requestCounts():
     * still `pending`; `accepted` (never `encoded`, which is already in
     * Desk); and of those accepted, the ones with no « section prévue ».
     *
     * @return array{pending: int, accepted: int, accepted_without_intended_section: int}
     */
    public function countWaitingForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                 COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
                 COALESCE(SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END), 0) AS accepted,
                 COALESCE(SUM(CASE WHEN status = 'accepted' AND intended_section_id IS NULL THEN 1 ELSE 0 END), 0)
                     AS accepted_without_intended_section
             FROM registration_requests
             WHERE scout_year_id = ?"
        );
        $stmt->execute([$scoutYearId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'accepted' => (int) ($row['accepted'] ?? 0),
            'accepted_without_intended_section' => (int) ($row['accepted_without_intended_section'] ?? 0),
        ];
    }

    /**
     * The year ids once each, as integers — a repeated year must not need
     * a second placeholder.
     *
     * @param array<int> $ids
     * @return array<int, int>
     */
    private static function distinctIds(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * One `?` per value, for an `IN (…)` whose values all travel as bound
     * parameters.
     *
     * @param array<int, int|string> $ids
     */
    private static function placeholdersFor(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }

    /**
     * @param array<int, int|string> $params
     */
    private function countRows(string $sql, array $params): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Non-final requests ("demandes non clôturées" encart, and the bulk
     * "tout refuser"/"tout retirer" actions' own target set).
     *
     * @return array<RegistrationRequest>
     */
    public function findNonFinalForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM registration_requests
             WHERE scout_year_id = ? AND status IN ('pending', 'accepted')
             ORDER BY received_at ASC, id ASC"
        );
        $stmt->execute([$scoutYearId]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Count of non-final requests (pending/accepted) across every scout
     * year — Api\ScoutYearTransitionVetoProvider's own count, deliberately
     * NOT scoped to one year ("toutes années cibles confondues", module
     * spec): a request that targeted a past year and was simply never
     * processed still blocks, so a forgotten backlog can never hide behind
     * a year switch. Ids only would be pointless here — the veto only ever
     * needs the count.
     */
    public function countNonFinalAllYears(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM registration_requests WHERE status IN ('pending', 'accepted')");

        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    /**
     * Requests still 'pending', every year, received before $cutoff
     * (`Y-m-d H:i:s`, the application clock) — the attention page's count
     * (Service\RegistrationAttentionProvider, issue #718 § C point 5). Every
     * year for the reason countNonFinalAllYears() gives: a backlog does not
     * stop waiting because the year it targeted has passed.
     */
    public function countPendingReceivedBefore(string $cutoff): int
    {
        return $this->countRows(
            "SELECT COUNT(*) FROM registration_requests WHERE status = 'pending' AND received_at < ?",
            [$cutoff]
        );
    }

    /**
     * Every 'accepted' request for $scoutYearId, fully decrypted — the
     * fourth source of Service\ForecastService's projection, and through
     * it the « Demandes acceptées » column of the capacity check and the
     * level shown to the public (module spec: accepted requests are real
     * commitments, unlike still-undecided pending ones).
     *
     * @return array<RegistrationRequest>
     */
    public function findAcceptedForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM registration_requests WHERE scout_year_id = ? AND status = 'accepted'"
        );
        $stmt->execute([$scoutYearId]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every 'encoded' request for $scoutYearId, fully decrypted — what
     * Service\SlotService needs to keep an accepted request in exactly one
     * place once Desk knows the child: through the member it was linked
     * to when the projection holds that member, through its own birth
     * date when it does not yet (R1, docs/chantiers/
     * CHANTIER-formulaire-inscription.md).
     *
     * @return array<RegistrationRequest>
     */
    public function findEncodedForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM registration_requests WHERE scout_year_id = ? AND status = 'encoded'"
        );
        $stmt->execute([$scoutYearId]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The real member id behind every 'encoded' request for $scoutYearId
     * — Service\ExternalMailingListService's own candidate pool (module
     * spec: the mailing list contributed to mass_mail only ever includes
     * requests that made it all the way to a real Desk member; an
     * 'accepted'-but-not-yet-encoded request has no `members` row to send
     * to at all, which is exactly why it's excluded here).
     *
     * @return array<int>
     */
    public function findEncodedMemberIdsForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT linked_member_id FROM registration_requests WHERE scout_year_id = ? AND status = 'encoded' AND "
                . "linked_member_id IS NOT NULL"
        );
        $stmt->execute([$scoutYearId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Every 'accepted' request for $scoutYearId — Service\
     * ReconciliationService's own candidate pool at import time. Only the
     * id and name_dob_blind_index are needed for matching; the full
     * decrypted row is only ever read again for the (small) subset that
     * actually gets migrated or flagged ambiguous.
     *
     * @return array<int, array{id: int, name_dob_blind_index: string}>
     */
    public function findAcceptedIdsAndBlindIndexForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name_dob_blind_index FROM registration_requests WHERE scout_year_id = ? AND status = 'accepted'"
        );
        $stmt->execute([$scoutYearId]);

        return array_map(
            static fn(array $row) => [
                'id' => (int) $row['id'],
                'name_dob_blind_index' => (string) $row['name_dob_blind_index']
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Count of 'accepted'/'encoded' requests submitted from $household,
     * for $scoutYearId, excluding
     * $excludeRequestId (a request must never count itself while its own
     * fiche is being estimated) — Api\HouseholdRegistrationCountProvider's
     * implementation, injected nullable into Core\Member\
     * FeeEstimationService (ARCHITECTURE.md §7.5).
     */
    public function countRequestsInHousehold(HouseholdKey $household, int $scoutYearId, ?int $excludeRequestId): int
    {
        $sql = "SELECT COUNT(*) FROM registration_requests
                WHERE address_normalized_blind_index = ? AND scout_year_id = ? AND status IN ('accepted', 'encoded')";
        $params = [$household->storable(), $scoutYearId];
        if ($excludeRequestId !== null) {
            $sql .= ' AND id != ?';
            $params[] = $excludeRequestId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The same count for a batch of addresses, in one query — Api\
     * HouseholdRegistrationCountProvider::countsInHouseholds(), which
     * Core\Member\Household\HouseholdService calls once for a whole
     * scout year rather than once per household.
     *
     * @param HouseholdKey[] $households
     * @return array<string, int> {@see HouseholdKey::storable()} => count
     *         (households with no matching request are absent)
     */
    public function countRequestsInHouseholds(array $households, int $scoutYearId): array
    {
        $addressBlindIndexes = array_values(array_unique(array_map(
            static fn(HouseholdKey $household): string => $household->storable(),
            $households
        )));
        if ($addressBlindIndexes === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($addressBlindIndexes), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT address_normalized_blind_index AS blind_index, COUNT(*) AS total
             FROM registration_requests
             WHERE scout_year_id = ?
               AND status IN ('accepted', 'encoded')
               AND address_normalized_blind_index IN ($placeholders)
             GROUP BY address_normalized_blind_index"
        );
        $stmt->execute(array_merge([$scoutYearId], $addressBlindIndexes));

        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['blind_index']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Declared siblings for a whole batch of requests, one query — the
     * per-request lookup below issued one query per row of the Passage page
     * and of the management list.
     *
     * A sibling whose `members` row was merged since the request was filed
     * is answered under the identity it was merged into (issue #914): the
     * core merge moves the member's history, not this module's links, and
     * a merged row has no name to show — the fiche and the Passage page
     * printed « Membre #id » for it. One hop is enough: the merge keeps its
     * chains one hop long (MemberMergeRepository::mergeInto()). Two declared
     * siblings that turn out to be one person are answered once.
     *
     * @param array<int> $requestIds
     * @return array<int, array<int>> request id => member ids (requests with
     *         no declared sibling are simply absent)
     */
    public function findSiblingMemberIdsForRequests(array $requestIds): array
    {
        $requestIds = array_values(array_unique($requestIds));
        if ($requestIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.registration_request_id, " . self::RESOLVED_SIBLING . " AS member_id
             FROM registration_request_siblings s
             LEFT JOIN members m ON m.id = s.member_id
             WHERE s.registration_request_id IN ({$placeholders})
             ORDER BY s.registration_request_id, " . self::RESOLVED_SIBLING
        );
        $stmt->execute($requestIds);

        return self::groupSiblings($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The declared siblings who are still in the unit, for a whole batch of
     * requests, one query — what the recommendation's « Fratrie déjà dans
     * l'unité » reads (issue #843, the maintainer's decision after IT-03).
     *
     * A declared sibling is still in the unit while they hold an active
     * enrolment (`member_years.is_active`) in $currentScoutYearId or in the
     * scout year the request itself targets: one already re-enrolled for
     * that year counts, one with no active enrolment in either has left and
     * does not any more. The enrolment is the whole test: a sibling still
     * enrolled this year but marked as leaving (`member_years.leaving`)
     * still counts. A sibling whose `members` row was merged into another
     * identity since (Core\Member\Duplicate\MemberMergeService moves the
     * member_years, not this module's links) is looked up under the
     * identity it was merged into, and answered under it — one hop, like
     * finance's MemberLookupRepository::resolveIds(), which the merge keeps
     * sufficient by never leaving a chain (issue #914).
     *
     * The recommendation is its only reader. Every screen that SHOWS the
     * siblings — the Passage page, the fiche, the list and its export —
     * keeps reading the declared ones, merged ones resolved the same way (findSiblingMemberIdsForRequests(),
     * findSiblingMemberIds(), countSiblingsForRequests()): what the family
     * declared at submission stays a fact of the request.
     *
     * @param array<int> $requestIds
     * @return array<int, array<int>> request id => member ids, ascending
     *         (requests with no sibling still in the unit are absent)
     */
    public function findPresentSiblingMemberIdsForRequests(array $requestIds, int $currentScoutYearId): array
    {
        $requestIds = array_values(array_unique($requestIds));
        if ($requestIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.registration_request_id, " . self::RESOLVED_SIBLING . " AS member_id
             FROM registration_request_siblings s
             JOIN registration_requests r ON r.id = s.registration_request_id
             JOIN members m ON m.id = s.member_id
             WHERE s.registration_request_id IN ({$placeholders})
               AND EXISTS (
                   SELECT 1 FROM member_years my
                   WHERE my.member_id IN (s.member_id, m.merged_into_member_id)
                     AND my.is_active = 1
                     AND my.scout_year_id IN (?, r.scout_year_id)
               )
             ORDER BY s.registration_request_id, " . self::RESOLVED_SIBLING
        );
        $stmt->execute(array_merge($requestIds, [$currentScoutYearId]));

        return self::groupSiblings($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Rows of (request id, member id) grouped by request, each member once
     * — two declared siblings merged into one identity are one sibling.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<int>>
     */
    private static function groupSiblings(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $requestId = (int) $row['registration_request_id'];
            $memberId = (int) $row['member_id'];
            if (!in_array($memberId, $result[$requestId] ?? [], true)) {
                $result[$requestId][] = $memberId;
            }
        }

        return $result;
    }

    /**
     * How many siblings each request declares — the management list only
     * ever shows the count, so it has no business fetching the ids.
     *
     * @param array<int> $requestIds
     * @return array<int, int> request id => count
     */
    public function countSiblingsForRequests(array $requestIds): array
    {
        return array_map('count', $this->findSiblingMemberIdsForRequests($requestIds));
    }

    /**
     * @return array<int> member ids declared as siblings on this request,
     *         a merged one under the identity it was merged into
     */
    public function findSiblingMemberIds(int $requestId): array
    {
        return $this->findSiblingMemberIdsForRequests([$requestId])[$requestId] ?? [];
    }

    /**
     * Every manual status transition (accept/refuse/withdraw/revert) goes
     * through here. $finalAt is set the moment $status becomes one of
     * RegistrationRequest::FINAL_STATUSES (module spec: retention counters
     * start there, never at received_at), and cleared back to NULL by
     * "revenir en attente" — the one transition that leaves a final state.
     *
     * The refusal reason (issue #843, D6) is written with the status, in
     * the same statement, so it can never describe a status the request no
     * longer has: kept only when $status is 'refused' and $refusalReason is
     * one of RegistrationRequest::REFUSAL_*, cleared by every other
     * transition — a request put back in the pending list was not refused
     * for lack of room any more.
     *
     * The decision's author is written with it too (issue #1456): when
     * $decision is given, decided_at and decided_by_user_account_id take
     * its values — an account of null for a decision the site took itself.
     * Without it they are left as they are, which is what an import from
     * an old site wants: it knows a decision, never who took it here.
     */
    public function updateStatus(
        int $id,
        string $status,
        ?\DateTimeImmutable $finalAt,
        ?string $refusalReason = null,
        ?DecisionAuthor $decision = null
    ): int {
        return $this->writeStatus($id, null, $status, $finalAt, $refusalReason, $decision) ?? 0;
    }

    /**
     * The same write, made only if the request is STILL in $expectedStatus —
     * the status the caller judged the transition by (#1235).
     *
     * A transition is allowed or refused on the status a caller READ, and
     * between that read and this write somebody else may have moved the
     * request on: encoded it, decided it, withdrawn it. An unconditional
     * UPDATE overwrote them and the last writer won, blind. Here the
     * statement says `AND status = ?`, so a request that moved on is left
     * exactly as the other person left it — status, member, refusal reason —
     * and the answer is null, nothing was superseded, and the caller decides
     * what to say. The old and the new status always differ, so « rows
     * changed » (MySQL) and « rows found » (SQLite) are the same number.
     *
     * @return int|null how many scheduled e-mails the change superseded, or
     *         null when the request was no longer in $expectedStatus and
     *         nothing was written
     */
    public function updateStatusFrom(
        int $id,
        string $expectedStatus,
        string $status,
        ?\DateTimeImmutable $finalAt,
        ?string $refusalReason = null,
        ?DecisionAuthor $decision = null
    ): ?int {
        return $this->writeStatus($id, $expectedStatus, $status, $finalAt, $refusalReason, $decision);
    }

    /**
     * @return int|null the e-mails superseded, or null when $expectedStatus
     *         was given and the request was no longer in it
     */
    private function writeStatus(
        int $id,
        ?string $expectedStatus,
        string $status,
        ?\DateTimeImmutable $finalAt,
        ?string $refusalReason,
        ?DecisionAuthor $decision
    ): ?int {
        $storedReason = $status === RegistrationRequest::STATUS_REFUSED
            ? self::normalizeRefusalReason($refusalReason)
            : null;

        return $this->transactional(function () use (
            $id,
            $expectedStatus,
            $status,
            $finalAt,
            $storedReason,
            $decision
        ): ?int {
            // The request row first, then its e-mails — the order the send
            // path reads them in (DecisionEmailRepository::insert() selects
            // FROM this row), so a send racing this change either sees the
            // new status and creates nothing, or ran entirely before it and
            // is superseded below.
            $sql = 'UPDATE registration_requests SET status = ?, final_at = ?, refusal_reason = ?';
            $parameters = [$status, $finalAt?->format('Y-m-d H:i:s'), $storedReason];
            if ($decision !== null) {
                $sql .= ', decided_at = ?, decided_by_user_account_id = ?';
                $parameters[] = $decision->at->format('Y-m-d H:i:s');
                $parameters[] = $decision->userAccountId;
            }
            $sql .= ' WHERE id = ?';
            $parameters[] = $id;
            if ($expectedStatus !== null) {
                $sql .= ' AND status = ?';
                $parameters[] = $expectedStatus;
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($parameters);

            // Nothing was written: the request moved on. Its e-mails belong
            // to the decision somebody else took, and are theirs to keep.
            if ($expectedStatus !== null && $stmt->rowCount() === 0) {
                return null;
            }

            // A changed decision makes every e-mail written for the old one
            // obsolete (issue #843, D8): none of them may leave any more,
            // and none of them may ever make the new decision visible to
            // the family (R3). Here rather than in a service so that no
            // path writing a status — the fiche, the bulk actions, the
            // decision dialog — can change a decision and leave its old
            // e-mail scheduled.
            return $this->decisionEmails->supersedeForRequest($id, new \DateTimeImmutable());
        });
    }

    /**
     * Every live request of one scout year — pending, accepted or encoded —
     * as Service\RecommendationService's queue reads it (issue #843, D5):
     * the pending ones are queued, and all three decide which request of a
     * child filed twice is « la plus ancienne ». Refused and withdrawn
     * requests are closed, so a child filing again after one of those is
     * not a duplicate to settle.
     *
     * Only the birth date of a pending request is decrypted — the queue
     * needs its slot and nothing else of the fiche, and an accepted or
     * encoded one only for its child key and its filing. Ordered by filing
     * (received_at, then id), the queue's own tie-break.
     *
     * « The same child » of the earlier refusal is read whatever the
     * spelling (SAME_CHILD_ANY_SPELLING, issue #2029); the child key each
     * candidate carries stays the exact one.
     *
     * @return array<QueueCandidate>
     */
    public function findQueueCandidatesForYear(int $scoutYearId): array
    {
        $this->fillMissingSpellingIndexes();
        $stmt = $this->pdo->prepare(
            "SELECT r.id, r.status, r.received_at, r.name_dob_blind_index, r.birth_date_encrypted,
                    (SELECT MAX(COALESCE(x.decided_at, x.received_at)) FROM registration_requests x
                     WHERE x.scout_year_id = r.scout_year_id AND x.status = 'refused'
                       AND " . self::SAME_CHILD_ANY_SPELLING . "
                       AND (x.received_at < r.received_at OR (x.received_at = r.received_at AND x.id < r.id)))
                    AS earlier_refusal_at
             FROM registration_requests r
             WHERE r.scout_year_id = ? AND r.status IN ('pending', 'accepted', 'encoded')
             ORDER BY r.received_at ASC, r.id ASC"
        );
        $stmt->execute([$scoutYearId]);

        return array_map(
            fn(array $row) => new QueueCandidate(
                id: (int) $row['id'],
                status: (string) $row['status'],
                receivedAt: DateInput::requireFromStorage((string) $row['received_at'], 'received_at'),
                nameDobBlindIndex: (string) $row['name_dob_blind_index'],
                birthDate: $row['status'] === RegistrationRequest::STATUS_PENDING
                    ? $this->encryption->decrypt($row['birth_date_encrypted'], 'registration_requests.birth_date')
                    : null,
                earlierRefusalAt: DateInput::fromStorage(
                    isset($row['earlier_refusal_at']) ? (string) $row['earlier_refusal_at'] : null
                )
            ),
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * Whether a request of the same child, filed earlier in the same year,
     * was refused (issue #1936): what the fiche says under a request the
     * automatic acceptance leaves to a person, and what the acceptance
     * re-checks once the request is locked. A refused later duplicate does
     * not count. The same child whatever the spelling (issue #2029): an
     * accent or a hyphen changed between the two filings hides nothing.
     * `at` is the date of that decision, null when none is
     * recorded (an imported refusal): the filing date would be a wrong
     * answer to « refusée le … ».
     *
     * @return array{at: ?\DateTimeImmutable}|null null when there is none
     */
    public function findEarlierRefusal(RegistrationRequest $request): ?array
    {
        $this->fillMissingSpellingIndexes();
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*), MAX(x.decided_at)
             FROM registration_requests r
             JOIN registration_requests x ON x.scout_year_id = r.scout_year_id
                 AND " . self::SAME_CHILD_ANY_SPELLING . " AND x.status = 'refused'
                 AND (x.received_at < r.received_at OR (x.received_at = r.received_at AND x.id < r.id))
             WHERE r.id = ?"
        );
        $stmt->execute([$request->id]);
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        if ($row === false || (int) $row[0] === 0) {
            return null;
        }

        return ['at' => DateInput::fromStorage(is_string($row[1]) ? $row[1] : null)];
    }

    /**
     * Computes `name_dob_spelling_blind_index` on every request written
     * before the column existed (issue #2029) — by an update of the site,
     * or by the restore of an older backup — and again on every request
     * whose index an older {@see NameDobKey::SPELLING_VERSION} computed
     * (issue #2076: « Michał » used to have its own index), so that the
     * stored requests compare under the rules the new ones are written with. The value needs the encryption
     * key, so no SQL migration can write it; the two reads that compare on
     * it call this first, and once every row has one it is a single query
     * that finds nothing.
     *
     * A row whose identity no longer decrypts is left as it is: it goes on
     * being compared on its exact index (SAME_CHILD_ANY_SPELLING), and one
     * unreadable request must not stop the others from being decided.
     */
    private function fillMissingSpellingIndexes(): void
    {
        $rows = $this->pdo->query(
            'SELECT id, child_last_name_encrypted, child_first_name_encrypted, birth_date_encrypted
             FROM registration_requests
             WHERE name_dob_spelling_blind_index IS NULL
                OR name_dob_spelling_version IS NULL OR name_dob_spelling_version < ' . NameDobKey::SPELLING_VERSION
        );
        $update = null;
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            try {
                $index = $this->spellingBlindIndex(
                    $this->encryption->decrypt(
                        $row['child_last_name_encrypted'],
                        'registration_requests.child_last_name'
                    ),
                    $this->encryption->decrypt(
                        $row['child_first_name_encrypted'],
                        'registration_requests.child_first_name'
                    ),
                    $this->encryption->decrypt($row['birth_date_encrypted'], 'registration_requests.birth_date')
                );
            } catch (DecryptionException) {
                continue;
            }
            $update ??= $this->pdo->prepare(
                'UPDATE registration_requests SET name_dob_spelling_blind_index = ?, name_dob_spelling_version = ?'
                    . ' WHERE id = ?'
            );
            $update->execute([$index, NameDobKey::SPELLING_VERSION, (int) $row['id']]);
        }
    }

    private function spellingBlindIndex(string $lastName, string $firstName, string $birthDate): string
    {
        return $this->encryption->blindIndex(
            NameDobKey::spelling($lastName, $firstName, $birthDate),
            NameDobKey::SPELLING_BLIND_INDEX_CONTEXT
        );
    }

    /**
     * « Ancienne demande restée sans place » (issue #843, D5): for each
     * child key among $nameDobBlindIndexes, the label of the most recent
     * scout year STARTING BEFORE $beforeStartDate in which that child had a
     * request refused with the reason 'no_room'.
     *
     * A refusal without a recorded reason does not count — nobody said it
     * was for lack of room — and neither does one of the same year or a
     * later one: the criterion is about a family who already waited.
     *
     * @param array<string> $nameDobBlindIndexes
     * @param string $beforeStartDate a scout year's start date, "YYYY-MM-DD"
     * @return array<string, string> blind index => scout year label (keys
     *         without such a refusal are absent)
     */
    public function findNoRoomRefusalYearLabels(array $nameDobBlindIndexes, string $beforeStartDate): array
    {
        $keys = array_values(array_unique($nameDobBlindIndexes));
        if ($keys === []) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            "SELECT r.name_dob_blind_index, y.label, y.start_date
             FROM registration_requests r
             JOIN scout_years y ON y.id = r.scout_year_id
             WHERE r.status = 'refused' AND r.refusal_reason = 'no_room' AND y.start_date < ?
               AND r.name_dob_blind_index IN (" . self::placeholdersFor($keys) . ')
             ORDER BY y.start_date ASC, r.id ASC'
        );
        $stmt->execute(array_merge([$beforeStartDate], $keys));

        $labels = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            // Ascending, so the last row written for a key is its most
            // recent year.
            $labels[(string) $row['name_dob_blind_index']] = (string) $row['label'];
        }

        return $labels;
    }

    public function updateIntendedSection(int $id, ?int $sectionId): void
    {
        $stmt = $this->pdo->prepare('UPDATE registration_requests SET intended_section_id = ? WHERE id = ?');
        $stmt->execute([$sectionId, $id]);
    }

    /**
     * The other half of IT-18's « Réinitialiser »: the intended section of
     * every accepted request of one target year, cleared in one statement.
     *
     * Accepted requests only. A pending or refused request has no place on
     * the Passage page, so the button that empties that page has no
     * business touching one.
     *
     * Only the rows that HAD a section are touched, so the count the
     * statement reports is the same on every engine — MySQL counts the rows
     * it changed, SQLite the rows it matched — and is what the journal line
     * of a reset says (issue #1499). A row already without one stays as it
     * was either way.
     *
     * @return int how many requests lost their intended section
     */
    public function clearIntendedSectionsForYear(int $scoutYearId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE registration_requests SET intended_section_id = NULL
              WHERE scout_year_id = ? AND status = 'accepted' AND intended_section_id IS NOT NULL"
        );
        $stmt->execute([$scoutYearId]);

        return $stmt->rowCount();
    }

    public function updateFeeCategory(int $id, ?int $feeCategoryId): void
    {
        $stmt = $this->pdo->prepare('UPDATE registration_requests SET fee_category_id = ? WHERE id = ?');
        $stmt->execute([$feeCategoryId, $id]);
    }

    /**
     * Runs $work in one transaction on this repository's connection — or
     * inside the one already open, which then decides. What the decision
     * dialog needs (Service\RequestDecisionService::decide()): its status
     * and its note land together or not at all. updateStatus(),
     * linkToMemberAndEncode() and deleteById() go through it too, so the
     * decision e-mails they supersede or delete (issue #843, IT-05) commit
     * or roll back with whatever transaction they run in.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transactional(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $work();
        }

        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The advisory-lock name the automatic acceptance (issue #843, IT-10)
     * takes for one slot — branch × year in branch — of one scout year:
     * one pass at a time per slot, which is what keeps « one request at a
     * time, recomputed after each » true when two passes overlap. Far
     * below GET_LOCK()'s 64 characters.
     */
    public static function autoAcceptLockName(int $scoutYearId, int $ageBranchId, int $yearInBranch): string
    {
        return 'registration_auto_accept:' . $scoutYearId . ':' . $ageBranchId . ':' . $yearInBranch;
    }

    /**
     * Takes the automatic acceptance's lock on one slot — timeout 0, never
     * a wait (Core\Database\AdvisoryLock): false when another pass holds
     * it, and that pass is the one working on the slot. Always true on
     * SQLite, which has no GET_LOCK() and never runs two passes at once.
     */
    public function acquireAutoAcceptLock(int $scoutYearId, int $ageBranchId, int $yearInBranch): bool
    {
        return AdvisoryLock::acquire($this->pdo, self::autoAcceptLockName($scoutYearId, $ageBranchId, $yearInBranch));
    }

    public function releaseAutoAcceptLock(int $scoutYearId, int $ageBranchId, int $yearInBranch): void
    {
        AdvisoryLock::release($this->pdo, self::autoAcceptLockName($scoutYearId, $ageBranchId, $yearInBranch));
    }

    /**
     * The status of request $id read under a row lock (`FOR UPDATE`, held
     * until the enclosing transaction ends; nothing on SQLite, which has
     * no row locks and serialises writers anyway), or null when the
     * request is gone. The automatic acceptance reads it inside the
     * transaction of its decision: a decision a chief took meanwhile is
     * committed — or waited for — before it looks, so the site never
     * overrides one.
     */
    public function lockStatusForDecision(int $id): ?string
    {
        $forUpdate = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare('SELECT status FROM registration_requests WHERE id = ?' . $forUpdate);
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();

        return $status === false ? null : (string) $status;
    }

    /**
     * Chiffré au repos, jamais journalisé (module spec's own stricter
     * privacy rule for this one field — Controller\
     * RegistrationRequestController::saveNotes() never logs its content,
     * only that a save happened).
     */
    public function updateInternalNotes(int $id, ?string $notes): void
    {
        $stmt = $this->pdo->prepare('UPDATE registration_requests SET internal_notes_encrypted = ? WHERE id = ?');
        $stmt->execute([$notes !== null && $notes !== '' ? $this->encryption->encrypt(
            $notes,
            'registration_requests.internal_notes'
        ) : null,
            $id]);
    }

    /**
     * The request already linked to $memberId, if any — Service\
     * ReconciliationService's manual-link pre-check ("refuser un numéro
     * déjà lié à une autre demande"), backed either way by
     * idx_rr_linked_member's UNIQUE constraint at the database level.
     */
    public function findByLinkedMemberId(int $memberId): ?RegistrationRequest
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_requests WHERE linked_member_id = ?');
        $stmt->execute([$memberId]);

        return $this->hydrateAll($stmt->fetchAll(\PDO::FETCH_ASSOC))[0] ?? null;
    }

    /**
     * The one write both the automatic reconciliation match and the
     * manual Desk-tiers-number link go through (module spec: "un seul
     * chemin de code, pas deux") — sets the migration target and moves
     * status to 'encoded' in one statement.
     *
     * $decision, when given, is recorded as the request's last decision
     * (issue #1456) — Service\MigrationService passes one only when the
     * link turns a request that was not accepted into an encoded one.
     */
    public function linkToMemberAndEncode(
        int $id,
        int $memberId,
        \DateTimeImmutable $finalAt,
        ?DecisionAuthor $decision = null
    ): void {
        $this->transactional(function () use ($id, $memberId, $finalAt, $decision): void {
            $sql = "UPDATE registration_requests SET linked_member_id = ?, status = 'encoded', final_at = ?";
            $parameters = [$memberId, $finalAt->format('Y-m-d H:i:s')];
            if ($decision !== null) {
                $sql .= ', decided_at = ?, decided_by_user_account_id = ?';
                $parameters[] = $decision->at->format('Y-m-d H:i:s');
                $parameters[] = $decision->userAccountId;
            }
            $stmt = $this->pdo->prepare($sql . ' WHERE id = ?');
            $parameters[] = $id;
            $stmt->execute($parameters);

            // Encoding keeps an acceptance what it was: its e-mails still
            // describe the decision. A request linked from any other state
            // (the manual link does not ask) has just become an acceptance,
            // and whatever was written for its earlier decision is obsolete,
            // exactly as in updateStatus().
            $this->decisionEmails->supersedeForRequest(
                $id,
                new \DateTimeImmutable(),
                DecisionEmail::DECISION_ACCEPTED
            );
        });
    }

    /**
     * Ids of every request in a FINAL state whose final_at is at or before
     * $cutoff — Task\PurgeRegistrationRequestsHandler's own candidate set.
     * Ids only: a row about to be deleted outright is never worth
     * decrypting.
     *
     * @return array<int>
     */
    public function findFinalIdsOlderThan(\DateTimeImmutable $cutoff): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM registration_requests
             WHERE status IN ('encoded', 'refused', 'withdrawn') AND final_at IS NOT NULL AND final_at <= ?"
        );
        $stmt->execute([$cutoff->format('Y-m-d H:i:s')]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Permanent deletion — cascades to registration_request_siblings and
     * registration_secondary_emails via their own ON DELETE CASCADE. The
     * request's decision e-mails (issue #843, R7) are deleted explicitly
     * first, in the same transaction, so the retention purge removes them
     * whether or not the engine enforces their own cascade.
     */
    public function deleteById(int $id): void
    {
        $this->transactional(function () use ($id): void {
            $this->decisionEmails->deleteForRequest($id);

            $stmt = $this->pdo->prepare('DELETE FROM registration_requests WHERE id = ?');
            $stmt->execute([$id]);
        });
    }

    public static function normalizeEmail(string $email): string
    {
        return EncryptionService::normalizeEmailForIndex($email);
    }

    /**
     * Comparison-only key, never displayed.
     *
     * The rule itself moved into the core (`Core\Member\NameDobKey`) when
     * a second consumer appeared — the duplicate detector for members
     * re-created in Desk. "Is this the same person?" is a question about
     * members, not about registration requests, and two normalisations of
     * it would be one edit away from disagreeing; a blind index that
     * misses answers "not found" rather than failing, which is the worst
     * way for that to go wrong. This forwarder stays because it is what
     * this module's own call sites and tests grip.
     */
    public static function normalizeForNameDobBlindIndex(string $lastName, string $firstName, string $birthDate): string
    {
        return NameDobKey::normalize($lastName, $firstName, $birthDate);
    }

    /**
     * Every row, hydrated, with the date its current decision's e-mail
     * first went out — read in one query for the whole set rather than one
     * per request (Repository\DecisionEmailRepository::
     * firstSentAtByRequest()).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, RegistrationRequest>
     */
    private function hydrateAll(array $rows): array
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $sentAt = $this->decisionEmails->firstSentAtByRequest($ids);
        $communicated = $this->decisionEmails->communicatedElsewhereByRequest($ids);

        return array_map(function (array $row) use ($sentAt, $communicated): RegistrationRequest {
            // Only the e-mail of the decision the request holds NOW: a
            // refused request whose acceptance e-mail went out earlier owes
            // its refusal e-mail, and is not "sent".
            $decision = DecisionEmail::decisionForStatus((string) $row['status']);
            $id = (int) $row['id'];

            return $this->hydrate(
                $row,
                $decision !== null ? ($sentAt[$id][$decision] ?? null) : null,
                $decision !== null && isset($communicated[$id][$decision])
            );
        }, $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(
        array $row,
        ?\DateTimeImmutable $decisionEmailSentAt,
        bool $decisionCommunicatedElsewhere = false
    ): RegistrationRequest {
        return new RegistrationRequest(
            id: (int) $row['id'],
            scoutYearId: (int) $row['scout_year_id'],
            parentName: $this->encryption->decrypt($row['parent_name_encrypted'], 'registration_requests.parent_name'),
            childLastName: $this->encryption->decrypt(
                $row['child_last_name_encrypted'],
                'registration_requests.child_last_name'
            ),
            childFirstName: $this->encryption->decrypt(
                $row['child_first_name_encrypted'],
                'registration_requests.child_first_name'
            ),
            gender: $this->encryption->decrypt($row['gender_encrypted'], 'registration_requests.gender'),
            birthDate: $this->encryption->decrypt($row['birth_date_encrypted'], 'registration_requests.birth_date'),
            street: $this->encryption->decrypt($row['street_encrypted'], 'registration_requests.street'),
            number: $this->encryption->decrypt($row['number_encrypted'], 'registration_requests.number'),
            postalCode: $this->encryption->decrypt($row['postal_code_encrypted'], 'registration_requests.postal_code'),
            city: $this->encryption->decrypt($row['city_encrypted'], 'registration_requests.city'),
            email: $this->encryption->decrypt($row['email_encrypted'], 'registration_requests.email'),
            phone1: $this->encryption->decrypt($row['phone1_encrypted'], 'registration_requests.phone1'),
            phone2: $row['phone2_encrypted'] !== null
                ? $this->encryption->decrypt($row['phone2_encrypted'], 'registration_requests.phone2')
                : null,
            remarks: $row['remarks_encrypted'] !== null
                ? $this->encryption->decrypt($row['remarks_encrypted'], 'registration_requests.remarks')
                : null,
            desiredSectionId: $row['desired_section_id'] !== null ? (int) $row['desired_section_id'] : null,
            status: (string) $row['status'],
            receivedAt: DateInput::requireFromStorage((string) $row['received_at'], 'received_at'),
            intendedSectionId: $row['intended_section_id'] !== null ? (int) $row['intended_section_id'] : null,
            feeCategoryId: $row['fee_category_id'] !== null ? (int) $row['fee_category_id'] : null,
            internalNotes: $row['internal_notes_encrypted'] !== null
                ? $this->encryption->decrypt($row['internal_notes_encrypted'], 'registration_requests.internal_notes')
                : null,
            linkedMemberId: $row['linked_member_id'] !== null ? (int) $row['linked_member_id'] : null,
            decisionEmailSentAt: $decisionEmailSentAt,
            finalAt: DateInput::fromStorage($row['final_at'] === null ? null : (string) $row['final_at']),
            previousUnitAnswer: $row['previous_unit_answer'] !== null
                ? (string) $row['previous_unit_answer']
                : null,
            previousUnitName: $row['previous_unit_name_encrypted'] !== null
                ? $this->encryption->decrypt(
                    $row['previous_unit_name_encrypted'],
                    'registration_requests.previous_unit_name'
                )
                : null,
            refusalReason: self::normalizeRefusalReason(
                isset($row['refusal_reason']) ? (string) $row['refusal_reason'] : null
            ),
            decisionCommunicatedElsewhere: $decisionCommunicatedElsewhere,
            decidedAt: DateInput::fromStorage(
                isset($row['decided_at']) ? (string) $row['decided_at'] : null
            ),
            decidedByUserAccountId: isset($row['decided_by_user_account_id'])
                ? (int) $row['decided_by_user_account_id']
                : null
        );
    }

    /**
     * The column is an ENUM of two reasons plus NULL (schema.sql). Anything
     * else is no known reason — never a value MySQL would coerce to the
     * empty string, and never one a reading would mistake for « Pas de
     * place ».
     */
    private static function normalizeRefusalReason(?string $reason): ?string
    {
        return isset(RegistrationRequest::REFUSAL_REASON_LABELS[(string) $reason]) ? $reason : null;
    }

    /**
     * The column is an ENUM of two values plus NULL, and NULL carries its
     * own meaning — « the question was not put » (schema.sql). Anything
     * that is neither answer lands there rather than in a value MySQL
     * would silently coerce to the empty string.
     */
    private static function normalizePreviousUnitAnswer(?string $answer): ?string
    {
        return in_array(
            $answer,
            [RegistrationRequest::PREVIOUS_UNIT_NO, RegistrationRequest::PREVIOUS_UNIT_YES],
            true
        ) ? $answer : null;
    }
}
