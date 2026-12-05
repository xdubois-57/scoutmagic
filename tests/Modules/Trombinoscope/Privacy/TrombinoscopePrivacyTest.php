<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Trombinoscope\Privacy;

use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Trombinoscope\Privacy\TrombinoscopePersonalDataProvider;
use Modules\Trombinoscope\Privacy\TrombinoscopeProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The staff wall's answer to the RGPD contract (chantier #1672, IT-03): it
 * keeps no row of a person, but its printable sheets sit on disk for up to
 * seven days, with names and portraits. Erasing a member empties them.
 */
#[Group('database')]
final class TrombinoscopePrivacyTest extends ModulePrivacyTestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/trombi-privacy-' . bin2hex(random_bytes(4));
        mkdir($this->storage . '/temp/trombinoscope', 0700, true);
        $this->context = new TaskContext(
            $this->context->connection,
            $this->context->encryption,
            $this->context->mailService,
            $this->context->journal,
            $this->context->settings,
            $this->context->userAccounts,
            $this->storage
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storage . '/temp/trombinoscope/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->storage . '/temp/trombinoscope');
        rmdir($this->storage . '/temp');
        rmdir($this->storage);
        parent::tearDown();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'trombinoscope',
            new TrombinoscopeProcessingDeclarations(),
            new TrombinoscopePersonalDataProvider($this->context)
        );
    }

    public function testNothingIsCopiedOutAndNothingIsTouchedForAPersonWhoIsNoMember(): void
    {
        file_put_contents($this->storage . '/temp/trombinoscope/1-abc.pdf', '%PDF');
        $provider = new TrombinoscopePersonalDataProvider($this->context);

        $this->assertSame([], $provider->export(new PrivacySubject([$this->member('D1')]))->blocks);
        $this->assertTrue($provider->erasurePreview(new PrivacySubject([], [], ['x@example.org']), self::erasureContext())->isNothing());
    }

    public function testErasingAMemberHandsEveryCachedSheetOverForDeletion(): void
    {
        file_put_contents($this->storage . '/temp/trombinoscope/1-abc.pdf', '%PDF');
        file_put_contents($this->storage . '/temp/trombinoscope/2-def.pdf', '%PDF');
        file_put_contents($this->storage . '/temp/trombinoscope/notes.txt', 'not a sheet');
        $subject = new PrivacySubject([$this->member('D1')]);
        $provider = new TrombinoscopePersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'printable_sheets'));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(
            ['temp/trombinoscope/1-abc.pdf', 'temp/trombinoscope/2-def.pdf'],
            array_map(static fn($file): string => $file->relativePath, $result->filesToDelete)
        );
    }
}
