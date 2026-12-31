<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/**
 * Writes the example archives of the `scoutmagic-payment-campaigns` format
 * (docs/formats/data-migration/payment-campaigns.md) next to this script:
 *
 * - `exemple.zip` — the valid example. Two open campaigns and three lines
 *   for the two members every end-to-end instance has (`E2E-ADMIN` and
 *   `E2E-MEMBER`, seeded by scripts/e2e-support.php), one of them let off.
 *   The site needs an account with the IBAN below and the 2026-2027 year.
 * - `elements-invalides.zip` — a structurally valid archive whose lines
 *   each fall into one reason of the report that needs no particular state
 *   of the site, and one valid line to show the others do not stop it.
 * - `empreinte-fausse.zip`, `version-majeure-inconnue.zip`,
 *   `extension-refusee.zip`, `fichier-en-trop.zip` — archives refused as a
 *   whole before anything is written.
 *
 * The IBAN is the one banks print in their own documentation, the
 * communications are made up, and the desk ids are those of the end-to-end
 * fixtures: nobody real (D1).
 *
 *     php tests/fixtures/data-migration/scoutmagic-payment-campaigns/generate.php
 *
 * The archives are committed: the tests read them as an exporter would hand
 * them over.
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
        'format' => 'scoutmagic-payment-campaigns',
        'format_version' => '1.0.0',
        'source' => ['installation_id' => 'exemple-ancien-site', 'name' => 'Ancien site d\'exemple'],
        'export_id' => 'exemple-campagnes-2026-12-31',
        'exported_at' => '2026-12-31T09:00:00+01:00',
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

/**
 * @param array<string, mixed> $changed
 * @return array<string, mixed>
 */
function campaign(string $id, array $changed = []): array
{
    return array_replace([
        'id' => $id,
        'label' => 'Cotisations 2026-2027',
        'category' => 'Cotisations',
        'scout_year' => '2026-2027',
        'account_iban' => 'BE68 5390 0754 7034',
        'reconcile_from' => '2026-09-01',
    ], $changed);
}

/**
 * @param array<string, mixed> $changed
 * @return array<string, mixed>
 */
function row(string $id, string $communication, array $changed = []): array
{
    return array_replace([
        'id' => $id,
        'campaign_id' => '412',
        'desk_id' => 'E2E-MEMBER',
        'communication' => $communication,
        'amount_cents' => 4500,
    ], $changed);
}

$here = __DIR__;

$valid = [
    'campaigns.jsonl' => jsonLines([
        campaign('412', ['merge_columns' => ['Section', 'Fratrie']]),
        campaign('418', ['label' => 'Camp de Pâques', 'category' => 'Camps', 'reconcile_from' => '2026-11-15']),
    ]),
    'rows.jsonl' => jsonLines([
        // The same identifier as its campaign: they are two kinds of object.
        row('412', '+++412/0000/45144+++', [
            'desk_id' => 'E2E-ADMIN',
            'amount_cents' => 9000,
            'note' => 'Paie en deux fois',
            'merge_fields' => ['Section' => 'Louveteaux', 'Fratrie' => 'non'],
            'source_line' => 2,
        ]),
        row('8818', '412/0000/77375', [
            'merge_fields' => ['Section' => 'Éclaireurs', 'Fratrie' => 'oui'],
            'source_line' => 3,
        ]),
        row('8901', '418000045115', ['campaign_id' => '418', 'desk_id' => 'E2E-ADMIN', 'waived' => true]),
    ]),
];
writeArchive("{$here}/exemple.zip", $valid);

// One reason per line; campaign 412 and line 1 are valid.
writeArchive("{$here}/elements-invalides.zip", [
    'campaigns.jsonl' => jsonLines([
        campaign('412'),
        campaign('413', ['category' => 'Calendriers', 'account_iban' => 'BE71 0961 2345 6769']),
        campaign('414', ['category' => 'Camps']),
        campaign('415', ['category' => 'camps']),
        campaign('416', ['category' => 'Uniformes', 'reconcile_from' => '01/09/2026']),
        campaign('417', ['category' => 'Repas', 'label' => ' ']),
    ]),
    'rows.jsonl' => jsonLines([
        row('1', '+++412/0000/45144+++'),
        row('2', '+++412/0000/77375+++', ['campaign_id' => '413']),
        row('3', '+++412/0000/77375+++', ['desk_id' => 'INCONNU-0001']),
        row('4', '+++412/0000/45145+++'),
        row('5', '+++418/0000/45115+++'),
        row('6', '418/0000/45115'),
        row('7', '+++412/0000/99910+++', ['amount_cents' => 45.5]),
        row('8', '+++412/0001/00112+++', ['amount_cents' => 0]),
        row('9', '+++412/0002/00142+++', ['amount_cents' => 500001]),
        row('10', '+++412/0003/00172+++', ['waived' => 1]),
        '{"id": "11", "campaign_id": ',
        row('1', '+++412/0004/00105+++'),
    ]),
]);

writeArchive("{$here}/empreinte-fausse.zip", $valid, [], ['rows.jsonl' => hash('sha256', 'something else')]);
writeArchive("{$here}/version-majeure-inconnue.zip", $valid, ['format_version' => '2.0.0']);
writeArchive("{$here}/extension-refusee.zip", $valid + ['lignes.csv' => "desk_id;montant\n"]);
writeArchive("{$here}/fichier-en-trop.zip", $valid + ['categories.json' => "{}\n"]);

echo "Archives written in {$here}\n";
