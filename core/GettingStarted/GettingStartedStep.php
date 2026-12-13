<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\GettingStarted;

/**
 * The steps of the « Bien démarrer dans votre unité » card a person can
 * mark themselves (ARCHITECTURE.md §8.131, #1812) — and only those.
 *
 * The site cannot know whether an agenda really subscribed to the personal
 * feed, nor whether a family has all the addresses it wants, so these two
 * steps carry « C'est fait » and « Pas utile ». The three others (installing
 * the application, a digital key, the notifications) are read from the
 * device and from the welcome dialog's answers every time, and offer no
 * mark: a mark there could only contradict what the site already knows.
 */
enum GettingStartedStep: string
{
    case Calendar = 'calendar';
    case FamilyEmail = 'family_email';

    /** The line's own wording on the card, for the account's data export. */
    public function label(): string
    {
        return match ($this) {
            self::Calendar => 'Abonner mon calendrier',
            self::FamilyEmail => 'Ajouter une adresse e-mail familiale',
        };
    }
}
