<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * The legal bases a processing may rest on (GDPR articles 6.1 and 9.2),
 * with the abbreviations docs/privacy/inventory.md uses.
 *
 * Closed, like DataSubjectCategory: the notice states them in its own
 * words, and a free string per module would be twenty spellings of
 * « intérêt légitime ».
 */
enum LegalBasis: string
{
    /** IL — art. 6.1.f. */
    case LegitimateInterest = 'legitimate_interest';

    /** PC — art. 6.1.b, a contract or the steps before one. */
    case Contract = 'contract';

    /** OL — art. 6.1.c. */
    case LegalObligation = 'legal_obligation';

    /** AC — art. 6.1.a. */
    case Consent = 'consent';

    /** CE — art. 9.2.a, for special categories (health). */
    case ExplicitConsent = 'explicit_consent';

    public function label(): string
    {
        return match ($this) {
            self::LegitimateInterest => 'Intérêt légitime de l\'unité',
            self::Contract => 'Exécution d\'un contrat ou mesures prises à votre demande avant celui-ci',
            self::LegalObligation => 'Obligation légale',
            self::Consent => 'Votre accord',
            self::ExplicitConsent => 'Votre consentement explicite',
        };
    }

    public function article(): string
    {
        return match ($this) {
            self::LegitimateInterest => 'article 6.1.f',
            self::Contract => 'article 6.1.b',
            self::LegalObligation => 'article 6.1.c',
            self::Consent => 'article 6.1.a',
            self::ExplicitConsent => 'article 9.2.a',
        };
    }
}
