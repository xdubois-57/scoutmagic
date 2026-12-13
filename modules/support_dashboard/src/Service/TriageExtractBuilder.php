<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Service;

use Core\Support\LogTokenRedaction;
use Modules\SupportDashboard\TicketCategory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;

/**
 * Turns the diagnostic archive an installation transmitted into the
 * reduced, anonymised copy the automated GitHub triage reads
 * (ARCHITECTURE.md §8.49sexies).
 *
 * **An allowlist, never a denylist.** Every entry of the archive is
 * either named here — copied as text after scrubbing, or converted from
 * a spreadsheet — or it is left out and the README says so. A collector
 * added to the archive tomorrow therefore reaches no extract until
 * somebody reads what it writes and adds it here; the failure mode of
 * the other design is a new file leaking on the day it appears.
 *
 * **Left out on purpose**: `phpinfo.html`, which describes the hosting
 * in a detail a triage never needs and a reader could quote;
 * `configuration-parameters.xlsx`, whose rows include the unit's name
 * and addresses; the ticket's description, a free text an administrator
 * may have written a member's name into and that nothing here could
 * anonymise — the reporter's own words on the public issue are the
 * words the triage reads; and, inside `statistics.json`, the
 * `installation_id` and `instance_url` fields the usage report carries
 * (the report is not anonymous by design, ARCHITECTURE.md §8.47). The
 * ticket's contact address is not in the archive and is not added.
 *
 * **Names are anonymised like contents** (issue #1535). An entry's name is
 * written by another installation's collector from the host's own file
 * names, and a log can be called `jean.dupont@example.com-error.log`. Every
 * log is emitted as `logs/log-N-<type>.log`, the type — `error`, `access`,
 * `ssl_error`… — kept only when it is one of the known ones; the folders
 * of a `.htaccess` path are kept only when ScoutMagic itself has such a
 * folder, and become `dir-N` otherwise; a server configuration file is kept
 * under the name of the four the collector looks for. A name with a `..`
 * segment, a leading `/`, a backslash or a control character is refused and
 * named in the README under a token, never written. The `.htaccess` and
 * server configuration files keep their content apart from the values
 * {@see ServerConfigScrubber} masks.
 *
 * **What the extract does not claim.** A site's own address can still
 * appear where the server wrote it — a log file's path, a virtual host
 * name in `webserver/summary.txt`. That names an organisation, not a
 * person, and the README says it may be there rather than promising it
 * is not.
 *
 * **Bounded, because the input is another installation's upload.** The
 * intake caps the archive at 60 MB and the generator's own limits put a
 * real one far below that, but a zip's declared sizes are what its
 * author wrote, so every entry is read through a stream with a hard
 * byte ceiling and the whole extract has one too. An entry over the
 * ceiling is omitted and named, never truncated in silence.
 *
 * The extract is built in memory from two temporary files that live for
 * the length of the call and are unlinked in a `finally` — the same
 * shape `SupportPackageService::generate()` uses, and the reason it can
 * be served without a plaintext copy ever resting on the receiver's disk.
 */
final class TriageExtractBuilder
{
    public const README_ENTRY = 'LISEZ-MOI.txt';
    public const TICKET_ENTRY = 'ticket.txt';


    /** The generator caps a single log at 2 MB; four times that is generous. */
    public const MAX_ENTRY_BYTES = 8 * 1024 * 1024;

    /** Well above a real archive's text, well below the 60 MB intake cap. */
    public const MAX_TOTAL_BYTES = 40 * 1024 * 1024;

    /**
     * A spreadsheet is a zip inside the zip, and its ceiling is measured
     * on what it UNPACKS to, not on its 8 MB of compressed bytes: a sheet
     * XML of a few hundred megabytes zips to almost nothing, and
     * PhpSpreadsheet keeps about a kilobyte per cell once loaded. So the
     * declared size of the sheet and shared-string parts is read off the
     * inner zip's directory before anything is loaded, and past this
     * the entry is omitted and named. Then the reader itself is bounded
     * — rows, columns, no empty cells — in case the directory lied.
     */
    public const MAX_SHEET_XML_BYTES = 16 * 1024 * 1024;
    public const MAX_SHEET_ROWS = 50000;
    public const MAX_SHEET_COLUMNS = 64;

    /** The usage report, whose two identifying fields are removed before the scrub. */
    private const STATISTICS_ENTRY = 'statistics.json';

    /** @var list<string> keys dropped from the usage report, at any depth */
    private const STATISTICS_DROPPED_KEYS = ['installation_id', 'instance_url'];

    /**
     * Entries copied as text, once scrubbed. Exact names, as the
     * collectors under `core/Support/Collector/` write them.
     */
    private const TEXT_ENTRIES = [
        self::STATISTICS_ENTRY,
        'database-structure.sql',
        'event-journal-resume.txt',
        'request-timelines.csv',
        'request-timelines-resume.txt',
        'scheduler-settings.txt',
        'extensions.txt',
        'opcache.json',
        'filesystem.txt',
        'commands.txt',
        'background-execution.txt',
        'cron-cadence.txt',
        'collection-status.json',
        'README.txt',
    ];

    /** Directories whose every entry is copied as text, once scrubbed. */
    private const TEXT_PREFIXES = ['logs/', 'webserver/'];

    /** What the collectors write under their own, fixed names — kept as they are. */
    private const FIXED_NAMES = ['logs/summary.txt', 'logs/errors-resume.txt', 'webserver/summary.txt'];

    /** The two summaries that list, one line per file, the names the host gave. */
    private const SUMMARY_ENTRIES = ['logs/summary.txt', 'webserver/summary.txt'];

    private const STATUS_ENTRY = 'collection-status.json';

    private const HTACCESS_PREFIX = 'webserver/htaccess/';
    private const CONFIG_PREFIX = 'webserver/config/';

    /** @var list<string> the server configuration files the collector looks for, by name */
    private const KNOWN_CONFIG_NAMES = ['apache2.conf', 'httpd.conf', 'nginx.conf'];

    /**
     * Folders of the installation itself: only these keep their name in the
     * path of a `.htaccess`. Anything else is a folder somebody added, and
     * may be named after a person.
     *
     * @var list<string>
     */
    private const OWN_FOLDERS = [
        'public', 'assets', 'storage', 'core', 'modules', 'config', 'bootstrap', 'schema', 'scripts',
        'docs', 'tests', 'types', 'vendor', 'files', 'uploads', 'cache', 'temp', 'logs',
    ];

    /**
     * The kinds of log a web server or PHP writes, longest first so that
     * `ssl_error` is not read as `error`.
     *
     * @var list<string>
     */
    private const LOG_TYPES = ['ssl_error', 'ssl_access', 'php_errors', 'php_error', 'error', 'access', 'debug'];

    /**
     * Spreadsheets converted to CSV. `tokenise` names the columns whose
     * every value becomes a token of that kind, whatever it looks like:
     * the event journal's user-account and IP columns are personal by
     * position, not by shape.
     *
     * @var array<string, array{csv: string, tokenise: array<int, string>}>
     */
    private const SPREADSHEET_ENTRIES = [
        'event-journal.xlsx' => ['csv' => 'event-journal.csv', 'tokenise' => [1 => 'user', 2 => 'ip']],
        'scheduled-tasks.xlsx' => ['csv' => 'scheduled-tasks.csv', 'tokenise' => []],
        'update-history.xlsx' => ['csv' => 'update-history.csv', 'tokenise' => []],
    ];

    /**
     * Entries left out by decision, with the sentence the README gives.
     *
     * @var array<string, string>
     */
    private const EXCLUDED_ENTRIES = [
        'phpinfo.html' => "la configuration détaillée de PHP sur l'hébergement",
        'configuration-parameters.xlsx' => 'les paramètres de configuration du site, qui nomment l\'unité',
    ];

    /**
     * @param array<string, mixed> $ticket a hydrated ticket row
     * @param string $archiveBytes the archive exactly as the installation sent it
     * @param int $issueNumber the GitHub issue the extract is being built for
     * @return string the extract, a zip
     * @throws \RuntimeException when neither zip could be opened
     */
    public function build(array $ticket, string $archiveBytes, int $issueNumber, \DateTimeImmutable $now): string
    {
        $scrubber = new TriageExtractScrubber();

        $sourcePath = tempnam(sys_get_temp_dir(), 'sm-triage-in-');
        $targetPath = tempnam(sys_get_temp_dir(), 'sm-triage-out-');
        if ($sourcePath === false || $targetPath === false) {
            throw new \RuntimeException('Could not allocate a temporary file for the triage extract.');
        }

        try {
            if (file_put_contents($sourcePath, $archiveBytes) === false) {
                throw new \RuntimeException('Could not write the archive to a temporary file.');
            }

            $source = new \ZipArchive();
            if ($source->open($sourcePath, \ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException('The transmitted archive could not be opened as a zip.');
            }

            $target = new \ZipArchive();
            if ($target->open($targetPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                $source->close();
                throw new \RuntimeException('Could not create the triage extract.');
            }

            $copied = [];
            $omitted = [];
            $written = [];
            $renames = [];
            $deferred = [];
            $totalBytes = 0;

            for ($i = 0; $i < $source->numFiles; $i++) {
                $stat = $source->statIndex($i);
                if ($stat === false) {
                    continue;
                }

                $name = (string) $stat['name'];
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }

                if (self::isUnsafeName($name)) {
                    $omitted['entrée ' . $scrubber->token('refused', $name)]
                        = 'nom refusé (segment « .. », chemin absolu ou caractère interdit) : non copiée';
                    continue;
                }

                $label = self::omittedLabel($name, $scrubber);

                if (isset(self::EXCLUDED_ENTRIES[$name])) {
                    $omitted[$label] = self::EXCLUDED_ENTRIES[$name] . ' (retirée par décision)';
                    continue;
                }

                $spreadsheet = self::SPREADSHEET_ENTRIES[$name] ?? null;
                if ($spreadsheet === null && !self::isTextEntry($name)) {
                    $omitted[$label] = 'rubrique inconnue de cette version du site, non copiée par précaution';
                    continue;
                }

                $content = self::readBounded($source, $name);
                if ($content === null) {
                    $omitted[$label] = 'entrée trop volumineuse (plus de ' . self::MAX_ENTRY_BYTES . ' octets)';
                    continue;
                }

                if ($spreadsheet !== null) {
                    $outputName = $spreadsheet['csv'];
                    $output = self::spreadsheetToCsv($content, $spreadsheet['tokenise'], $scrubber);
                    if ($output === null) {
                        $omitted[$label] = 'feuille de calcul illisible ou trop volumineuse une fois décompressée,'
                            . ' non copiée';
                        continue;
                    }
                } else {
                    $outputName = self::outputName($name, $scrubber);
                    if (in_array($name, self::SUMMARY_ENTRIES, true)) {
                        // Written once every other entry has its new name:
                        // these two files list the host's original ones.
                        $deferred[$name] = $content;
                        continue;
                    }
                    if (str_starts_with($name, 'logs/')) {
                        $content = self::withoutSourcePath($content, $outputName);
                    } elseif ($name === self::STATUS_ENTRY) {
                        $content = self::withoutNotePaths($content, $scrubber);
                    }
                    if (str_starts_with($name, self::HTACCESS_PREFIX) || str_starts_with($name, self::CONFIG_PREFIX)) {
                        // A configuration is not a visitor's log: only what
                        // identifies somebody changes (issue #1535).
                        $output = $scrubber->scrubConfiguration(ServerConfigScrubber::scrub($content, $scrubber));
                    } else {
                        $output = $scrubber->scrub(
                            $name === self::STATISTICS_ENTRY ? self::withoutIdentity($content) : $content
                        );
                    }
                }

                if (isset($written[$outputName])) {
                    $omitted[$outputName . ' (doublon)'] = 'deux entrées de l\'archive portent le même nom une fois'
                        . ' anonymisé, la seconde n\'est pas copiée';
                    continue;
                }

                if ($totalBytes + strlen($output) > self::MAX_TOTAL_BYTES) {
                    $omitted[$outputName] = 'volume total de l\'extrait atteint, non copiée';
                    continue;
                }

                $written[$outputName] = true;
                $renames[$name] = $outputName;
                $target->addFromString($outputName, $output);
                $copied[] = $outputName;
                $totalBytes += strlen($output);
            }

            foreach ($deferred as $name => $content) {
                $output = $scrubber->scrub(self::withoutListedNames($name, $content, $renames, $scrubber));
                if ($totalBytes + strlen($output) > self::MAX_TOTAL_BYTES) {
                    $omitted[$name] = 'volume total de l\'extrait atteint, non copiée';
                    continue;
                }

                $target->addFromString($name, $output);
                $copied[] = $name;
                $totalBytes += strlen($output);
            }

            $source->close();

            $target->addFromString(self::TICKET_ENTRY, self::renderTicket($ticket));
            $target->addFromString(
                self::README_ENTRY,
                self::renderReadme($ticket, $issueNumber, $now, $copied, $omitted, $scrubber)
            );
            $target->close();

            $bytes = @file_get_contents($targetPath);
            if ($bytes === false) {
                throw new \RuntimeException('The triage extract could not be read back.');
            }

            return $bytes;
        } finally {
            @unlink($sourcePath);
            @unlink($targetPath);
        }
    }

    /**
     * A name another installation wrote that could leave the archive's own
     * tree once unpacked — a `..` segment, a leading slash, a backslash, a
     * NUL or another control character. `unzip` refuses these too, but
     * that is a defence held by a third-party tool, not by this class.
     */
    private static function isUnsafeName(string $name): bool
    {
        if (str_starts_with($name, '/') || preg_match('/[\\\\\\x00-\\x1f\\x7f]/', $name) === 1) {
            return true;
        }

        return in_array('..', explode('/', $name), true);
    }

    /**
     * The name an entry has in the extract. The collectors' own fixed names
     * are kept; every name that comes from the host's file system is
     * replaced by a token, the folders of a `.htaccess` kept only when they
     * are the installation's own.
     */
    private static function outputName(string $name, TriageExtractScrubber $scrubber): string
    {
        if (in_array($name, self::TEXT_ENTRIES, true) || in_array($name, self::FIXED_NAMES, true)) {
            return $name;
        }

        if (str_starts_with($name, 'logs/')) {
            $normalised = str_replace('-', '_', strtolower(basename($name)));
            $type = 'log';
            foreach (self::LOG_TYPES as $known) {
                if (str_contains($normalised, $known)) {
                    $type = $known;
                    break;
                }
            }

            return 'logs/' . $scrubber->token('log', $name) . '-' . $type . '.log';
        }

        if (str_starts_with($name, self::HTACCESS_PREFIX)) {
            $segments = explode('/', substr($name, strlen(self::HTACCESS_PREFIX)));
            $file = array_pop($segments);
            $kept = array_map(
                fn (string $segment): string => in_array($segment, self::OWN_FOLDERS, true)
                    ? $segment
                    : $scrubber->token('dir', $segment),
                $segments
            );

            return self::HTACCESS_PREFIX
                . implode('/', array_merge($kept, [$file === '.htaccess' ? $file : $scrubber->token('file', $name)]));
        }

        if (str_starts_with($name, self::CONFIG_PREFIX)) {
            $base = basename($name);

            return self::CONFIG_PREFIX
                . (in_array($base, self::KNOWN_CONFIG_NAMES, true)
                    ? $base
                    : $scrubber->token('config', $name) . '.conf');
        }

        return 'webserver/' . $scrubber->token('file', $name) . '.txt';
    }

    /**
     * A copied log opens with `# Source : <path on the host>`: the path is
     * replaced by the anonymised name the file now has.
     */
    private static function withoutSourcePath(string $content, string $outputName): string
    {
        return (string) preg_replace('/\A# Source : [^\n]*/', '# Source : ' . $outputName, $content, 1);
    }

    /**
     * A note such as « /var/log/x.log tronqué à N octets » of
     * `collection-status.json` names a host file: the path becomes a token.
     */
    private static function withoutNotePaths(string $json, TriageExtractScrubber $scrubber): string
    {
        return (string) preg_replace_callback(
            '~"((?:[^"\\\\]|\\\\.)+) (tronqu(?:é|\\\\u00e9) (?:à|\\\\u00e0) \d+ octets)"~u',
            static fn (array $m): string => '"' . $scrubber->token('file', $m[1]) . ' ' . $m[2] . '"',
            $json
        );
    }

    /**
     * `logs/summary.txt` and `webserver/summary.txt` list every file by the
     * name the host gave it. Each line is rewritten with the anonymised name
     * of the entry it describes, or a token when that entry was not copied;
     * the lines about the server's own configuration paths are kept.
     *
     * @param array<string, string> $renames original entry name => anonymised name
     */
    private static function withoutListedNames(
        string $entry,
        string $text,
        array $renames,
        TriageExtractScrubber $scrubber
    ): string {
        $lines = explode("\n", $text);
        foreach ($lines as $index => $line) {
            if ($entry === 'logs/summary.txt') {
                $lines[$index] = self::logSummaryLine($line, $renames, $scrubber);
            } elseif (preg_match('/^- ([^\/].*?)( \(illisible\))?$/', $line, $m) === 1) {
                $key = self::HTACCESS_PREFIX . $m[1];
                $new = isset($renames[$key])
                    ? substr($renames[$key], strlen(self::HTACCESS_PREFIX))
                    : $scrubber->token('file', $m[1]);
                $lines[$index] = '- ' . $new . ($m[2] ?? '');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $renames
     */
    private static function logSummaryLine(string $line, array $renames, TriageExtractScrubber $scrubber): string
    {
        if (preg_match('/^- (.+) : copié sous logs\/(.+?) (\(.*)$/', $line, $m) === 1) {
            $new = $renames['logs/' . $m[2]] ?? $scrubber->token('file', $m[1]);

            return '- ' . $new . ' : copié sous ' . $new . ' ' . $m[3];
        }

        if (preg_match('/^- (.+) : (indisponible|illisible|non copié.*)$/', $line, $m) === 1) {
            return '- ' . $scrubber->token('file', $m[1]) . ' : ' . $m[2];
        }

        return $line;
    }

    /**
     * How an entry that is NOT copied is named in the README: the same
     * anonymised name it would have had, so the list of what was left out
     * never writes down a person's file name.
     */
    private static function omittedLabel(string $name, TriageExtractScrubber $scrubber): string
    {
        if (
            isset(self::EXCLUDED_ENTRIES[$name]) || isset(self::SPREADSHEET_ENTRIES[$name])
            || in_array($name, self::TEXT_ENTRIES, true) || in_array($name, self::FIXED_NAMES, true)
        ) {
            return $name;
        }

        if (
            str_starts_with($name, 'logs/') || str_starts_with($name, self::HTACCESS_PREFIX)
            || str_starts_with($name, self::CONFIG_PREFIX)
        ) {
            return self::outputName($name, $scrubber);
        }

        return 'entrée ' . $scrubber->token('unknown', $name);
    }

    private static function isTextEntry(string $name): bool
    {
        if (in_array($name, self::TEXT_ENTRIES, true)) {
            return true;
        }

        foreach (self::TEXT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entry's bytes, or null when it is larger than the ceiling —
     * measured by reading, not by trusting the size the zip declares.
     */
    private static function readBounded(\ZipArchive $zip, string $name): ?string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            return null;
        }

        try {
            $content = stream_get_contents($stream, self::MAX_ENTRY_BYTES + 1);
        } finally {
            fclose($stream);
        }

        if ($content === false || strlen($content) > self::MAX_ENTRY_BYTES) {
            return null;
        }

        return $content;
    }

    /**
     * First sheet to CSV, every cell scrubbed, the named columns
     * tokenised whatever they hold. Null when PhpSpreadsheet cannot read
     * the bytes at all.
     *
     * @param array<int, string> $tokenise column index => token kind
     */
    private static function spreadsheetToCsv(string $xlsx, array $tokenise, TriageExtractScrubber $scrubber): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'sm-triage-xlsx-');
        if ($path === false) {
            return null;
        }

        try {
            if (file_put_contents($path, $xlsx) === false) {
                return null;
            }

            if (self::declaredSheetBytes($path) > self::MAX_SHEET_XML_BYTES) {
                return null;
            }

            $reader = new XlsxReader();
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= TriageExtractBuilder::MAX_SHEET_ROWS
                        && Coordinate::columnIndexFromString($columnAddress) <= TriageExtractBuilder::MAX_SHEET_COLUMNS;
                }
            });

            try {
                $spreadsheet = $reader->load($path);
                $rows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
                $spreadsheet->disconnectWorksheets();
            } catch (\Throwable) {
                return null;
            }
        } finally {
            @unlink($path);
        }

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return null;
        }

        foreach ($rows as $rowIndex => $row) {
            $cells = [];
            foreach (array_values((array) $row) as $columnIndex => $value) {
                $text = $value === null ? '' : (string) $value;
                // Row 0 is the header; the tokenised columns are
                // replaced from the first data row on.
                if ($rowIndex > 0 && $text !== '' && isset($tokenise[$columnIndex])) {
                    $text = $scrubber->token($tokenise[$columnIndex], $text);
                }
                $cells[] = $scrubber->scrub($text);
            }
            fputcsv($out, $cells, ',', '"', '\\', "\n");
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv === false ? null : $csv;
    }

    /**
     * The usage report without the two fields that identify the
     * installation, at any depth. Bytes that do not parse as JSON are
     * returned as they are, for the scrub to do what it can.
     */
    private static function withoutIdentity(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }

        $strip = static function (array $node) use (&$strip): array {
            foreach ($node as $key => $value) {
                if (is_string($key) && in_array($key, self::STATISTICS_DROPPED_KEYS, true)) {
                    $node[$key] = '[retiré]';
                    continue;
                }
                if (is_array($value)) {
                    $node[$key] = $strip($value);
                }
            }

            return $node;
        };

        return (string) json_encode(
            $strip($decoded),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * What the workbook's sheet and shared-string parts say they unpack
     * to, summed off the inner zip's directory. A file that is not a zip
     * at all answers the ceiling, so the reader is never asked to open
     * it — the same fail-closed answer as an oversized one.
     */
    private static function declaredSheetBytes(string $path): int
    {
        $inner = new \ZipArchive();
        if ($inner->open($path, \ZipArchive::RDONLY) !== true) {
            return self::MAX_SHEET_XML_BYTES + 1;
        }

        $bytes = 0;
        try {
            for ($i = 0; $i < $inner->numFiles; $i++) {
                $stat = $inner->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $name = (string) $stat['name'];
                if (str_starts_with($name, 'xl/worksheets/') || $name === 'xl/sharedStrings.xml') {
                    $bytes += (int) $stat['size'];
                }
            }
        } finally {
            $inner->close();
        }

        return $bytes;
    }

    /**
     * The ticket as the triage may see it: category, versions, dates.
     * Never the description (a free text nobody can anonymise), never
     * the contact address, never the installation.
     *
     * @param array<string, mixed> $ticket
     */
    private static function renderTicket(array $ticket): string
    {
        $category = $ticket['category'] ?? null;

        $lines = [
            '# Ticket de support ' . (string) ($ticket['reference'] ?? ''),
            'Catégorie              : '
                . ($category instanceof TicketCategory ? $category->label() : 'Non précisée'),
            'Reçu le                : ' . (string) ($ticket['created_at'] ?? ''),
            'Statut                 : ' . ((($ticket['status'] ?? '') === 'closed') ? 'clôturé' : 'ouvert'),
            'Version du site        : ' . (string) ($ticket['site_version'] ?? 'non renseignée'),
            'Version de PHP         : ' . (string) ($ticket['php_version'] ?? 'non renseignée'),
            'Archive reçue le       : ' . (string) ($ticket['archive_received_at'] ?? ''),
            '',
            'La description écrite par l\'administrateur n\'est pas copiée : c\'est un texte libre',
            'qui peut nommer quelqu\'un. Ce que le rapporteur a écrit sur l\'issue est ce qui compte.',
        ];

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $ticket
     * @param list<string> $copied
     * @param array<string, string> $omitted entry => why
     */
    private static function renderReadme(
        array $ticket,
        int $issueNumber,
        \DateTimeImmutable $now,
        array $copied,
        array $omitted,
        TriageExtractScrubber $scrubber
    ): string {
        $lines = [
            '# Extrait de triage — ticket ' . (string) ($ticket['reference'] ?? ''),
            '',
            'Généré le ' . $now->format('Y-m-d H:i:s') . ' (UTC) par le site support de ScoutMagic pour le triage',
            'automatique de l\'issue GitHub n°' . $issueNumber . '.',
            '',
            'Ce fichier est une COPIE RÉDUITE ET ANONYMISÉE de l\'archive de diagnostic que',
            'l\'installation a transmise avec son ticket. Il est produit à la demande, jamais',
            'conservé, et destiné à un agent de triage qui lit du code — pas à une personne.',
            'Rien de ce qu\'il contient ne doit être cité mot pour mot dans un commentaire',
            'public : il décrit l\'hébergement de quelqu\'un.',
            '',
            '## Ce qui a été retiré',
            '',
        ];

        foreach ($omitted as $name => $why) {
            // A name is written by another installation's host, so it is
            // scrubbed like any other text before it reaches this file.
            $lines[] = '- ' . $scrubber->scrub((string) $name) . ' : ' . $why;
        }
        $lines[] = '- la description du ticket : un texte libre que rien ne peut anonymiser ; ce que le';
        $lines[] = '  rapporteur a écrit sur l\'issue publique est ce que le triage lit.';
        $lines[] = '- dans statistics.json, les champs installation_id et instance_url du rapport';
        $lines[] = '  d\'utilisation, remplacés par « [retiré] ».';
        $lines[] = '- l\'adresse de contact du ticket : elle n\'est pas dans l\'archive et n\'est pas ajoutée.';
        $lines[] = '';
        $lines[] = '## Ce qui a été transformé';
        $lines[] = '';
        $lines[] = '- Chaque adresse IP est remplacée par un jeton stable (ip-1, ip-2…) : deux lignes';
        $lines[] = '  portant le même jeton viennent du même client, et rien ne permet de retrouver';
        $lines[] = '  l\'adresse. La table de correspondance n\'existe que le temps de la génération.';
        $lines[] = '  Adresses distinctes remplacées : ' . $scrubber->count('ip') . '.';
        $lines[] = '- Chaque adresse e-mail devient email-N (' . $scrubber->count('email') . ' distincte(s)),';
        $lines[] = '  chaque compte utilisateur du journal user-N (' . $scrubber->count('user') . '),';
        $lines[] = '  chaque identifiant hexadécimal long — session, jeton, fichier — hex-N';
        $lines[] = '  (' . $scrubber->count('hex') . '), et chaque identifiant de membre ou de compte';
        $lines[] = '  reconnaissable — après /members/, /users/ et leurs variantes dans un chemin,';
        $lines[] = '  ou dans un champ member_id, user_id, *_id — id-N (' . $scrubber->count('id') . ').';
        $lines[] = '- La valeur de tout paramètre d\'URL qui n\'est pas un simple nombre est masquée :';
        $lines[] = '  une recherche, un filtre par nom, un jeton de réinitialisation voyagent ainsi.';
        $lines[] = '- Chaque jeton d\'accès porté par le chemin d\'une adresse — flux d\'agenda, partage,';
        $lines[] = '  tableau de rétro, lien court, fichier, ancre — devient ' . LogTokenRedaction::MARKER . ',';
        $lines[] = '  même si l\'installation l\'avait laissé en clair dans ses journaux.';
        $lines[] = '- Les adresses IPv6 suivies d\'un port dans un champ [client …] ou [remote …] sont';
        $lines[] = '  remplacées sans le port ; la forme ::ffff:a.b.c.d partage le jeton de l\'IPv4 ;';
        $lines[] = '  les noms d\'hôte ip-a-b-c-d aussi.';
        $lines[] = '- Les noms des fichiers de journal deviennent logs/log-N-<type>.log (le type —';
        $lines[] = '  error, access, ssl_error… — est gardé s\'il est connu) ; les dossiers d\'un';
        $lines[] = '  .htaccess qui ne sont pas ceux du site deviennent dir-N. Cela vaut aussi pour';
        $lines[] = '  les noms cités dans ce fichier.';
        $lines[] = '- Dans les .htaccess et les fichiers de configuration du serveur, le nom des';
        $lines[] = '  directives et la structure restent ; sont remplacés par « '
            . ServerConfigScrubber::MARKER . ' » la';
        $lines[] = '  valeur de SetEnv, les affectations de SetEnvIf / BrowserMatch, la valeur de';
        $lines[] = '  RequestHeader set|add|append|merge, le chemin de AuthUserFile / AuthGroupFile,';
        $lines[] = '  et par user-N les noms après « Require user ». Les en-têtes de réponse (Header)';
        $lines[] = '  restent : ils sont envoyés à tous les visiteurs.';
        $lines[] = '- Le nom de compte d\'un chemin /home/<compte>/ ou /var/www/vhosts/<compte>/ devient';
        $lines[] = '  account-N (' . $scrubber->count('account') . '), l\'utilisateur distant d\'un journal d\'accès';
        $lines[] = '  remote-user-N, et une valeur de paramètre d\'URL de neuf chiffres ou plus num-N.';
        $lines[] = '- Les feuilles de calcul sont converties en CSV ; les colonnes « Compte';
        $lines[] = '  utilisateur » et « Adresse IP » du journal des événements sont tokenisées';
        $lines[] = '  en entier.';
        $lines[] = '';
        $lines[] = '## Ce qui peut rester';
        $lines[] = '';
        $lines[] = '- L\'adresse du site lui-même, là où le serveur l\'a écrite : chemin d\'un fichier';
        $lines[] = '  de journal, nom d\'hôte dans webserver/summary.txt. Elle désigne une unité, pas';
        $lines[] = '  une personne, et le rapporteur la donne en général sur l\'issue.';
        $lines[] = '- Des identifiants numériques hors des formes reconnues ci-dessus, qui ne';
        $lines[] = '  désignent rien sans la base de données du site.';
        $lines[] = '- Un numéro de version à quatre groupes (8.4.1.2) est pris pour une adresse IPv4 et';
        $lines[] = '  remplacé ; une adresse IPv6 écrite avec un :port hors d\'un champ [client …] ou';
        $lines[] = '  [remote …] ne se distingue pas d\'une adresse plus longue et peut être lue de';
        $lines[] = '  travers ; une adresse IPv4 collée à une lettre (v8.4.1.2, php192.0.2.33) est gardée.';
        $lines[] = '- Un nom propre écrit dans un texte libre d\'un message d\'erreur, ou dans une valeur';
        $lines[] = '  que les règles ci-dessus ne reconnaissent pas.';
        $lines[] = '';
        $lines[] = '## Contenu';
        $lines[] = '';
        $lines[] = '- ' . self::TICKET_ENTRY . ' : le ticket — catégorie, versions, dates. Pas la description.';
        foreach ($copied as $name) {
            $lines[] = '- ' . $name;
        }
        $lines[] = '';
        $lines[] = 'Les horodatages gardent la zone de l\'horloge qui les a écrits : voir logs/summary.txt';
        $lines[] = 'et collection-status.json dans l\'archive d\'origine, copiés ici tels quels.';

        return implode("\n", $lines) . "\n";
    }
}
