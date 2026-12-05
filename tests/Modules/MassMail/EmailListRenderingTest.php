<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail;

use Core\View\TwigFactory;
use Modules\MassMail\Repository\Email;
use PHPUnit\Framework\TestCase;

/**
 * Full-page render of modules/mass_mail/views/list.html.twig — same
 * precedent as Tests\Modules\Finance\MovementsListRenderingTest.
 *
 * What it defends: the "Année" column only means something for a list
 * that is actually scout-year-scoped. A mail merge takes its recipients
 * from the uploaded file, and an external list (Email::LIST_TYPE_EXTERNAL,
 * contributed by another module through its own
 * Api\ExternalMailingListProvider) always targets that module's fixed
 * year — Service\MailingListService::resolveMembersForYears() ignores the
 * compose dialog's year selector for it entirely. The column used to
 * print the stored scout years for an external email anyway, naming a
 * year that had never been used to resolve a single recipient.
 *
 * It also pins the composition page's explanatory note, which is what
 * that page shows in place of the year checkboxes for the same list type.
 */
class EmailListRenderingTest extends TestCase
{
    private const YEAR_LABELS = [1 => '2024-2025', 2 => '2025-2026'];

    /**
     * @param int[] $scoutYearIds
     */
    private function email(
        int $id,
        string $subject,
        string $listType,
        array $scoutYearIds,
        string $status = Email::STATUS_DRAFT
    ): Email {
        return new Email(
            $id,
            $subject,
            '<p>Bonjour.</p>',
            1,
            $listType,
            null,
            $listType === Email::LIST_TYPE_DEFAULT_SECTION ? 1 : null,
            $listType === Email::LIST_TYPE_MAIL_MERGE ? 5 : null,
            $scoutYearIds,
            $status,
            '2026-08-01 10:00:00',
            '2026-08-01 10:00:00',
            null,
            null
        );
    }

    /**
     * @param array<int, array{sent: int, error: int, total: int}>|null $counts
     * @param string $firstStatus the status of the first email of the page
     */
    private function render(?array $counts = null, string $firstStatus = Email::STATUS_DRAFT): string
    {
        $root = dirname(__DIR__, 3);
        $twig = TwigFactory::create($root . '/core/View/templates', true, ['mass_mail' => $root . '/modules/mass_mail/views']);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('menus', null);
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'chef@example.org');
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('current_path', '/mass-mail');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('csp_nonce', 'n');
        $twig->addGlobal('effective_scout_year_id', 2);

        $emails = [
            $this->email(1, 'Réunion de section', Email::LIST_TYPE_DEFAULT_SECTION, [1, 2], $firstStatus),
            $this->email(2, 'Publipostage annuel', Email::LIST_TYPE_MAIL_MERGE, []),
            // An external email carries stored scout years like any other row
            // — that is exactly why the column has to decide, rather than
            // rely on the value being empty.
            $this->email(3, 'Bienvenue aux inscrits', Email::LIST_TYPE_EXTERNAL, [2]),
        ];

        return $twig->render('@mass_mail/list.html.twig', [
            'emails' => $emails,
            'status_counts' => $counts ?? [
                1 => ['sent' => 12, 'error' => 0, 'total' => 12],
                2 => ['sent' => 4, 'error' => 0, 'total' => 4],
                3 => ['sent' => 7, 'error' => 0, 'total' => 7],
            ],
            'scout_years_by_id' => self::YEAR_LABELS,
            'total' => 3,
            'per_page' => 20,
            'page' => 1,
            'total_pages' => 1,
            'search' => '',
            'status' => null,
            'section_id' => null,
            'statuses' => Email::STATUSES,
            'sections' => [['id' => 1, 'name' => 'Louveteaux']],
            'sections_by_id' => [1 => 'Louveteaux'],
            'custom_lists_by_id' => [],
        ]);
    }

    /**
     * The row for one email, as a single string — enough to assert which
     * cell carries what without depending on the whole table's order.
     */
    private function rowFor(string $html, string $subject): string
    {
        $rows = preg_split('~<tr[^>]*>~', $html) ?: [];
        foreach ($rows as $row) {
            // Cut at the row's own end: the last chunk of the split would
            // otherwise run on into the page's scripts, JSON island included
            // — where every scout-year label legitimately appears.
            $row = explode('</tr>', $row)[0];
            if (str_contains($row, $subject)) {
                return $row;
            }
        }

        self::fail("No table row found for the email « {$subject} ».");
    }

    public function testAScoutYearScopedEmailStillNamesItsYears(): void
    {
        $row = $this->rowFor($this->render(), 'Réunion de section');

        $this->assertStringContainsString('2024-2025, 2025-2026', $row);
    }

    public function testAMailMergeEmailShowsNoYear(): void
    {
        $row = $this->rowFor($this->render(), 'Publipostage annuel');

        $this->assertStringContainsString('<td>—</td>', $row);
        $this->assertStringNotContainsString('2025-2026', $row);
    }

    public function testAnExternalListEmailShowsNoYearEither(): void
    {
        // The stored scout year exists but was never what resolved the
        // recipients — the provider's own target year was.
        $row = $this->rowFor($this->render(), 'Bienvenue aux inscrits');

        $this->assertStringContainsString('<td>—</td>', $row);
        $this->assertStringNotContainsString('2025-2026', $row);
    }

    public function testTheComposePageCarriesTheExternalListNote(): void
    {
        // The note lives on the composition page now, not in the dialog
        // this list used to carry. Hidden until mass-mail-compose.js's
        // updateListTypeUi() selects the list type, exactly like the
        // mail-merge note it is modelled on.
        $html = ComposePageRenderer::render(ComposePageRenderer::draft());

        $this->assertMatchesRegularExpression(
            '~<p class="form-text small mb-0 d-none" id="mm-external-list-note">\s*Cette liste vise toujours l\'année d\'inscription\.~u',
            $html
        );
        $this->assertStringContainsString('id="mm-merge-list-note"', $html);
    }

    // --- « Envoyé » says what the mailing did (issue #1495) ---

    /** A mailing that left whole is drawn as before: the green badge and its total. */
    public function testASendingThatLeftWholeIsUnchanged(): void
    {
        $row = $this->rowFor($this->render(null, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringContainsString('text-bg-success', $row);
        $this->assertStringContainsString('Envoyé', $row);
        $this->assertStringNotContainsString('erreur', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*12\s*</td>~', $row);
    }

    /** Every message failed: no green badge, the errors are in the words, and nothing is said to have left. */
    public function testASendingWhoseMessagesAllFailedIsNotGreen(): void
    {
        $counts = [1 => ['sent' => 0, 'error' => 80, 'total' => 80]] + [2 => ['sent' => 4, 'error' => 0, 'total' => 4]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringNotContainsString('text-bg-success', $row);
        $this->assertStringContainsString('text-bg-danger', $row);
        $this->assertStringContainsString('Envoyé, 80 erreurs', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*0 / 80\s*</td>~', $row);
    }

    /** Some left, some did not: amber, the count of errors, and how many left over how many there were. */
    public function testASendingThatLeftInPartIsAmberAndSaysHowMany(): void
    {
        $counts = [1 => ['sent' => 68, 'error' => 12, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringContainsString('text-bg-warning', $row);
        $this->assertStringContainsString('Envoyé, 12 erreurs', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*68 / 80\s*</td>~', $row);
    }

    /** One error is « 1 erreur », not « 1 erreurs ». */
    public function testASingleErrorIsInTheSingular(): void
    {
        $counts = [1 => ['sent' => 9, 'error' => 1, 'total' => 10]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringContainsString('Envoyé, 1 erreur<', $row);
    }

    /** A mailing still sending shows its progress, and is never flagged for errors yet. */
    public function testASendingInProgressShowsItsProgressWithoutTheErrorBadge(): void
    {
        $counts = [1 => ['sent' => 30, 'error' => 2, 'pending' => 48, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENDING), 'Réunion de section');

        $this->assertStringContainsString('Envoi en cours', $row);
        $this->assertStringNotContainsString('erreur', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*30 / 80\s*</td>~', $row);
    }

    /**
     * A mailing imported from a former site has « unknown » messages — the old
     * site did not say what became of them — and « unknown » is not a failure:
     * it keeps its green badge and its total, never « 0 / 80 » (issue #1495,
     * found by the review of the first version).
     */
    public function testAnImportedMailingWithUnknownMessagesKeepsItsTotal(): void
    {
        $counts = [1 => ['sent' => 0, 'error' => 0, 'pending' => 0, 'unknown' => 80, 'deferred' => 0, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringContainsString('text-bg-success', $row);
        $this->assertStringNotContainsString('erreur', $row);
        $this->assertStringNotContainsString('/ 80', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*80\s*</td>~', $row);
    }

    /**
     * The same imported mailing with ONE real error among the unknown ones:
     * the fraction is counted over the messages whose outcome is known, so
     * the 79 unrecorded ones are not read as « did not leave » beside the
     * failure (issue #1495, second review).
     */
    public function testUnknownMessagesAreNotCountedAsMissingBesideARealError(): void
    {
        $counts = [1 => ['sent' => 0, 'error' => 1, 'pending' => 0, 'unknown' => 79, 'deferred' => 0, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertStringContainsString('Envoyé, 1 erreur', $row);
        $this->assertMatchesRegularExpression('~<td class="text-end">\s*0 / 1\s*</td>~', $row);
        $this->assertStringNotContainsString('/ 80', $row);
    }

    /** Known messages that all left, beside unknown ones and one error. */
    public function testTheFractionLeavesTheUnknownOutOfItsDenominator(): void
    {
        $counts = [1 => ['sent' => 9, 'error' => 1, 'pending' => 0, 'unknown' => 70, 'deferred' => 0, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENT), 'Réunion de section');

        $this->assertMatchesRegularExpression('~<td class="text-end">\s*9 / 10\s*</td>~', $row);
    }

    /** A message kept by the provider has not left yet: the fraction says so (#1454). */
    public function testAMessageKeptByTheProviderShowsTheFraction(): void
    {
        $counts = [1 => ['sent' => 70, 'error' => 0, 'pending' => 0, 'unknown' => 0, 'deferred' => 10, 'total' => 80]];
        $row = $this->rowFor($this->render($counts, Email::STATUS_SENDING), 'Réunion de section');

        $this->assertMatchesRegularExpression('~<td class="text-end">\s*70 / 80\s*</td>~', $row);
    }
}
