<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * A page's schema.org description, as the JSON-LD block `base.html.twig`
 * prints (#2191, lot D).
 *
 * A provider gives an object without `@context`, with its addresses as
 * paths of this site — never an absolute address, the rule of
 * Core\Seo\SeoPage — and this turns them into `base_url`'s: `url`, `logo`,
 * `image` and `@id`. A field that is null, empty or an empty list is left
 * out, so an unknown fact is absent rather than blank.
 *
 * **The output goes into a `<script>` element unescaped**, so every
 * character that could close it or open markup is escaped by the encoder
 * (`<`, `>`, `&`, quotes): no text a member typed — an article's title —
 * can end the block early, whatever it contains.
 */
final class StructuredData
{
    private const ADDRESS_FIELDS = ['url', 'logo', 'image', '@id'];

    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** @param array<string, mixed> $data */
    public static function toJson(array $data, string $origin): string
    {
        return json_encode(
            ['@context' => 'https://schema.org'] + self::clean($data, $origin),
            self::FLAGS
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function clean(array $data, string $origin): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = self::clean($value, $origin);
            } elseif (is_string($value)) {
                $value = trim($value);
                if (in_array($key, self::ADDRESS_FIELDS, true) && str_starts_with($value, '/')) {
                    $value = $origin . $value;
                }
            }
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $clean[$key] = $value;
        }

        return array_is_list($data) ? array_values($clean) : $clean;
    }
}
