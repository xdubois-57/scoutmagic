<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Llm;

/**
 * The register of every class that sends a request to an AI provider
 * (issue #1585, SECURITY.md § 18).
 *
 * WHY A REGISTER. Whatever leaves for a provider leaves the hosting network
 * for a third party, so its exact content is « a matter of record » — and the
 * list in SECURITY.md § 18 had drifted to two modules while twenty classes
 * were calling. A caller added tomorrow is listed here, with who triggers it,
 * what leaves and what bounds it, or `Tests\Architecture\LlmCallersAreRegisteredTest`
 * refuses it; § 18 and the privacy notice read from the same facts.
 *
 * What the register says is a promise about the code, kept by a test where a
 * test can keep it (the class exists, still calls the connector, § 18 names it)
 * and by review where it cannot (`sends`, `limit`). The *content* of each call
 * belongs to the module's `PRIVACY.md`; this is the index.
 *
 * Every call, whatever its caller, also spends the installation's daily
 * budget (#1835, `HttpTransport::postJson()`), and every consumer takes the
 * connector as a nullable dependency: no provider, no request.
 *
 * `OcrModelSelector` (llm_connector) is not listed: it asks the provider to
 * rank the names of its own models, and sends no text of the unit's.
 */
final class LlmCallers
{
    /** A signed-in member, asking for it or publishing what is sent. */
    public const MEMBER = 'member';

    /** Anybody holding the link of a public board, signed in or not (`retro`). */
    public const VISITOR = 'visitor';

    /** A leader, treasurer or manager acting on a screen. */
    public const STAFF = 'staff';

    /** A family, on a registration page. */
    public const FAMILY = 'family';

    /** **Somebody outside**, by an e-mail the site received. */
    public const INCOMING_MAIL = 'incoming_mail';

    /** A scheduled task, with nobody at the screen. */
    public const SCHEDULE = 'schedule';

    /** An administrator or a superadmin, in settings or on a back-office page. */
    public const ADMIN = 'admin';

    public const TRIGGERS = [
        self::MEMBER, self::VISITOR, self::STAFF, self::FAMILY, self::INCOMING_MAIL,
        self::SCHEDULE, self::ADMIN,
    ];

    /**
     * @return list<array{class: string, module: string, triggers: list<string>, sends: string, limit: string}>
     */
    public static function all(): array
    {
        return [
            [
                'class' => \Core\Help\Assistant\AssistantService::class,
                'module' => 'core',
                'triggers' => [self::MEMBER],
                'sends' => 'the question typed, the previous exchanges of the conversation, the whole help-topic '
                    . 'catalogue of the member\'s role (identifier, title, summary, questions), the page being '
                    . 'viewed with the topics it documents, then the topics selected for the answer',
                'limit' => '500 characters a question, up to 6 previous exchanges; 20 questions an hour per account',
            ],
            [
                'class' => 'Modules\Retro\Service\ModerationService',
                'module' => 'retro',
                'triggers' => [self::MEMBER, self::VISITOR],
                'sends' => 'the text of a comment, to moderate it, and a text to shorten',
                'limit' => 'moderation: the board\'s comment length, 120 to 200 characters; shortening: up to four '
                    . 'times that, sent as typed; per visitor 10 comments and 5 shortenings in 10 minutes; '
                    . 'per public board 300 moderations and 100 shortenings a day',
            ],
            [
                'class' => 'Modules\Retro\Service\SummaryService',
                'module' => 'retro',
                'triggers' => [self::STAFF, self::SCHEDULE],
                'sends' => 'the comments of a board, to summarise them (also when the board closes by itself)',
                'limit' => 'none of its own beyond the board\'s comments',
            ],
            [
                'class' => 'Modules\Groups\Service\ModerationService',
                'module' => 'groups',
                'triggers' => [self::MEMBER],
                'sends' => 'the text of a post or of a reply, before it is published',
                'limit' => '2 000 characters of body for a reply, 5 000 for a post; 8 s timeout; '
                    . 'the per-member limit, spent first',
            ],
            [
                'class' => 'Modules\Registration\Service\PassageCommentReviewService',
                'module' => 'registration',
                'triggers' => [self::FAMILY],
                'sends' => 'the family\'s re-enrolment comment, framed as data',
                'limit' => '1 000 characters (#1544)',
            ],
            [
                'class' => 'Modules\Finance\Task\ExtractReceiptDataHandler',
                'module' => 'finance',
                'triggers' => [self::STAFF, self::SCHEDULE, self::INCOMING_MAIL],
                'sends' => 'the text or the image of a receipt, and its file name, each framed as data',
                'limit' => '8 000 characters of text, 255 of file name (#1837)',
            ],
            [
                'class' => 'Modules\Finance\Service\ReceiptMatchingService',
                'module' => 'finance',
                'triggers' => [self::STAFF, self::SCHEDULE, self::INCOMING_MAIL],
                'sends' => 'merchant, amount and date of a receipt, and the date, amount and bank label '
                    . 'of the candidate movements',
                'limit' => 'candidates within 21 days of the receipt, with no cap on their number and, for a receipt '
                    . 'not yet attached to an account, across every account; once per receipt',
            ],
            [
                'class' => 'Modules\Finance\Service\AiCategorizationService',
                'module' => 'finance',
                'triggers' => [self::STAFF],
                'sends' => 'the label, amount, date, counterparty, comment, other bank details and attached receipt '
                    . 'descriptions of a movement, the unit\'s categories with their descriptions, and the '
                    . 'calendar events around its date',
                'limit' => 'on by default; only a superadmin can turn it off',
            ],
            [
                'class' => 'Modules\Fees\Service\FederalScaleLookupService',
                'module' => 'fees',
                'triggers' => [self::ADMIN],
                'sends' => 'a public page of the federation (§ 18bis)',
                'limit' => 'one page, fenced as data',
            ],
            [
                'class' => 'Modules\Rental\Mail\BookingChoiceByModel',
                'module' => 'rental',
                'triggers' => [self::INCOMING_MAIL],
                'sends' => 'subject, date and text of a message, and the bookings it could belong to',
                'limit' => '4 000 characters of message; 20 s timeout',
            ],
            [
                'class' => 'Modules\Rental\Ai\RentalAiAssistant',
                'module' => 'rental',
                'triggers' => [self::STAFF],
                'sends' => 'the photo of a meter; a booking\'s states without its renter\'s identity; '
                    . 'the exchange with the renter, masked (#1836, #2002, § 18)',
                'limit' => 'a click, one booking at a time; 8 MB photo; 8 000 characters of exchange, '
                    . '3 000 with a booking',
            ],
            [
                'class' => 'Modules\Camps\Mail\StayFromMailService',
                'module' => 'camps',
                'triggers' => [self::STAFF, self::INCOMING_MAIL],
                'sends' => 'the text of a message, to read a stay in it',
                'limit' => '4 000 characters; 5 stays created a day',
            ],
            [
                'class' => 'Modules\Camps\Mail\StayChoiceByModel',
                'module' => 'camps',
                'triggers' => [self::INCOMING_MAIL],
                'sends' => 'the text of a message and the stays it could belong to',
                'limit' => '4 000 characters of message',
            ],
            [
                'class' => 'Modules\Camps\Service\PlaceSummaryService',
                'module' => 'camps',
                'triggers' => [self::STAFF, self::SCHEDULE],
                'sends' => 'the name, reviews and notes of a camp place',
                'limit' => '1 200 characters a note, 12 000 in all',
            ],
            [
                'class' => 'Modules\Camps\Service\DuplicatePlaceDetector',
                'module' => 'camps',
                'triggers' => [self::STAFF],
                'sends' => 'the name and address of the place being created, and of every place of the same '
                    . 'locality the textual test could not decide',
                'limit' => 'no cap on the number of candidates; one call, only when the textual test found no match',
            ],
            [
                'class' => \Core\Mail\AttachmentTextReader::class,
                'module' => 'core',
                'triggers' => [self::STAFF, self::INCOMING_MAIL],
                'sends' => 'a picture attached to a message nothing else classified, or the first page of a PDF '
                    . 'without text, sent as a picture',
                'limit' => 'one picture per reading pass (the camps and finance readers each make their own), '
                    . '50 KB or more, 5 MB at most, among the first 3 attachments, 4 000 characters read back',
            ],
            [
                'class' => 'Modules\News\Service\SeoKeywordService',
                'module' => 'news',
                'triggers' => [self::STAFF],
                'sends' => 'the text of an article',
                'limit' => '3 000 characters',
            ],
            [
                'class' => 'Modules\SupportDashboard\Service\TicketAnalysisService',
                'module' => 'support_dashboard',
                'triggers' => [self::ADMIN],
                'sends' => 'the description of a support ticket sent by another installation',
                'limit' => '60 tickets, 1 500 characters each',
            ],
            [
                'class' => \Core\View\RgpdContentService::class,
                'module' => 'core',
                'triggers' => [self::ADMIN],
                'sends' => 'the notice as rendered, and the list of sub-processors',
                'limit' => 'none of its own; two continuations at most',
            ],
            [
                'class' => \Core\Storage\Location\Diagnostics\ObjectStorageErrorExplainer::class,
                'module' => 'core',
                'triggers' => [self::ADMIN],
                'sends' => 'the storage provider, endpoint, bucket, the length of the secret key and the error '
                    . '(§ 18quinquies)',
                'limit' => 'one error, on a click',
            ],
        ];
    }

    /** @return list<string> */
    public static function classes(): array
    {
        return array_map(static fn(array $entry): string => $entry['class'], self::all());
    }
}
