<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * What is left to ask the renter, once the model's answer has been held
 * to the booking (#2002) — or why there is nothing to show.
 *
 * Three outcomes, and the page tells them apart:
 * - **points** to ask, each one the booking allows (`BookingFile::lets()`);
 * - **none**: the model answered, and nothing it proposed is left to ask —
 *   « Aucune précision supplémentaire identifiée. », with no draft;
 * - **failed**: no model, no answer, or an answer that is not the shape
 *   asked for. Never shown as « nothing is missing »: nothing was checked.
 *
 * The model's points are sorted by the code each one carries, not by
 * reading their wording: a point on a field the booking has, on a field
 * that does not apply, or on a step the site follows itself (the contract,
 * the payments, the conditions) is dropped, whatever the sentence says.
 */
final class MissingInformation
{
    public const NONE_FOUND = 'Aucune précision supplémentaire identifiée.';

    /** The most points shown: a message of questions, not a questionnaire. */
    public const MAX_POINTS = 6;

    /** The longest point kept: one sentence. */
    public const MAX_POINT_LENGTH = 240;

    /** The answer the model is asked for, as the connector's schema. */
    public const RESPONSE_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'points' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'topic' => ['type' => 'string'],
                        'text' => ['type' => 'string'],
                    ],
                    'required' => ['topic', 'text'],
                ],
            ],
        ],
        'required' => ['points'],
    ];

    /**
     * @param list<string> $items
     */
    private function __construct(
        public readonly bool $failed,
        public readonly array $items,
        /** The booking's next step, in the site's own words — never the model's. */
        public readonly ?string $nextStep = null
    ) {
    }

    public static function failed(): self
    {
        return new self(true, []);
    }

    /**
     * The model's answer, held to $file. Null, anything but an object with
     * a list of points, or a list none of whose points has the shape asked
     * for (a known code and a text), is a failure: only an empty list, or
     * points the booking rules out, mean that nothing is left to ask.
     */
    public static function fromAnswer(?string $answer, BookingFile $file): self
    {
        $decoded = $answer !== null ? json_decode(self::stripFence($answer), true) : null;
        if (!is_array($decoded) || !array_key_exists('points', $decoded) || !is_array($decoded['points'])
            || !array_is_list($decoded['points'])) {
            return self::failed();
        }

        $items = [];
        $wellFormed = 0;
        foreach ($decoded['points'] as $point) {
            if (!is_array($point) || !is_string($point['topic'] ?? null) || !is_string($point['text'] ?? null)) {
                continue;
            }
            $topic = MissingTopic::tryFrom(trim($point['topic']));
            $text = trim((string) preg_replace('/\s+/u', ' ', $point['text']));
            $text = trim((string) preg_replace('/^(?:[-*•–]|\d+[.)])\s*/u', '', $text));
            if ($topic === null || $text === '') {
                continue;
            }
            $wellFormed++;
            if (!$file->lets($topic)) {
                continue;
            }
            // One sentence a point: two questions in one text are two points.
            foreach (preg_split('/(?<=[.?!…])\s+(?=\S)/u', $text) ?: [] as $sentence) {
                $sentence = mb_substr(trim($sentence), 0, self::MAX_POINT_LENGTH);
                if ($sentence !== '') {
                    // The same question twice is asked once, in its first wording.
                    $items[mb_strtolower($sentence)] ??= $sentence;
                }
            }
        }
        if ($decoded['points'] !== [] && $wellFormed === 0) {
            return self::failed();
        }

        return new self(false, array_slice(array_values($items), 0, self::MAX_POINTS));
    }

    public function withNextStep(?string $nextStep): self
    {
        return new self($this->failed, $this->items, $nextStep);
    }

    /** Whether the model answered and nothing is left to ask. */
    public function isNone(): bool
    {
        return !$this->failed && $this->items === [];
    }

    /** The draft asking for the points; empty when there is none to ask. */
    public function draft(): string
    {
        return $this->items === [] ? '' : ClarificationDraft::message($this->items);
    }

    /** A model that wraps its JSON in a code fence despite being told not to. */
    private static function stripFence(string $answer): string
    {
        $answer = trim($answer);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/su', $answer, $matches) === 1) {
            return $matches[1];
        }

        return $answer;
    }
}
