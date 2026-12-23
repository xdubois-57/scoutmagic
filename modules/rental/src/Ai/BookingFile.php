<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

use Core\Service\DateInput;
use Modules\Rental\Booking\BookingJourney;
use Modules\Rental\Booking\BookingMilestone;
use Modules\Rental\Booking\RentalBooking;

/**
 * The booking as it stands, as the model is told it when asked what is
 * left to ask the renter (#2002) — and the rule its answer is held to.
 *
 * Before #2002 the model read the request form alone, and asked again for
 * the name, the phone number, the hours and the deposit of a booking whose
 * contract was already countersigned: nothing told it that the site knew
 * them. Now it reads the file, but **states, never values** — « téléphone
 * renseigné », not the number; the steps of the booking by their name and
 * whether they are done, never their amounts or dates. The renter's own
 * words (the purpose, the message of the request) go as before, with the
 * addresses, phone numbers and known names masked (`RequestSummary`).
 *
 * The states are worked out by the callers from the rules that already
 * hold them (`BookingMilestones`, `BillingIdentity`, the asset's settings):
 * nothing here decides what a booking needs.
 */
final class BookingFile
{
    /** The renter's purpose, bounded: a line of the form, not a letter. */
    public const PURPOSE_CHARACTERS = 300;

    /** The renter's message with the request, bounded so the file stays whole in its frame. */
    public const COMMENT_CHARACTERS = 1500;

    /**
     * @param array<string, FactState> $fields by `MissingTopic` value, the fields only
     * @param list<string> $lines what the model reads, in order
     */
    private function __construct(
        private array $fields,
        private array $lines
    ) {
    }

    /**
     * @param ?string $categoryLabel the renter's type of organisation, when one was chosen
     * @param bool $assetHasCategories whether the asset prices by type of organisation at all
     * @param FactState $billing whether the billing details are complete, or unknown
     * @param list<BookingMilestone>|null $milestones the booking's steps, null when unknown
     */
    public static function of(
        RentalBooking $booking,
        string $assetName,
        ?string $arrivalTime,
        ?string $departureTime,
        ?string $categoryLabel,
        bool $assetHasCategories,
        FactState $billing,
        ?array $milestones
    ): self {
        $filled = static fn(?string $value): FactState => trim((string) $value) !== ''
            ? FactState::PRESENT
            : FactState::ABSENT;
        $hours = self::hours($arrivalTime, $departureTime);
        // A category the booking names but the asset no longer has (deleted
        // since) was chosen: unknown, never « not filled in ».
        $category = match (true) {
            $categoryLabel !== null && trim($categoryLabel) !== '' => FactState::PRESENT,
            $booking->renterCategoryId !== null => FactState::UNKNOWN,
            $assetHasCategories => FactState::ABSENT,
            default => FactState::NOT_APPLICABLE,
        };

        $fields = [
            MissingTopic::NAME->value => $filled($booking->renterName),
            MissingTopic::EMAIL->value => $filled($booking->renterEmail),
            MissingTopic::PHONE->value => $filled($booking->renterPhone),
            MissingTopic::ORGANISATION->value => $filled($booking->renterOrganisation),
            MissingTopic::BILLING->value => $billing,
            MissingTopic::DATES->value => $booking->arrivalDate !== '' && $booking->departureDate !== ''
                ? FactState::PRESENT
                : FactState::ABSENT,
            // Both hours, or the one the asset leaves open may still be asked.
            MissingTopic::HOURS->value => trim((string) $arrivalTime) !== '' && trim((string) $departureTime) !== ''
                ? FactState::PRESENT
                : FactState::ABSENT,
            MissingTopic::PERSONS->value => $booking->estimatedPersons !== null
                ? FactState::PRESENT
                : FactState::ABSENT,
            MissingTopic::CATEGORY->value => $category,
            MissingTopic::PURPOSE->value => $filled($booking->purpose),
        ];

        $lines = [
            'Bien : ' . $assetName,
            'Statut : ' . $booking->status->label(),
            'Demande reçue le : ' . $booking->receivedAt->format('d/m/Y'),
            'Arrivée : ' . self::day($booking->arrivalDate),
            'Départ : ' . self::day($booking->departureDate),
            'Heures d\'arrivée et de départ fixées par le bien : ' . ($hours ?? FactState::ABSENT->label()),
            'Personnes annoncées : ' . (
                $booking->estimatedPersons !== null
                    ? (string) $booking->estimatedPersons
                    : FactState::ABSENT->label()
            ),
            'Type d\'organisation : '
                . ($category === FactState::PRESENT ? (string) $categoryLabel : $category->label()),
            '',
            // The values are never sent: the model only needs to know the
            // site has them, so that it never asks for them again.
            'Coordonnées connues du site (leur contenu ne t\'est pas transmis) :',
        ];
        foreach ([MissingTopic::NAME, MissingTopic::EMAIL, MissingTopic::PHONE, MissingTopic::ORGANISATION,
            MissingTopic::BILLING] as $topic) {
            $lines[] = '- ' . $topic->label() . ' : ' . $fields[$topic->value]->label();
        }

        $lines[] = '';
        $lines[] = 'Conditions de location : ' . (
            $booking->conditionsAcceptedAt !== null
                ? 'acceptées par le locataire le ' . $booking->conditionsAcceptedAt->format('d/m/Y')
                : 'aucune acceptation enregistrée par le site'
        );

        $lines[] = '';
        if ($milestones === null) {
            $lines[] = 'Étapes du dossier : inconnues.';
        } else {
            $lines[] = 'Étapes du dossier, suivies par le site :';
            foreach ($milestones as $milestone) {
                if ($milestone->isState) {
                    continue;
                }
                $lines[] = '- ' . $milestone->label . ' : ' . (
                    $milestone->isDone ? 'fait' : ($milestone->isApplicable ? 'à venir' : 'sans objet')
                );
            }
            $next = BookingJourney::firstOutstanding($milestones);
            $lines[] = 'Prochaine étape : ' . ($next !== null ? $next->label : 'aucune');
        }

        // The renter's own words come last, each bounded: however long they
        // wrote, the facts above always reach the model whole.
        $lines[] = '';
        $lines[] = 'Objet : '
            . self::bounded(RequestSummary::free($booking->purpose, $booking), self::PURPOSE_CHARACTERS);
        $lines[] = 'Message du locataire avec sa demande : '
            . self::bounded(RequestSummary::free($booking->renterComment, $booking), self::COMMENT_CHARACTERS);

        return new self($fields, $lines);
    }

    /** What the model reads: the booking, one fact per line. */
    public function text(): string
    {
        return implode("\n", $this->lines);
    }

    public function state(MissingTopic $topic): FactState
    {
        return $this->fields[$topic->value] ?? FactState::UNKNOWN;
    }

    /**
     * Whether a point on $topic may be put to the renter: a field only
     * while the booking says it is not filled in — never one it has, one
     * that does not apply, or one the site could not read; a step never,
     * the site follows those itself; anything else, for the manager to
     * judge.
     */
    public function lets(MissingTopic $topic): bool
    {
        if ($topic === MissingTopic::OTHER) {
            return true;
        }

        return $topic->isField() && $this->state($topic) === FactState::ABSENT;
    }

    private static function bounded(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . ' […]' : $text;
    }

    private static function hours(?string $arrival, ?string $departure): ?string
    {
        $parts = [];
        if ($arrival !== null && trim($arrival) !== '') {
            $parts[] = 'arrivée à ' . trim($arrival);
        }
        if ($departure !== null && trim($departure) !== '') {
            $parts[] = 'départ à ' . trim($departure);
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    private static function day(string $date): string
    {
        $parsed = DateInput::parse('!Y-m-d', $date);

        return $parsed !== null ? $parsed->format('d/m/Y') : $date;
    }
}
