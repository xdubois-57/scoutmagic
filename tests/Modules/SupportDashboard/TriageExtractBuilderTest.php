<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Core\Export\TabularSpreadsheet;
use Modules\SupportDashboard\Service\TriageExtractBuilder;
use Modules\SupportDashboard\TicketCategory;
use PHPUnit\Framework\TestCase;

/**
 * The reduced, anonymised copy of an archive (ARCHITECTURE.md
 * §8.49sexies): what is copied, what is converted, what is left out —
 * and that the README says which is which.
 */
class TriageExtractBuilderTest extends TestCase
{
    private const CONTACT = 'chef@unite.be';

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
    }

    public function testTheExtractCopiesTheAllowedEntriesScrubbed(): void
    {
        $entries = $this->extract($this->archive());

        $this->assertArrayHasKey('logs/log-1-error.log', $entries);
        $this->assertStringNotContainsString('203.0.113.7', $entries['logs/log-1-error.log']);
        $this->assertStringNotContainsString('parent@example.org', $entries['logs/log-1-error.log']);
        $this->assertStringContainsString('PHP Fatal error', $entries['logs/log-1-error.log']);
        $this->assertStringContainsString('ip-1', $entries['logs/log-1-error.log']);

        $this->assertArrayHasKey('statistics.json', $entries);
        $this->assertArrayHasKey('collection-status.json', $entries);
        $this->assertArrayHasKey('webserver/summary.txt', $entries);
    }

    public function testTheExcludedAndUnknownEntriesAreLeftOutAndNamed(): void
    {
        $entries = $this->extract($this->archive());

        $this->assertArrayNotHasKey('phpinfo.html', $entries);
        $this->assertArrayNotHasKey('configuration-parameters.xlsx', $entries);
        $this->assertArrayNotHasKey('new-collector.txt', $entries);
        $this->assertArrayNotHasKey('event-journal.xlsx', $entries);

        $readme = $entries[TriageExtractBuilder::README_ENTRY];
        $this->assertStringContainsString('phpinfo.html', $readme);
        $this->assertStringContainsString('configuration-parameters.xlsx', $readme);
        $this->assertStringContainsString('entrée unknown-1 : rubrique inconnue', $readme);
        $this->assertStringNotContainsString('new-collector', $readme);
        $this->assertStringContainsString('issue GitHub n°181', $readme);
    }

    public function testTheEventJournalBecomesACsvWithItsPersonalColumnsTokenised(): void
    {
        $entries = $this->extract($this->archive());

        $this->assertArrayHasKey('event-journal.csv', $entries);
        $csv = $entries['event-journal.csv'];

        $this->assertStringContainsString('"Compte utilisateur","Adresse IP"', $csv);
        $this->assertStringNotContainsString('203.0.113.9', $csv);
        $this->assertStringNotContainsString('198.51.100.4', $csv);
        // The user-account column is tokenised whatever it holds: a bare
        // integer would otherwise pass every pattern.
        $this->assertMatchesRegularExpression('/,user-1,ip-\d+,auth,login_failed,/', $csv);
        $this->assertMatchesRegularExpression('/,user-2,ip-\d+,auth,login_ok,/', $csv);
        // The context column carried an address in JSON; scrubbed like
        // any other text.
        $this->assertStringNotContainsString('198.51.100.4', $csv);
        $this->assertStringContainsString('source_ip', $csv);
    }

    public function testTheTicketFileCarriesTheFactsAndNeitherTheDescriptionNorTheContactAddress(): void
    {
        $entries = $this->extract($this->archive());

        $ticket = $entries[TriageExtractBuilder::TICKET_ENTRY];
        $this->assertStringContainsString('Ticket de support SUP-ABC234', $ticket);
        $this->assertStringContainsString('Import Desk', $ticket);
        $this->assertStringContainsString('1.0.41', $ticket);
        // A free text an administrator may have written a name into:
        // nothing here can anonymise it, so it does not travel.
        $this->assertStringNotContainsString("L'import Desk s'arrête", $ticket);
        $this->assertStringNotContainsString('Marie Dupont', $ticket);
        $this->assertStringNotContainsString(self::CONTACT, $ticket);

        $whole = implode("\n", $entries);
        $this->assertStringNotContainsString(self::CONTACT, $whole);
        $this->assertStringNotContainsString('Marie Dupont', $whole);
    }

    public function testTheUsageReportLosesItsInstallationIdAndUrlAndKeepsTheRest(): void
    {
        $entries = $this->extract($this->archive());

        $statistics = $entries['statistics.json'];
        $this->assertStringNotContainsString('0a1b2c3d4e5f60718293a4b5c6d7e8f9', $statistics);
        $this->assertStringNotContainsString('unite-de-test.example.be', $statistics);
        $this->assertStringContainsString('"installation_id": "[retiré]"', $statistics);
        $this->assertStringContainsString('"instance_url": "[retiré]"', $statistics);
        $this->assertStringContainsString('"version": "1.0.41"', $statistics);
        $this->assertStringContainsString('"active_members": 118', $statistics);

        $this->assertStringContainsString('installation_id et instance_url', $entries[TriageExtractBuilder::README_ENTRY]);
    }

    public function testAnEntryOverTheCeilingIsOmittedAndNamed(): void
    {
        $archive = $this->archive([
            'logs/huge.log' => str_repeat('a', TriageExtractBuilder::MAX_ENTRY_BYTES + 1),
        ]);
        $entries = $this->extract($archive);

        $this->assertArrayNotHasKey('logs/huge.log', $entries);
        $this->assertStringContainsString(
            'logs/log-2-log.log : entrée trop volumineuse',
            $entries[TriageExtractBuilder::README_ENTRY]
        );
        $this->assertArrayHasKey('logs/log-1-error.log', $entries, 'the other entries still travel');
    }

    /**
     * A workbook is a zip inside the zip, and 8 MB of it can hold a sheet
     * of hundreds of megabytes that PhpSpreadsheet would try to keep in
     * memory a kilobyte per cell. The ceiling is read off the inner
     * directory before anything is loaded.
     */
    public function testAWorkbookThatUnpacksPastTheCeilingIsOmittedBeforeItIsLoaded(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sm-triage-hostile-');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        // Highly compressible, far past the ceiling once unpacked.
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('<row/>', intdiv(TriageExtractBuilder::MAX_SHEET_XML_BYTES, 6) + 1000));
        $zip->close();
        $hostile = (string) file_get_contents($path);
        @unlink($path);
        $this->assertLessThan(TriageExtractBuilder::MAX_ENTRY_BYTES, strlen($hostile), 'the hostile workbook passes the entry ceiling');

        $entries = $this->extract($this->archive(['event-journal.xlsx' => $hostile]));

        $this->assertArrayNotHasKey('event-journal.csv', $entries);
        $this->assertStringContainsString('event-journal.xlsx : feuille de calcul illisible ou trop volumineuse', $entries[TriageExtractBuilder::README_ENTRY]);
        $this->assertArrayHasKey('logs/log-1-error.log', $entries, 'the rest of the extract is unaffected');
    }

    /**
     * A zip that holds no workbook at all — small, so the ceiling lets it
     * through to the reader, which then cannot open it. Omitted and named
     * like an oversized one, and the rest of the extract still travels.
     */
    public function testAWorkbookTheReaderCannotOpenIsOmittedAndNamed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sm-triage-broken-');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('readme.txt', 'no workbook in here');
        $zip->close();
        $broken = (string) file_get_contents($path);
        @unlink($path);

        $entries = $this->extract($this->archive(['event-journal.xlsx' => $broken]));

        $this->assertArrayNotHasKey('event-journal.csv', $entries);
        $this->assertStringContainsString(
            'event-journal.xlsx : feuille de calcul illisible ou trop volumineuse une fois décompressée, non copiée',
            $entries[TriageExtractBuilder::README_ENTRY]
        );
        $this->assertArrayHasKey('logs/log-1-error.log', $entries, 'the rest of the extract is unaffected');
    }

    public function testBytesThatAreNotAZipAreRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        (new TriageExtractBuilder())->build($this->ticket(), 'not a zip at all', 181, new \DateTimeImmutable());
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * The names of the entries come from the sending host's file system
     * (issue #1535): a log can be called after somebody's address or an IP.
     * What stays readable is its kind.
     */
    public function testALogNameThatCarriesAPersonOrAnAddressBecomesAToken(): void
    {
        $entries = $this->extract($this->archive([
            'logs/jean.dupont@example.com-error.log' => "boom\n",
            'logs/203.0.113.5-access.log' => "GET /\n",
            'logs/Unite-SSL-Error.log.2' => "tls\n",
            'logs/misc.log' => "x\n",
        ]));

        $names = array_keys($entries);
        $this->assertContains('logs/log-1-error.log', $names, 'the archive\'s own error.log comes first');
        $this->assertContains('logs/log-2-error.log', $names);
        $this->assertContains('logs/log-3-access.log', $names);
        $this->assertContains('logs/log-4-ssl_error.log', $names, 'ssl_error is not read as error');
        $this->assertContains('logs/log-5-log.log', $names, 'an unknown kind is only « log »');
        foreach ($names as $name) {
            $this->assertStringNotContainsString('@', $name);
            $this->assertStringNotContainsString('203.0.113.5', $name);
            $this->assertStringNotContainsString('dupont', $name);
        }
        $this->assertContains('logs/summary.txt', $names, 'the collector\'s own fixed names are kept');

        $readme = $entries[TriageExtractBuilder::README_ENTRY];
        $this->assertSame(0, preg_match('/@|203\.0\.113\.5|dupont/', $readme), $readme);
        $this->assertStringContainsString('- logs/log-2-error.log', $readme);
    }

    /**
     * The collectors' own summaries, the `# Source :` line of a log and the
     * notes of `collection-status.json` list the host's file names: the
     * entry was renamed, so they must say the new name or nothing.
     */
    public function testTheSummariesAndNotesNeverRepeatTheNamesTheHostGaveTheFiles(): void
    {
        $entries = $this->extract($this->archive([
            'logs/dupont-error.log' => "# Source : /var/log/apache2/dupont-error.log\n# Fenêtre : 48\n\nboom\n",
            'logs/summary.txt' => "# Journaux serveur\n"
                . "- /var/log/apache2/dupont-error.log : copié sous logs/dupont-error.log (1 ligne(s), tronqué)\n"
                . "- /var/log/apache2/martin-access.log : illisible\n"
                . "- /var/log/apache2/durand.log : non copié (budget global atteint)\n",
            'webserver/htaccess/Jean-Dupont/.htaccess' => "Options -Indexes\n",
            'webserver/htaccess/.htaccess' => "Options -Indexes\n",
            'webserver/summary.txt' => "## Fichiers .htaccess copiés\n- Jean-Dupont/.htaccess\n- .htaccess\n"
                . "- Martin/.htaccess (illisible)\n## Configuration serveur (meilleur effort)\n"
                . "- /etc/apache2/apache2.conf : copié\n",
            'collection-status.json' => (string) json_encode([
                'collectors' => [['notes' => ['/var/log/apache2/dupont-error.log tronqué à 262144 octets']]],
            ]),
        ]));

        $all = implode("\n", $entries);
        $this->assertSame(0, preg_match('/dupont|martin|durand/i', $all), 'a name chosen by somebody else survived');

        $this->assertStringContainsString(
            '- logs/log-2-error.log : copié sous logs/log-2-error.log (1 ligne(s), tronqué)',
            $entries['logs/summary.txt']
        );
        $this->assertStringContainsString('# Source : logs/log-2-error.log', $entries['logs/log-2-error.log']);
        $this->assertStringContainsString(' : illisible', $entries['logs/summary.txt']);
        $this->assertStringContainsString('non copié (budget global atteint)', $entries['logs/summary.txt']);
        $this->assertStringContainsString('- dir-1/.htaccess', $entries['webserver/summary.txt']);
        $this->assertStringContainsString("\n- .htaccess\n", $entries['webserver/summary.txt']);
        $this->assertStringContainsString('(illisible)', $entries['webserver/summary.txt']);
        $this->assertStringContainsString('- /etc/apache2/apache2.conf : copié', $entries['webserver/summary.txt']);
        $this->assertStringContainsString('file-1 tronqu', $entries['collection-status.json']);
        $this->assertStringContainsString('262144 octets', $entries['collection-status.json']);
    }

    /**
     * A status file that is not valid UTF-8 must not come out empty: a
     * Unicode-aware pattern returns nothing for it.
     */
    public function testAStatusFileThatIsNotValidUtf8IsStillCopied(): void
    {
        $status = '{"collectors":[{"notes":["/var/log/x.log tronqué à 10 octets","bad ' . chr(255) . ' byte"]}]}';
        $entries = $this->extract($this->archive(['collection-status.json' => $status]));

        $this->assertNotSame('', $entries['collection-status.json']);
        $this->assertStringContainsString('bad', $entries['collection-status.json']);
    }

    public function testAnEntryNamedOutsideTheTreeIsRefusedAndNeverWritten(): void
    {
        $archive = $this->archive([
            'logs/../../.github/workflows/evil.yml' => "name: evil\n",
            '/etc/cron.d/evil' => "* * * * * root x\n",
            'logs/back\\slash.log' => "x\n",
        ]);
        $entries = $this->extract($archive);

        foreach (array_keys($entries) as $name) {
            $this->assertStringNotContainsString('..', $name);
            $this->assertStringNotContainsString('evil', $name);
            $this->assertStringStartsNotWith('/', $name);
            $this->assertStringNotContainsString('\\', $name);
        }
        $this->assertStringNotContainsString('evil', implode("\n", $entries));

        $readme = $entries[TriageExtractBuilder::README_ENTRY];
        $this->assertStringContainsString('entrée refused-1 : nom refusé', $readme);
        $this->assertStringContainsString('entrée refused-3 : nom refusé', $readme);
        $this->assertStringNotContainsString('.github', $readme);
        $this->assertArrayHasKey('logs/log-1-error.log', $entries, 'the other entries still travel');
    }

    public function testTheListOfWhatWasLeftOutNeverWritesDownAPersonsFileName(): void
    {
        $archive = $this->archive([
            'logs/Jean-Dupont-error.log' => str_repeat('x', TriageExtractBuilder::MAX_ENTRY_BYTES + 1),
            'Jean-Dupont-notes.pdf' => 'binary',
            'webserver/htaccess/Jean-Dupont/.htaccess' => str_repeat('#', TriageExtractBuilder::MAX_ENTRY_BYTES + 1),
        ]);
        $entries = $this->extract($archive);

        $readme = $entries[TriageExtractBuilder::README_ENTRY];
        $this->assertStringNotContainsString('Dupont', $readme);
        $this->assertStringContainsString('entrée trop volumineuse', $readme);
        $this->assertStringContainsString('rubrique inconnue', $readme);
        $this->assertStringContainsString('phpinfo.html', $readme, 'a fixed name stays readable');
    }

    /**
     * Two entries that anonymise to one name must not overwrite each other.
     * Each original name gets its own token, so only a zip carrying the
     * same name twice can do it — which the API cannot write, so the bytes
     * of a same-length name are rewritten.
     */
    public function testTwoEntriesWithTheSameAnonymisedNameDoNotOverwriteEachOther(): void
    {
        $archive = $this->archive(['logs/aaaa.log' => "first\n", 'logs/bbbb.log' => "second\n"]);
        $entries = $this->extract(str_replace('logs/bbbb.log', 'logs/aaaa.log', $archive));

        $this->assertSame("first\n", $entries['logs/log-2-log.log']);
        $this->assertCount(
            1,
            array_filter(array_keys($entries), static fn (string $n): bool => str_contains($n, 'log-2'))
        );
        $this->assertStringContainsString(
            'logs/log-2-log.log (doublon) : deux entrées',
            $entries[TriageExtractBuilder::README_ENTRY]
        );
    }

    public function testAnHtaccessKeepsItsRulesAndLosesTheValuesThatCanCarryASecret(): void
    {
        $htaccess = "RewriteEngine On\n"
            . "RewriteRule ^ index.php [QSA,L]\n"
            . "SetEnv API_KEY abc123\n"
            . "AuthUserFile /home/jdupont/.htpasswd\n"
            . "Require user marie jdupont\n"
            . "<Files \"cron.php\">\n    Require all denied\n</Files>\n";
        $entries = $this->extract($this->archive([
            'webserver/htaccess/.htaccess' => $htaccess,
            'webserver/htaccess/jdupont/public_html/.htaccess' => "SetEnvIf Request_URI \"x\" tok=secret flag\n",
            'webserver/htaccess/public/.htaccess' => "RewriteEngine On\n",
            'webserver/config/apache2.conf' => "SetEnv DB_PASS hunter2\nServerRoot /etc/apache2\n",
            'webserver/config/odd@example.com.conf' => "x\n",
        ]));

        $this->assertSame(
            "RewriteEngine On\n"
            . "RewriteRule ^ index.php [QSA,L]\n"
            . "SetEnv API_KEY [retiré]\n"
            . "AuthUserFile [retiré]\n"
            . "<Files \"cron.php\">\n    Require all denied\n</Files>\n",
            preg_replace('/^Require user .*\n/m', '', $entries['webserver/htaccess/.htaccess'])
        );
        $this->assertSame(
            1,
            preg_match('/^Require user (user-\d+) (user-\d+)$/m', $entries['webserver/htaccess/.htaccess'], $users)
        );
        $this->assertNotSame($users[1], $users[2], 'two users stay two users');
        $this->assertSame(
            "SetEnvIf Request_URI \"x\" tok=[retiré] flag\n",
            $entries['webserver/htaccess/dir-1/dir-2/.htaccess'],
            'the folders somebody added are tokens, the values are masked'
        );
        $this->assertArrayHasKey('webserver/htaccess/public/.htaccess', $entries, 'the site\'s own folders are kept');
        $this->assertSame(
            "SetEnv DB_PASS [retiré]\nServerRoot /etc/apache2\n",
            $entries['webserver/config/apache2.conf']
        );
        $this->assertArrayHasKey('webserver/config/config-1.conf', $entries);
        $this->assertStringNotContainsString('hunter2', implode("\n", $entries));
        $this->assertStringNotContainsString('abc123', implode("\n", $entries));
        $this->assertStringNotContainsString(
            'jdupont',
            implode("\n", array_keys($entries)) . $entries['webserver/htaccess/.htaccess']
        );
    }

    public function testAnNginxConfigurationKeepsItsStructureAndLosesItsSecrets(): void
    {
        $conf = "server {\n    listen 80;\n    root /var/www/html;\n"
            . "    fastcgi_param DB_PASSWORD \"hunter2\";\n"
            . "    proxy_set_header Authorization \"Bearer abc.def\";\n"
            . "    fastcgi_param API_URL https://api.example.org/v1?token=s3cr3t;\n}\n";
        $entries = $this->extract($this->archive(['webserver/config/nginx.conf' => $conf]));
        $out = $entries['webserver/config/nginx.conf'];

        foreach (['hunter2', 'abc.def', 's3cr3t'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
        $this->assertStringContainsString("server {\n    listen 80;\n    root /var/www/html;\n", $out);
    }

    /** What ScoutMagic ships must reach the triage exactly as it is. */
    public function testTheHtaccessFilesScoutMagicShipsComeOutUnchanged(): void
    {
        $root = dirname(__DIR__, 3);
        $public = (string) file_get_contents($root . '/public/.htaccess');
        $assets = (string) file_get_contents($root . '/public/assets/.htaccess');
        $this->assertNotSame('', $public);

        $entries = $this->extract($this->archive([
            'webserver/htaccess/public/.htaccess' => $public,
            'webserver/htaccess/public/assets/.htaccess' => $assets,
        ]));

        $this->assertSame($public, $entries['webserver/htaccess/public/.htaccess']);
        $this->assertSame($assets, $entries['webserver/htaccess/public/assets/.htaccess']);
    }

    public function testTheReadmeSaysWhatIsReplacedAndWhatIsNot(): void
    {
        $readme = $this->extract($this->archive())[TriageExtractBuilder::README_ENTRY];

        $this->assertStringContainsString('logs/log-N-<type>.log', $readme);
        $this->assertStringContainsString('SetEnv', $readme);
        $this->assertStringContainsString('Les en-têtes de réponse (Header)', $readme);
        $this->assertStringContainsString('8.4.1.2', $readme);
        $this->assertStringContainsString('[client …] ou', $readme);
    }

    private function ticket(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'reference' => 'SUP-ABC234',
            'installation_id' => 1,
            'category' => TicketCategory::of('desk_import'),
            'description' => "L'import Desk s'arrête à mi-parcours pour Marie Dupont depuis 203.0.113.50.",
            'contact_email' => self::CONTACT,
            'site_version' => '1.0.41',
            'php_version' => '8.4.0',
            'status' => 'open',
            'created_at' => '2026-09-06 08:00:00',
            'closed_at' => null,
            'resolution_note' => null,
            'archive_file_id' => 12,
            'archive_received_at' => '2026-09-06 08:01:00',
            'github_issue_number' => null,
            'github_issue_linked_at' => null,
            'statistics_snapshot' => ['instance_url' => 'https://unite-de-test.example.be'],
        ], $overrides);
    }

    /**
     * A diagnostic archive as the sending installation builds one, with
     * the entries this builder has to decide about.
     *
     * @param array<string, string> $extra
     */
    private function archive(array $extra = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sm-triage-test-');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);

        $zip->addEmptyDir('logs');
        $zip->addFromString('logs/error.log', "[06-Sep-2026 12:30:45] PHP Fatal error: Uncaught Error at 203.0.113.7 for parent@example.org\n");
        $zip->addFromString('logs/summary.txt', "# Journaux serveur\n");
        $zip->addFromString('webserver/summary.txt', "Apache/2.4\n");
        $zip->addFromString('statistics.json', (string) json_encode([
            'statistics_schema_version' => 1,
            'installation_id' => '0a1b2c3d4e5f60718293a4b5c6d7e8f9',
            'instance_url' => 'https://unite-de-test.example.be',
            'scoutmagic' => ['version' => '1.0.41'],
            'usage' => ['active_members' => 118],
        ]));
        $zip->addFromString('collection-status.json', '{"collectors":[]}');
        $zip->addFromString('phpinfo.html', '<html>PHP Version 8.4.0 DOCUMENT_ROOT=/var/www</html>');
        $zip->addFromString('configuration-parameters.xlsx', TabularSpreadsheet::build(['Clé', 'Valeur'], [['site_name', 'Unité de test']], 'Paramètres'));
        $zip->addFromString('new-collector.txt', "something a newer version writes\n");
        $zip->addFromString('event-journal.xlsx', TabularSpreadsheet::build(
            ['Horodatage (heure locale du serveur)', 'Compte utilisateur', 'Adresse IP', 'Catégorie', 'Type', 'Niveau', 'Description', 'Contexte'],
            [
                ['2026-09-06 08:00:00+02:00', '42', '203.0.113.9', 'auth', 'login_failed', 'warning', 'Échec de connexion', '{"source_ip":"198.51.100.4"}'],
                ['2026-09-06 08:01:00+02:00', '7', '203.0.113.9', 'auth', 'login_ok', 'info', 'Connexion', ''],
            ],
            'Journal 48h'
        ));

        foreach ($extra as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /**
     * @return array<string, string> entry name => content
     */
    private function extract(string $archive, ?array $ticket = null): array
    {
        $bytes = (new TriageExtractBuilder())->build(
            $ticket ?? $this->ticket(),
            $archive,
            181,
            new \DateTimeImmutable('2026-09-06 10:00:00')
        );

        $path = tempnam(sys_get_temp_dir(), 'sm-triage-out-test-');
        file_put_contents($path, $bytes);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true, 'the extract is not a readable zip');

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $entries;
    }
}
