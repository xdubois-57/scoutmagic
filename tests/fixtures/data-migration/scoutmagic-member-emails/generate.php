<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/**
 * Writes the example archives of the `scoutmagic-member-emails` format
 * (docs/formats/data-migration/member-emails.md) next to this script:
 *
 * - `exemple.zip` — the valid example. Three addresses for the two members
 *   every end-to-end instance has (`E2E-ADMIN` and `E2E-MEMBER`, seeded by
 *   scripts/e2e-support.php): all three are imported, one of them written
 *   with capitals to show it is stored in lower case.
 * - `elements-invalides.zip` — a structurally valid archive whose lines
 *   each fall into one reason of the report that needs no particular state
 *   of the site, and one valid line to show the others do not stop it.
 * - `invalide-empreinte.zip`, `invalide-version.zip`,
 *   `invalide-extension.zip` — archives refused as a whole before
 *   anything is written.
 *
 * The addresses are on `example.org`, reserved for documentation, and the
 * desk ids are those of the end-to-end fixtures: nobody real (D1).
 *
 *     php tests/fixtures/data-migration/scoutmagic-member-emails/generate.php
 *
 * The archives are committed: the tests and the end-to-end scenario read
 * them as an exporter would hand them over.
 */

const FIXED_MTIME = 1762603800; // 2025-11-08T12:10:00Z, so a rebuild does not churn the zip headers.

/**
 * @param array<string, string> $files path => bytes, in archive order
 * @param array<string, mixed> $manifest fields replacing the defaults
 * @param array<string, string> $wrongFingerprints path => fingerprint the manifest announces instead
 */
function writeArchive(string $target, array $files, array $manifest = [], array $wrongFingerprints = []): void
{
    $inventory = [];
    foreach ($files as $path => $bytes) {
        $inventory[] = [
            'path' => $path,
            'sha256' => $wrongFingerprints[$path] ?? hash('sha256', $bytes),
            'size' => strlen($bytes),
        ];
    }

    $manifestBytes = json_encode(array_replace([
        'format' => 'scoutmagic-member-emails',
        'format_version' => '1.0.0',
        'source' => ['installation_id' => 'exemple-ancien-site', 'name' => 'Ancien site d\'exemple'],
        'export_id' => 'exemple-adresses-2026-12-09',
        'exported_at' => '2026-12-09T14:30:00+01:00',
        'files' => $inventory,
    ], $manifest), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    @unlink($target);
    $zip = new ZipArchive();
    if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        fwrite(STDERR, "Cannot write {$target}\n");
        exit(1);
    }
    $zip->addFromString('manifest.json', $manifestBytes);
    $zip->setMtimeName('manifest.json', FIXED_MTIME);
    foreach ($files as $path => $bytes) {
        $zip->addFromString($path, $bytes);
        $zip->setMtimeName($path, FIXED_MTIME);
    }
    $zip->close();
}

/**
 * @param list<array<string, mixed>|string> $lines objects, or a raw line
 */
function jsonLines(array $lines): string
{
    return implode('', array_map(
        static fn (array|string $line): string => (is_string($line)
            ? $line
            : json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n",
        $lines
    ));
}

$here = __DIR__;

writeArchive("{$here}/exemple.zip", [
    'emails.jsonl' => jsonLines([
        ['desk_id' => 'E2E-ADMIN', 'email' => 'parent2.exemple@example.org', 'added_at' => '2023-09-14T20:15:00+02:00'],
        ['desk_id' => 'E2E-ADMIN', 'email' => 'grand-parent.exemple@example.org', 'added_at' => '2024-01-03T09:00:00+01:00'],
        ['desk_id' => 'E2E-MEMBER', 'email' => 'Famille.Essai@Example.org'],
    ]),
]);

// One reason per line.
writeArchive("{$here}/elements-invalides.zip", [
    'emails.jsonl' => jsonLines([
        ['desk_id' => 'INCONNU-0001', 'email' => 'inconnu.exemple@example.org'],
        '{"desk_id": "E2E-ADMIN", "email": ',
        ['desk_id' => 'E2E-ADMIN'],
        ['email' => 'sans-membre.exemple@example.org'],
        ['desk_id' => 4518, 'email' => 'numerique.exemple@example.org'],
        ['desk_id' => 'E2E-ADMIN', 'email' => 'pas-une-adresse'],
        ['desk_id' => 'E2E-ADMIN', 'email' => 'bonne.exemple@example.org'],
        ['desk_id' => 'E2E-ADMIN', 'email' => ' Bonne.Exemple@Example.org '],
        ['desk_id' => 'E2E-MEMBER', 'email' => 'autre.exemple@example.org', 'added_at' => 'hier'],
    ]),
]);

$valid = ['emails.jsonl' => jsonLines([['desk_id' => 'E2E-ADMIN', 'email' => 'parent2.exemple@example.org']])];
writeArchive("{$here}/invalide-empreinte.zip", $valid, [], ['emails.jsonl' => hash('sha256', 'something else')]);
writeArchive("{$here}/invalide-version.zip", $valid, ['format_version' => '2.0.0']);
writeArchive("{$here}/invalide-extension.zip", $valid + ['adresses.csv' => "desk_id;email\n"]);

echo "Archives written in {$here}\n";
