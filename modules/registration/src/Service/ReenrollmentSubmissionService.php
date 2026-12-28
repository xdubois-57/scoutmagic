<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Modules\Registration\Repository\FriendWish;
use Modules\Registration\Repository\ReenrollmentAnswer;

/**
 * One press of « Enregistrer mes réponses »: what a family typed for all
 * of their children, judged as a whole and written as a whole (#2153).
 *
 * The page used to hold one form per child, so pressing one button saved
 * one child and threw the others' typing away. The rules of the single
 * form live here:
 *
 * - **All or nothing.** One child in error and nothing is written.
 * - **Only what changed is written.** An answer identical to the stored one
 *   is neither rewritten nor journaled again.
 * - **A child left blank is allowed** and stays « Sans réponse »; a child
 *   with something typed but no answer chosen is an error.
 *
 * Who may answer for whom is NOT decided here: the controller checks
 * ReenrollmentFormService::mayAnswerFor() for every child sent.
 *
 * @phpstan-type Entry array{decision: string, preferred: int, comment: string, friends: list<string>}
 * @phpstan-type Card array{
 *   member_id: int,
 *   display_name: string,
 *   asks_section: bool,
 *   asks_friends: bool,
 *   friend_wish_limit: int,
 *   answer: ?ReenrollmentAnswer
 * }
 */
class ReenrollmentSubmissionService
{
    public function __construct(
        private ReenrollmentFormService $formService,
        private ReenrollmentService $reenrollmentService
    ) {
    }

    /**
     * The `children[<member id>][…]` part of the body, shaped and nothing
     * more: no value is trusted yet.
     *
     * @return array<int, Entry>
     */
    public static function read(mixed $submitted): array
    {
        if (!is_array($submitted)) {
            return [];
        }

        $entries = [];
        foreach ($submitted as $memberId => $fields) {
            $fields = is_array($fields) ? $fields : [];
            $friends = [];
            foreach (is_array($fields['friend_names'] ?? null) ? $fields['friend_names'] : [] as $friend) {
                $friends[] = self::text($friend);
            }

            $entries[(int) $memberId] = [
                'decision' => self::text($fields['decision'] ?? ''),
                'preferred' => (int) self::text($fields['preferred_section_id'] ?? ''),
                'comment' => self::text($fields['family_comment'] ?? ''),
                'friends' => $friends,
            ];
        }

        return $entries;
    }

    /**
     * What stops the whole submission, in French, by member id.
     *
     * @param array<int, Entry> $entries
     * @param array<int, Card> $cards
     * @return array<int, string>
     */
    public function errors(array $entries, array $cards): array
    {
        $errors = [];
        foreach ($cards as $card) {
            $entry = $entries[$card['member_id']] ?? null;
            if ($entry === null) {
                continue;
            }

            $messages = [];
            if (!self::hasDecision($entry) && self::hasOtherInput($entry)) {
                $messages[] = 'Choisissez une réponse pour ' . $card['display_name'] . '.';
            }
            // The limits are the server's (issue #1544). Refused, never cut.
            $messages = [
                ...$messages,
                ...ReenrollmentService::lengthViolations($entry['comment'], $entry['friends']),
            ];

            if ($messages !== []) {
                $errors[$card['member_id']] = implode(' ', $messages);
            }
        }

        return $errors;
    }

    /**
     * Write every answer that differs from the stored one, in one
     * transaction. Call only when errors() found nothing.
     *
     * @param array<int, Entry> $entries
     * @param array<int, Card> $cards
     * @return list<string> the names of the children whose answer was written
     */
    public function save(
        array $entries,
        array $cards,
        int $publicYearId,
        string $publicYearLabel,
        int $targetYearId,
        ?int $userAccountId
    ): array {
        $changes = [];
        foreach ($cards as $card) {
            $entry = $entries[$card['member_id']] ?? null;
            if ($entry === null || !self::hasDecision($entry)) {
                continue;
            }

            // Only a section the card offered this child is kept (#1274): a
            // forged id is no preference, as « Peu importe » is.
            $preferred = $this->formService->permittedPreference(
                $card['member_id'],
                $publicYearId,
                $publicYearLabel,
                $entry['preferred']
            );
            if (self::differs($card, $entry, $preferred)) {
                $changes[] = [$card, $entry, $preferred];
            }
        }

        if ($changes === []) {
            return [];
        }

        $this->reenrollmentService->together(function () use (
            $changes,
            $publicYearId,
            $publicYearLabel,
            $targetYearId,
            $userAccountId
        ): void {
            foreach ($changes as [$card, $entry, $preferred]) {
                $this->reenrollmentService->recordAnswer(
                    $card['member_id'],
                    $targetYearId,
                    $entry['decision'],
                    $preferred,
                    $entry['comment'],
                    $entry['friends'],
                    $publicYearId,
                    $userAccountId,
                    // IT-17 — the branch this child is heading into, so a
                    // typed « Léo » is looked for among the children they
                    // will be placed with.
                    $this->formService->arrivalBranchIdFor($card['member_id'], $publicYearId, $publicYearLabel)
                );
            }
        });

        return array_map(static fn(array $change): string => $change[0]['display_name'], $changes);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param Entry $entry */
    private static function hasDecision(array $entry): bool
    {
        return in_array(
            $entry['decision'],
            [ReenrollmentAnswer::DECISION_REENROLLED, ReenrollmentAnswer::DECISION_LEAVING],
            true
        );
    }

    /** @param Entry $entry */
    private static function hasOtherInput(array $entry): bool
    {
        return $entry['preferred'] > 0
            || trim($entry['comment']) !== ''
            || array_filter($entry['friends'], static fn(string $name): bool => trim($name) !== '') !== [];
    }

    /**
     * Whether the family changed anything they were asked about — a field
     * the card does not show cannot have been changed by them.
     *
     * @param Card $card
     * @param Entry $entry
     */
    private static function differs(array $card, array $entry, ?int $preferred): bool
    {
        $answer = $card['answer'];
        if ($answer === null || $answer->decision !== $entry['decision']) {
            return true;
        }

        $comment = static fn(string $value): string => trim(str_replace("\r\n", "\n", $value));
        if ($comment((string) $answer->familyComment) !== $comment($entry['comment'])) {
            return true;
        }
        if ($entry['decision'] === ReenrollmentAnswer::DECISION_LEAVING) {
            return false;
        }
        if ($card['asks_section'] && $answer->preferredSectionId !== $preferred) {
            return true;
        }
        if (!$card['asks_friends']) {
            return false;
        }

        $typed = array_values(array_filter(
            array_map('trim', $entry['friends']),
            static fn(string $name): bool => $name !== ''
        ));
        $stored = array_values(array_map(
            static fn(FriendWish $wish): string => $wish->rawName,
            $answer->friendWishesWithin($card['friend_wish_limit'])
        ));

        return array_slice($typed, 0, $card['friend_wish_limit']) !== $stored;
    }
}
