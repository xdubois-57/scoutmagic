<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Calendar\Privacy\CalendarPersonalDataProvider;
use Modules\Calendar\Privacy\CalendarProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The calendar's answer to the RGPD contract (chantier #1672, IT-03): the
 * personal subscription link goes, the events stay without their author.
 */
#[Group('database')]
final class CalendarPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('calendar', new CalendarProcessingDeclarations(), new CalendarPersonalDataProvider($this->context));
    }

    public function testOneAccountsEventsAndTokenAreReturnedAndNotAnothers(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $calendar = $this->calendar();
        $this->event($calendar, $chef, 'Réunion de parents');
        $this->event($calendar, $other, 'Hike');
        $this->token($chef, 'jeton-du-chef');

        $export = (new CalendarPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $this->assertSame(['Réunion de parents'], array_column(self::block($export, 'Évènements que vous avez ajoutés à l\'agenda')->records, 'Évènement'));
        $tokens = self::block($export, 'Abonnement personnel à l\'agenda');
        $this->assertCount(1, $tokens->records);
        $this->assertStringNotContainsString('jeton-du-chef', (string) json_encode($tokens->records), 'A credential is never copied out.');
    }

    /**
     * #1867: the two fetches recorded to presume a subscription are the
     * account's data, copied out with the link they describe — the link
     * itself still never.
     */
    public function testTheObservedFetchesAreCopiedWithoutTheLink(): void
    {
        $chef = $this->account('chef@example.org');
        $this->token($chef, 'jeton-du-chef');
        $this->pdo->prepare(
            'UPDATE calendar_personal_tokens SET first_fetched_at = ?, last_fetched_at = ? WHERE user_account_id = ?'
        )->execute(['2026-12-01 08:00:00', '2026-12-01 14:00:00', $chef]);

        $export = (new CalendarPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $record = self::block($export, 'Abonnement personnel à l\'agenda')->records[0];
        $this->assertSame('2026-12-01 08:00:00', $record['Première consultation observée (UTC)']);
        $this->assertSame('2026-12-01 14:00:00', $record['Dernière consultation observée (UTC)']);
        $this->assertStringNotContainsString('jeton-du-chef', (string) json_encode($record));
    }

    public function testALinkNeverFetchedSaysSo(): void
    {
        $chef = $this->account('chef@example.org');
        $this->token($chef, 'jeton-du-chef');

        $export = (new CalendarPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $record = self::block($export, 'Abonnement personnel à l\'agenda')->records[0];
        $this->assertSame('aucune', $record['Première consultation observée (UTC)']);
    }

    public function testThePreviewCountsAndTheErasureKeepsTheAgenda(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $calendar = $this->calendar();
        $event = $this->event($calendar, $chef, 'Réunion de parents');
        $this->event($calendar, $chef, 'Souper');
        $this->event($calendar, $other, 'Hike');
        $this->token($chef, 'jeton-du-chef');
        $this->token($other, 'jeton-autre');
        $subject = new PrivacySubject([], [$chef]);
        $provider = new CalendarPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'personal_tokens'));
        $this->assertSame(2, self::lineCount($preview, 'event_authorship'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([1, 2], [$result->deleted, $result->anonymised]);
        $this->assertSame(1, $this->countWhere('calendar_events', 'id = ? AND created_by IS NULL', [$event]));
        $this->assertSame(1, $this->countWhere('calendar_events', 'created_by = ?', [$other]));
        $this->assertSame(1, $this->countWhere('calendar_personal_tokens', 'user_account_id = ?', [$other]));
    }

    private function calendar(): int
    {
        $this->pdo->exec("INSERT INTO calendar_calendars (name, visibility) VALUES ('Unité', 'public')");

        return (int) $this->pdo->lastInsertId();
    }

    private function event(int $calendar, int $author, string $title): int
    {
        $this->pdo->prepare("INSERT INTO calendar_events (calendar_id, title, start_date, created_by) VALUES (?, ?, '2026-10-10', ?)")
            ->execute([$calendar, $title, $author]);

        return (int) $this->pdo->lastInsertId();
    }

    private function token(int $account, string $token): void
    {
        $this->pdo->prepare('INSERT INTO calendar_personal_tokens (user_account_id, token_encrypted, token_blind_index) VALUES (?, ?, ?)')
            ->execute([$account, $this->encryption->encrypt($token, 'calendar_personal_tokens.token'), hash('sha256', $token)]);
    }
}
