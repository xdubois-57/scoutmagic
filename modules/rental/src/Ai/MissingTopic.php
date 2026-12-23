<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * What a point the model proposes is about (#2002): the stable code that
 * lets the site check the point against the booking, rather than trusting
 * a sentence.
 *
 * Three families:
 * - a **field** of the booking — asked only while the booking says it is
 *   not filled in ({@see BookingFile::lets()});
 * - a **step** of the booking's life — the contract, the payments, the
 *   conditions, the confirmation, the date of the request. The site follows
 *   those itself: they are never a question for the renter, whatever the
 *   model thinks of them;
 * - **other** — a question of substance the form has no field for, kept as
 *   the model wrote it, for the manager to judge.
 */
enum MissingTopic: string
{
    case NAME = 'name';
    case EMAIL = 'email';
    case PHONE = 'phone';
    case ORGANISATION = 'organisation';
    case BILLING = 'billing';
    case DATES = 'dates';
    case HOURS = 'hours';
    case PERSONS = 'persons';
    case CATEGORY = 'category';
    case PURPOSE = 'purpose';
    case REQUEST_DATE = 'request_date';
    case CONDITIONS = 'conditions';
    case CONTRACT = 'contract';
    case PAYMENT = 'payment';
    case SECURITY_DEPOSIT = 'security_deposit';
    case CONFIRMATION = 'confirmation';
    case OTHER = 'other';

    /** A field of the booking, which the site knows to be filled in or not. */
    public function isField(): bool
    {
        return in_array($this, self::fields(), true);
    }

    /** A step the site follows itself, never asked of the renter. */
    public function isStep(): bool
    {
        return !$this->isField() && $this !== self::OTHER;
    }

    /** @return list<self> */
    public static function fields(): array
    {
        return [
            self::NAME,
            self::EMAIL,
            self::PHONE,
            self::ORGANISATION,
            self::BILLING,
            self::DATES,
            self::HOURS,
            self::PERSONS,
            self::CATEGORY,
            self::PURPOSE,
        ];
    }

    /** The field's name, as the model reads it in the booking file. */
    public function label(): string
    {
        return match ($this) {
            self::NAME => 'Nom du locataire',
            self::EMAIL => 'Adresse e-mail du locataire',
            self::PHONE => 'Téléphone du locataire',
            self::ORGANISATION => 'Organisation du locataire',
            self::BILLING => 'Coordonnées de facturation',
            self::DATES => 'Dates d\'arrivée et de départ',
            self::HOURS => 'Heures d\'arrivée et de départ',
            self::PERSONS => 'Nombre de personnes',
            self::CATEGORY => 'Type d\'organisation',
            self::PURPOSE => 'Objet de la location',
            self::REQUEST_DATE => 'Date de la demande',
            self::CONDITIONS => 'Conditions de location',
            self::CONTRACT => 'Contrat',
            self::PAYMENT => 'Acompte et solde',
            self::SECURITY_DEPOSIT => 'Caution',
            self::CONFIRMATION => 'Confirmation de la réservation',
            self::OTHER => 'Autre précision',
        };
    }
}
