<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\StructuredData;
use PHPUnit\Framework\TestCase;

/** The JSON-LD block of a page (#2191, lot D): valid, absolute, never blank, never markup. */
final class StructuredDataTest extends TestCase
{
    public function testAddressesBecomeBaseUrlsAndBlankFieldsAreLeftOut(): void
    {
        $json = StructuredData::toJson([
            '@type' => 'Organization',
            'name' => 'Unité Saint-Exemple',
            'url' => '/',
            'logo' => '/pwa/icon-512.png',
            'email' => '',
            'sameAs' => [],
            'image' => null,
        ], 'https://unite.example');

        $this->assertSame(
            [
                '@context' => 'https://schema.org',
                '@type' => 'Organization',
                'name' => 'Unité Saint-Exemple',
                'url' => 'https://unite.example/',
                'logo' => 'https://unite.example/pwa/icon-512.png',
            ],
            json_decode($json, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testATextFieldStartingWithASlashIsNotAnAddress(): void
    {
        $data = json_decode(
            StructuredData::toJson(
                ['headline' => '/news vue de près', 'nested' => ['url' => '/a']],
                'https://u.example'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame('/news vue de près', $data['headline']);
        $this->assertSame('https://u.example/a', $data['nested']['url']);
    }

    public function testNoTitleCanCloseTheScriptElement(): void
    {
        $headline = "</script><script>alert('x')</script> & \"<!--";

        $json = StructuredData::toJson(['@type' => 'Article', 'headline' => $headline], 'https://u.example');

        foreach (['<', '>', '&', "'"] as $raw) {
            $this->assertStringNotContainsString($raw, $json);
        }
        $this->assertSame($headline, json_decode($json, true, 512, JSON_THROW_ON_ERROR)['headline']);
    }
}
