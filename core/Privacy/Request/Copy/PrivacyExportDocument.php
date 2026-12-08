<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * The two texts of the archive of a copy (chantier RGPD, IT-11, « un
 * document lisible, les données structurées (CSV ou JSON) et les pièces »):
 *
 * - {@see html()} — the readable document, one self-contained HTML page a
 *   family opens in any browser: no script, no link out, no image fetched,
 *   every value escaped;
 * - {@see json()} — the same content as structured data, for portability
 *   (article 20). One source for both, the {@see ReviewedCopy}, so the
 *   readable copy and the portable one cannot say different things.
 *
 * The attachments are named by their place in the archive
 * (`pieces/001.pdf`), never by anything a person typed.
 */
final class PrivacyExportDocument
{
    /**
     * @param array{
     *     unit: string,
     *     subject: string,
     *     received_on: \DateTimeImmutable,
     *     prepared_at: \DateTimeImmutable
     * } $meta
     * @param list<list<string|null>> $entries per module of the copy, per
     *        file: its name in the archive, or null when it could not be read
     */
    public static function html(ReviewedCopy $copy, array $meta, array $entries): string
    {
        $e = static fn(?string $value): string => htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $body = '<h1>Copie de vos données personnelles</h1>';
        $body .= '<p><strong>' . $e($meta['unit']) . '</strong></p>';
        $body .= '<dl><dt>Personne concernée</dt><dd>' . $e($meta['subject']) . '</dd>'
            . '<dt>Demande reçue le</dt><dd>' . $e($meta['received_on']->format('d/m/Y')) . '</dd>'
            . '<dt>Copie préparée le</dt><dd>' . $e($meta['prepared_at']->format('d/m/Y')) . '</dd></dl>';
        $body .= '<p>Ce document reprend les données personnelles que le site de l\'unité détient à votre sujet, '
            . 'rubrique par rubrique. Le fichier <code>' . $e(PrivacyExportArchive::DATA) . '</code> contient les '
            . 'mêmes données dans un format réutilisable, et le dossier <code>pieces</code> les fichiers qui vous '
            . 'concernent.</p>';
        if ($copy->altered) {
            $body .= '<p class="note">Des informations qui concernent d\'autres personnes ont été retirées de cette '
                . 'copie, ou masquées et remplacées par « ' . $e(PrivacyExportReview::MASK) . ' », pour protéger '
                . 'leurs droits (article 15.4 du RGPD).</p>';
        }
        if ($copy->unanswered !== []) {
            $body .= '<p class="note">Une partie du site n\'a pas pu répondre lors de la préparation de cette copie : '
                . $e(implode(', ', $copy->unanswered)) . '. L\'unité vous transmettra ces données séparément.</p>';
        }
        if ($copy->modules === []) {
            $body .= '<p>Le site ne détient aucune autre donnée à votre sujet.</p>';
        }

        foreach ($copy->modules as $m => $module) {
            $body .= '<section><h2>' . $e($module['module']) . '</h2>';
            foreach ($module['blocks'] as $block) {
                $body .= '<h3>' . $e($block['title']) . '</h3>';
                if ($block['note'] !== null && trim($block['note']) !== '') {
                    $body .= '<p class="note">' . $e($block['note']) . '</p>';
                }
                foreach ($block['records'] as $record) {
                    $body .= '<table>';
                    foreach ($record as $label => $value) {
                        $body .= '<tr><th>' . $e($label) . '</th><td>'
                            . ($value === null || $value === '' ? '—' : nl2br($e($value))) . '</td></tr>';
                    }
                    $body .= '</table>';
                }
            }
            if ($module['files'] !== []) {
                $body .= '<h3>Fichiers</h3><ul>';
                foreach ($module['files'] as $f => $file) {
                    $entry = $entries[$m][$f] ?? null;
                    $body .= '<li>' . $e($file['label']) . ' : '
                        . ($entry === null
                            ? 'ce fichier n\'a pas pu être lu sur le serveur ; l\'unité vous le transmettra séparément.'
                            : '<code>' . $e($entry) . '</code>')
                        . '</li>';
                }
                $body .= '</ul>';
            }
            $body .= '</section>';
        }

        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Copie de vos données personnelles</title><style>'
            . 'body{font-family:sans-serif;max-width:52rem;margin:2rem auto;padding:0 1rem;color:#222;line-height:1.45}'
            . 'h2{border-bottom:2px solid #ccc;padding-bottom:.2rem;margin-top:2.5rem}'
            . 'table{border-collapse:collapse;width:100%;margin:.6rem 0 1rem}'
            . 'th,td{border:1px solid #ddd;padding:.3rem .5rem;text-align:left;vertical-align:top}'
            . 'th{width:35%;background:#f5f5f5;font-weight:normal}.note{color:#555;font-style:italic}'
            . 'dt{font-weight:bold}dd{margin:0 0 .4rem}'
            . '</style></head><body>' . $body . '</body></html>';
    }

    /**
     * @param array{
     *     unit: string,
     *     subject: string,
     *     received_on: \DateTimeImmutable,
     *     prepared_at: \DateTimeImmutable
     * } $meta
     * @param list<list<string|null>> $entries as for {@see html()}
     */
    public static function json(ReviewedCopy $copy, array $meta, array $entries): string
    {
        $modules = [];
        foreach ($copy->modules as $m => $module) {
            $blocks = [];
            foreach ($module['blocks'] as $block) {
                $blocks[] = [
                    'titre' => $block['title'],
                    'note' => $block['note'],
                    'enregistrements' => $block['records'],
                ];
            }
            $files = [];
            foreach ($module['files'] as $f => $file) {
                $files[] = ['libelle' => $file['label'], 'fichier' => $entries[$m][$f] ?? null];
            }
            $modules[] = ['module' => $module['module'], 'rubriques' => $blocks, 'fichiers' => $files];
        }

        return json_encode([
            'document' => 'Copie de vos données personnelles',
            'unite' => $meta['unit'],
            'personne_concernee' => $meta['subject'],
            'demande_recue_le' => $meta['received_on']->format('Y-m-d'),
            'copie_preparee_le' => $meta['prepared_at']->format('Y-m-d'),
            'informations_retirees_ou_masquees' => $copy->altered,
            'parties_sans_reponse' => $copy->unanswered,
            'modules' => $modules,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
