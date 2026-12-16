<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Journal\JournalRepository;
use Core\Security\EncryptionService;
use Modules\Camps\Repository\PlaceRepository;
use Modules\MassMail\Repository\EmailRepository;
use Modules\TestTools\Repository\CapturedEmailRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A `%` or `_` typed into a search box matches that character, not every
 * row (issue #1586, SECURITY.md § 1).
 *
 * Against the engine an installation runs, because the escape clause is
 * exactly the kind of SQL where MySQL and SQLite disagree (see
 * `Tests\Core\Scheduler\LivePrefixGuardOnMysqlTest`): the same search
 * green on SQLite was once a syntax error in production. Each repository
 * gets one row holding the character and one without; the search must
 * return the first alone.
 */
#[Group('database')]
final class LikeSearchesMatchLiterallyOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
    }

    public function testTheJournalSearchMatchesAPercentLiterally(): void
    {
        $journal = new JournalRepository($this->pdo);
        $journal->insert('system', 'test', 'info', 'Quota atteint à 100% ce matin', null, null);
        $journal->insert('system', 'test', 'info', 'Quota normal ce matin', null, null);

        $this->assertSame(
            ['Quota atteint à 100% ce matin'],
            array_column($journal->search(search: '%'), 'description')
        );
        $this->assertSame(1, $journal->count(search: '%'));
    }

    public function testTheJournalSearchMatchesAnUnderscoreAndTheEscapeCharacterLiterally(): void
    {
        $journal = new JournalRepository($this->pdo);
        $journal->insert('system', 'test', 'info', 'Fichier prix_final.pdf', null, null);
        $journal->insert('system', 'test', 'info', 'Fichier prixXfinal.pdf', null, null);
        $journal->insert('system', 'test', 'info', 'Alerte ! lue', null, null);

        $this->assertSame(
            ['Fichier prix_final.pdf'],
            array_column($journal->search(search: 'prix_final'), 'description')
        );
        $this->assertSame(['Alerte ! lue'], array_column($journal->search(search: '!'), 'description'));
    }

    public function testTheJournalAddressFilterMatchesLiterally(): void
    {
        $journal = new JournalRepository($this->pdo);
        $journal->insert('system', 'test', 'info', 'avec adresse', null, null, '192.0.2.10');
        $journal->insert('system', 'test', 'info', 'autre adresse', null, null, '198.51.100.7');

        $this->assertSame([], $journal->search(ip: '_'));
        $this->assertSame(['avec adresse'], array_column($journal->search(ip: '192.0.2'), 'description'));
    }

    public function testTheMassMailSearchMatchesAPercentLiterally(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['LOU01', $branchId, 'Meute']);
        $sectionId = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare(
            "INSERT INTO mass_mail_emails (subject, body_html, section_id, list_type) VALUES (?, '', ?, 'external')"
        );
        $insert->execute(['Réduction de 10% sur le camp', $sectionId]);
        $insert->execute(['Réunion de rentrée', $sectionId]);

        $found = (new EmailRepository($this->pdo))->findFiltered('%', null, null, [], 1);

        $this->assertSame(1, $found['total']);
        $this->assertSame('Réduction de 10% sur le camp', $found['emails'][0]->subject);
    }

    public function testThePlaceSearchMatchesAnUnderscoreLiterally(): void
    {
        $places = new PlaceRepository($this->pdo, $this->encryption());
        $places->create('Prairie', null, '5000', 'Saint_Servais', 'BE', null);
        $places->create('Bois', null, '5001', 'Belgrade', 'BE', null);

        $this->assertSame(['Prairie'], array_map(
            static fn($place): string => $place->name,
            $places->search('_')
        ));
    }

    public function testTheCapturedMailSearchMatchesAPercentLiterally(): void
    {
        $captured = new CapturedEmailRepository($this->pdo, $this->encryption());
        foreach (['Facture payée à 100%', 'Bienvenue au camp'] as $subject) {
            $captured->create(
                new \DateTimeImmutable(),
                $subject,
                'parent@example.org',
                'site@example.org',
                null,
                100,
                false,
                null,
                null,
                null,
                null,
                []
            );
        }

        $this->assertSame(1, $captured->countAll('%'));
        $this->assertSame(
            ['Facture payée à 100%'],
            array_map(static fn($email): string => $email->subject, $captured->findPage(10, 0, '%'))
        );
    }

    private function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }
}
