<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Privacy;

use Modules\LlmConnector\Privacy\LlmConnectorProcessingDeclarations;
use PHPUnit\Framework\TestCase;

/**
 * The AI connector declares the transfer it makes and holds nobody (D4 of
 * chantier #1672): declarations, and deliberately no data provider.
 */
final class LlmConnectorDeclarationsTest extends TestCase
{
    public function testItDeclaresTheTransferToTheProviderAndHasNoDataProvider(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/llm_connector/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $declarations = new LlmConnectorProcessingDeclarations();

        $this->assertSame(['declarations' => LlmConnectorProcessingDeclarations::class], $manifest['privacy']);
        $this->assertSame('llm_connector', $declarations->moduleId());
        $processings = $declarations->processingDeclarations();
        $this->assertCount(1, $processings);
        $this->assertStringContainsString('intelligence artificielle', implode(' ', $processings[0]->recipients));
        $this->assertFalse($processings[0]->retention->enforced, 'Nothing here applies the provider\'s retention.');
    }
}
