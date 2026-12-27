<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

/**
 * How a certificate's function was found, or why it was not (issue #2156).
 *
 * The first two cases name a function. The others are doubts the site does
 * not settle: the line says which one, is not ticked in advance, and stays
 * tickable by hand.
 */
enum FunctionSource: string
{
    /** The function held in the section the certificate names. */
    case Section = 'section';

    /** The certificate names no section: the main function of the year. */
    case Main = 'main';

    case SeveralSections = 'several_sections';
    case UnknownSection = 'unknown_section';

    /** No function at all that year, the member's absence that year included. */
    case NoFunction = 'no_function';

    /** Functions that year, none of them in the section named. */
    case NotInSection = 'not_in_section';

    /** Several functions in the section named, the main one not among them. */
    case SeveralFunctions = 'several_functions';
}
