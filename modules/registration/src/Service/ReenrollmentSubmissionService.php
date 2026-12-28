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
 * - **Only what this family changed is written.** Each card carries the
 *   fingerprint of the answer it was drawn with (`seen`). A card sent back as
 *   it was drawn is left alone even when somebody else saved another answer
 *   since; a card that was edited AND saved elsewhere since is reported
 *   rather than silently replaced.
 * - **A child left blank is allowed** and stays « Sans réponse »; a child
 *   with something typed but no answer chosen is an error.
 *
 * Who may answer for whom is NOT decided here: the controller checks
 * ReenrollmentFormService::mayAnswerFor() for every child sent.
 *
 * @phpstan-type Entry array{
 *   decision: string,
 *   preferred: int,
 *   comment: string,
 *   friends: list<string>,
 *   seen: string
 * }
 * @phpstan-type Card array{
 *   member_id: int,
 *   display_name: string,
 *   asks_section: bool,
 *   asks_friends: bool,
 *   friend_wish_limit: int,
 *   arrival_sections: array<int, array{id: int, label: string}>,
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
                'seen' => self::text($fields['seen'] ?? ''),
            ];
        }

        return $entries;
    }

    /**
     * Run a submission's check and write with no other one in between.
     *
     * @template T of object
     * @param array<int, Entry> $entries
     * @param callable(): T $work
     * @return T|null null when another submission is being recorded
     */
    public function exclusively(array $entries, callable $work): ?object
    {
        return $this->reenrollmentService->exclusively(array_keys($entries), $work);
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
            if (self::conflicts($card, $entry)) {
                $messages[] = 'Une autre réponse pour ' . $card['display_name'] . ' a été enregistrée pendant que'
                    . ' vous remplissiez la page. Vérifiez la vôtre, puis enregistrez à nouveau pour la remplacer.';
            }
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
     * The fingerprint of the answer a card is drawn with.
     *
     * @param Card $card
     */
    public static function fingerprint(array $card): string
    {
        $answer = $card['answer'];

        return self::hash($card, [
            'decision' => $answer->decision ?? '',
            'preferred' => (int) ($answer->preferredSectionId ?? 0),
            'comment' => (string) ($answer->familyComment ?? ''),
            'friends' => $answer === null ? [] : array_values(array_map(
                static fn(FriendWish $wish): string => $wish->rawName,
                $answer->friendWishesWithin($card['friend_wish_limit'])
            )),
            'seen' => '',
        ]);
    }

    /**
     * Whether a card came back as it was drawn.
     *
     * @param Card $card
     * @param Entry $entry
     */
    public static function untouched(array $card, array $entry): bool
    {
        return self::hash($card, $entry) === $entry['seen'];
    }

    /**
     * Whether a card drawn before another save was edited too.
     *
     * @param Card $card
     * @param Entry $entry
     */
    public static function conflicts(array $card, array $entry): bool
    {
        if ($entry['seen'] === '' || !self::hasDecision($entry)) {
            return false;
        }

        $typed = self::hash($card, $entry);
        $stored = self::fingerprint($card);

        return $entry['seen'] !== $stored && $typed !== $stored && $typed !== $entry['seen'];
    }

    /**
     * One form of an answer, typed or stored, holding only what the card
     * shows: a field it does not show cannot have been changed there.
     *
     * @param Card $card
     * @param Entry $entry
     */
    private static function hash(array $card, array $entry): string
    {
        $staying = $entry['decision'] !== ReenrollmentAnswer::DECISION_LEAVING;
        $offered = array_column($card['arrival_sections'], 'id');
        $friends = array_values(array_filter(
            array_map('trim', $entry['friends']),
            static fn(string $name): bool => $name !== ''
        ));
        $keepsSection = $staying && $card['asks_section'] && in_array($entry['preferred'], $offered, true);

        $shown = [
            $entry['decision'],
            $keepsSection ? $entry['preferred'] : 0,
            trim(str_replace("\r\n", "\n", $entry['comment'])),
            $staying && $card['asks_friends'] ? array_slice($friends, 0, $card['friend_wish_limit']) : [],
        ];

        return hash('sha256', (string) json_encode($shown, JSON_INVALID_UTF8_SUBSTITUTE));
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

            $typed = self::hash($card, $entry);
            // As stored, or as it was drawn: this family changed nothing.
            if ($card['answer'] !== null && ($typed === self::fingerprint($card) || $typed === $entry['seen'])) {
                continue;
            }

            // Only a section the card offered this child is kept (#1274): a
            // forged id is no preference, as « Peu importe » is.
            $changes[] = [$card, $entry, $this->formService->permittedPreference(
                $card['member_id'],
                $publicYearId,
                $publicYearLabel,
                $entry['preferred']
            )];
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
}
