<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Service;

use Core\Security\HtmlSanitizer;
use Core\Template\TokenEngine;
use Core\Template\TokenSyntax;

/**
 * Substitutes a mail-merge row's values into an email's subject/body.
 * Tokens are {{Colonne}} — the exact column header, matched
 * case-insensitively with surrounding whitespace tolerated.
 *
 * In the HTML body every substituted value is ALWAYS escaped: the values
 * come from a chief-uploaded Excel file, i.e. arbitrary input — without
 * escaping, a cell containing markup would be injected verbatim into the
 * email HTML that HtmlSanitizer already cleaned at save time. A token
 * naming no column is left untouched (visible in the test preview,
 * flagged by findUnknownTokens(), never silently swallowed).
 *
 * **Sections — {{#Colonne}} … {{/Colonne}} — keep the enclosed markup
 * only for the rows whose value for that column is filled.** They exist
 * because a personalised body is not always the same LENGTH for
 * everybody: a line of the file may fill an optional paragraph — a
 * second contact person, a remaining balance — that another line leaves
 * empty, and the line that leaves it empty must not receive it blank.
 * Escaping makes the
 * obvious alternative impossible on purpose — a whole block cannot be
 * passed in as one HTML value — so the variable part has to be
 * expressible in the template itself.
 *
 * Sections are resolved BEFORE any substitution, are not nested (an
 * inner one is left as text rather than half-understood), and a section
 * naming no column is left untouched exactly like an unknown token: the
 * preview shows it and findUnknownTokens() reports it, rather than the
 * block disappearing without a word.
 *
 * **In the HTML body a NAME is HTML-encoded** (issue #2189): the editor
 * stores the column « Montant & frais » as `{{Montant &amp; frais}}`, so a
 * name read from HTML is entity-decoded before it is looked up — never in
 * a plain-text context such as the subject, where `&amp;` is what somebody
 * typed. Only the lookup is decoded: values stay escaped, and an unknown
 * token stays as stored.
 *
 * **The merged body is sanitized AGAIN, once the row is merged** (issue
 * #1929). The save-time pass cleaned a body that still held its sections,
 * and resolving a section is a cut between two positions of the HTML
 * STRING: a marker placed inside an attribute — `<a title="{{#c}}">` …
 * `{{/c}}"` — removed one quote out of two and turned what the sanitizer
 * had read as inert text into live markup, shown unescaped on the family's
 * page, in the editor's preview and in the e-mail itself. A cut made on a
 * string can produce anything, so the only text that is ever trusted is the
 * one the sanitizer has read AFTER the cut: renderHtml() ends with it,
 * which also checks the scheme of a value substituted into a link
 * (`javascript:` in a cell) that the save-time pass could not know.
 *
 * **The token machinery itself is Core\Template\TokenEngine** — the
 * pattern, the percent-encoded rescue, the unknown-token report and the
 * escaping at substitution, all of it shared with the rental module's
 * document keywords, which had grown its own copy of the same four rules.
 * What stays here is what is only true of a publipostage: the catalogue is
 * a spreadsheet's column headers, and the sections below.
 */
class MergeRenderer
{
    private readonly TokenEngine $engine;

    private readonly HtmlSanitizer $sanitizer;

    public function __construct(?HtmlSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new HtmlSanitizer();
        // Free text: a token names a column header — « Prénom 1 »,
        // « Référence du billet » — with spaces and accents, chosen by
        // whoever built the file.
        $this->engine = new TokenEngine(TokenSyntax::freeText());
    }

    /**
     * Whether this template personalises anything at all.
     *
     * A publipostage's subject very often carries no variable — the
     * variables live in the body — and then every recipient's subject is
     * the same string. Callers that must not handle per-recipient values
     * (Task\SendBatchHandler's notification, whose store outlives the
     * merge retention) use this to tell the two cases apart instead of
     * assuming a merge always personalises.
     */
    public function containsToken(string $template): bool
    {
        return $this->engine->containsToken($template);
    }

    /**
     * @param array<array-key, string> $data {header: value}; PHP casts numeric headers to integer keys
     */
    public function renderHtml(string $template, array $data): string
    {
        // Last, and on the final text: see the class docblock (issue #1929).
        return $this->sanitizer->sanitize(
            $this->render($this->resolveSections($template, $data, true), $data, true)
        );
    }

    /**
     * Plain-text context (the subject) — no HTML escaping, the value is
     * used verbatim as text.
     *
     * @param array<array-key, string> $data
     */
    public function renderText(string $template, array $data): string
    {
        return $this->render($this->resolveSections($template, $data, false), $data, false);
    }

    /**
     * Keeps each section's body when its column has a value for this row,
     * drops it when the column is present and empty, and leaves the whole
     * thing alone when the column does not exist at all.
     *
     * One pass, deliberately: a second pass over the result would loop
     * for ever on an untouched unknown section, and nesting is out of
     * scope (see the class docblock).
     *
     * @param array<array-key, string> $data
     */
    private function resolveSections(string $template, array $data, bool $isHtml): string
    {
        $byLower = [];
        foreach ($data as $column => $value) {
            $byLower[self::key((string) $column)] = $value;
        }

        [$markers, $closingIndexes] = $this->sectionMarkers($template, $isHtml);
        $closingPositions = [];
        $cursor = 0;
        $rendered = '';
        $count = count($markers);
        for ($index = 0; $index < $count; $index++) {
            $opening = $markers[$index];
            if (!$opening['opening']) {
                continue;
            }
            $name = $opening['name'];
            $closings = $closingIndexes[$name] ?? [];
            $position = $closingPositions[$name] ?? 0;
            while (isset($closings[$position]) && $closings[$position] <= $index) {
                $position++;
            }
            $closingPositions[$name] = $position;
            $closingIndex = $closings[$position] ?? null;
            if ($closingIndex === null) {
                // Leave a stray opener visible, then try the next opener.
                continue;
            }
            $closingPositions[$name] = $position + 1;
            $closing = $markers[$closingIndex];
            $bodyStart = $opening['start'] + $opening['length'];
            $end = $closing['start'] + $closing['length'];
            $rendered .= substr($template, $cursor, $opening['start'] - $cursor);
            $rendered .= $this->resolveSection(
                substr($template, $opening['start'], $end - $opening['start']),
                substr($template, $bodyStart, $closing['start'] - $bodyStart),
                $name,
                $byLower
            );
            $cursor = $end;
            // The outer section owns its whole body: never resolve inner
            // section markers in a second pass through the same block.
            $index = $closingIndex;
        }

        return $rendered . substr($template, $cursor);
    }

    /**
     * Names are decoded only as lookup keys; output always uses stored bytes.
     * Indexing closing markers avoids repeatedly scanning an unmatched tail.
     *
     * @return array{
     *   list<array{name: string, opening: bool, start: int, length: int}>,
     *   array<array-key, list<int>>
     * }
     */
    private function sectionMarkers(string $template, bool $isHtml): array
    {
        $markers = [];
        $closings = [];
        foreach ($this->engine->tokens($template) as $token) {
            $rawName = trim($token['name']);
            $marker = substr($rawName, 0, 1);
            if ($marker !== '#' && $marker !== '/') {
                continue;
            }
            // A no-break space pairs with a plain one, as it matches its column.
            $name = trim(str_replace("\u{00A0}", ' ', self::storedName(substr($rawName, 1), $isHtml)));
            if (str_contains($name, '#') || str_contains($name, '/')) {
                continue;
            }
            $opening = $marker === '#';
            $index = count($markers);
            $markers[] = [
                'name' => $name,
                'opening' => $opening,
                'start' => $token['start'],
                'length' => $token['length'],
            ];
            if (!$opening) {
                $closings[$name][] = $index;
            }
        }

        return [$markers, $closings];
    }

    /** @param array<array-key, string> $byLower */
    private function resolveSection(string $section, string $body, string $name, array $byLower): string
    {
        $key = self::key($name);
        if (!array_key_exists($key, $byLower)) {
            return $section;
        }

        return trim($byLower[$key]) !== '' ? $body : '';
    }

    /**
     * Tokens present in $template that match none of $columns — surfaced
     * as a warning in the compose dialog's test preview (a typo in a
     * variable name would otherwise reach every recipient as literal
     * "{{Prénon}}" text).
     *
     * @param string[] $columns
     * @param bool $isHtml whether $template is the HTML body: names are then
     *                     reported as the author typed them, decoded
     * @return string[]
     */
    public function findUnknownTokens(string $template, array $columns, bool $isHtml = false): array
    {
        $known = [];
        foreach ($columns as $column) {
            $known[self::key($column)] = true;
        }

        return $this->engine->unknownTokens(
            $template,
            static fn(string $name): bool => isset($known[self::key($name)]),
            // A section marker names its column with a leading # or /: the
            // column is what a typo is about, so that is what gets
            // reported.
            static fn(string $name): string => ltrim(self::storedName($name, $isHtml), '#/ ')
        );
    }

    /**
     * Column names whose value is empty for this row and which the
     * template actually uses — the test preview's "3 lignes sans valeur
     * pour Montant" style warning is built from this.
     *
     * @param array<array-key, string> $data
     * @return string[]
     */
    public function findMissingValues(string $template, array $data, bool $isHtml = false): array
    {
        // A column used only to open a section is EXPECTED to be empty
        // for some rows — that is what the section is for — so the
        // sections are resolved first and only what survives is checked.
        $template = $this->resolveSections($template, $data, $isHtml);

        $byLower = [];
        foreach ($data as $column => $value) {
            $byLower[self::key((string) $column)] = ['name' => (string) $column, 'value' => $value];
        }

        $missing = [];
        foreach ($this->engine->rawTokenNames($template) as $name) {
            $entry = $byLower[self::key(self::storedName($name, $isHtml))] ?? null;
            if ($entry !== null && trim($entry['value']) === '') {
                $missing[$entry['name']] = true;
            }
        }

        return array_map('strval', array_keys($missing));
    }

    /**
     * @param array<array-key, string> $data
     */
    private function render(string $template, array $data, bool $escapeHtml): string
    {
        $byLower = [];
        foreach ($data as $column => $value) {
            $byLower[self::key((string) $column)] = $value;
        }

        return $this->engine->substitute(
            $template,
            // Escaping the values and reading encoded names go together:
            // both are true of the HTML body and of nothing else.
            static function (string $name) use ($byLower, $escapeHtml): ?string {
                $key = self::key(self::storedName($name, $escapeHtml));

                return array_key_exists($key, $byLower) ? $byLower[$key] : null;
            },
            $escapeHtml
        );
    }

    /** The column name a token's stored spelling stands for. */
    private static function storedName(string $name, bool $isHtml): string
    {
        return trim($isHtml ? html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $name);
    }

    /**
     * What two spellings of one column name have in common. A no-break
     * space counts as a space: an editor writes one as soon as two spaces
     * follow each other.
     */
    private static function key(string $name): string
    {
        return mb_strtolower(trim(str_replace("\u{00A0}", ' ', $name)));
    }
}
