<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The module RGPD contract (Core\Privacy, chantier #1672 IT-02) is kept in
 * the direction it was designed:
 *
 * - a module never builds the person an erasure is about (`PrivacySubject`)
 *   nor approves an erasure (`ErasurePlan`) — the core resolves identities
 *   and decides what is executed, so a module cannot widen either;
 * - a module never reaches another module's provider, nor the orchestrator:
 *   a person's data is handed to the core's pages and tasks, and to nobody
 *   else;
 * - in the core, the providers are instantiated by the registry alone, and
 *   the orchestrator is built by the TaskContext alone — the one object both
 *   composition roots share, so no root can grow a provider list of its own.
 */
final class PrivacyContractIsKeptTest extends TestCase
{
    /** The floor: an empty verdict over no files would mean nothing. */
    private const AT_LEAST_THIS_MANY_MODULE_FILES_ARE_READ = 300;

    private const FORBIDDEN_IN_MODULES = [
        '/new\s+\\\\?(Core\\\\Privacy\\\\)?PrivacySubject\s*\(/' => 'builds a PrivacySubject; the core resolves who a person is',
        '/\bErasurePlan\b/' => 'handles an ErasurePlan beyond its erase() signature; only the core approves an erasure',
        '/\bPrivacyProviderRegistry\b/' => 'reaches the provider registry; providers are the core\'s to call',
        '/\bPrivacyOrchestrator\b|->privacy\(\)/' => 'reaches the RGPD orchestrator; only the core\'s pages and tasks do',
        '/\bPrivacySubjectResolver\b|\bPrivacySubjectRepository\b/' => 'resolves an identity itself',
    ];

    public function testNoModuleBuildsASubjectApprovesAnErasureOrCallsAnotherProvider(): void
    {
        $offenders = [];
        $read = 0;
        foreach (self::sources('modules') as $path => $source) {
            ++$read;
            $code = self::withoutErasePlanSignature(self::withoutComments($source));
            foreach (self::FORBIDDEN_IN_MODULES as $pattern => $why) {
                if (preg_match($pattern, $code) === 1) {
                    $offenders[] = "{$path} {$why}";
                }
            }
        }

        $this->assertGreaterThanOrEqual(
            self::AT_LEAST_THIS_MANY_MODULE_FILES_ARE_READ,
            $read,
            'the scan found almost no module sources, so its empty verdict means nothing'
        );
        $this->assertSame([], $offenders, "the RGPD contract is bypassed:\n  " . implode("\n  ", $offenders) . "\n");
    }

    public function testOnlyTheRegistryBuildsProvidersAndOnlyTheTaskContextBuildsTheOrchestrator(): void
    {
        $allowed = [
            '/\bnew\s+PrivacyProviderRegistry\s*\(|\bnew\s+\\\\Core\\\\Privacy\\\\PrivacyProviderRegistry\s*\(/'
                => ['core/Scheduler/TaskContext.php'],
            '/\bnew\s+PrivacyOrchestrator\s*\(|\bnew\s+\\\\Core\\\\Privacy\\\\PrivacyOrchestrator\s*\(/'
                => ['core/Scheduler/TaskContext.php'],
            '/CorePersonalDataProvider::fromContext\(|new\s+CoreProcessingDeclarations\s*\(/'
                => ['core/Privacy/PrivacyProviderRegistry.php'],
        ];
        $offenders = [];
        foreach ([...self::sources('core'), ...self::sources('public')] as $path => $source) {
            $code = self::withoutComments($source);
            foreach ($allowed as $pattern => $places) {
                if (preg_match($pattern, $code) === 1 && !in_array($path, $places, true)) {
                    $offenders[] = $path;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "RGPD providers wired outside the registry and the TaskContext:\n  " . implode("\n  ", $offenders) . "\n"
        );
    }

    public function testTheModuleScanSeesCodeAndNotProseNorTheSignatureEveryProviderMustWrite(): void
    {
        $signature = '<?php public function erase(PrivacySubject $subject, ErasurePlan $plan, '
            . 'ErasureContext $context): ErasureResult { return $plan->covers("a"); }';
        $renamed = '<?php public function erase(PrivacySubject $subject, \\Core\\Privacy\\ErasurePlan $approvedPlan, '
            . 'ErasureContext $context): ErasureResult { return $this->covered($approvedPlan); }'
            . ' private function covered(ErasurePlan $approvedPlan): bool { return $approvedPlan->covers("a"); }';
        $built = '<?php public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): '
            . 'ErasureResult { $wider = new ErasurePlan("x", []); }';
        $prose = "<?php\n// Never call new PrivacySubject() here.\n\$y = 1;";
        $offence = '<?php $plan = ErasurePlan::approve("x", $preview);';

        $this->assertDoesNotMatchRegularExpression('/\bErasurePlan\b/', self::withoutErasePlanSignature($signature));
        $this->assertDoesNotMatchRegularExpression('/new\s+PrivacySubject/', self::withoutComments($prose));
        $this->assertMatchesRegularExpression('/\bErasurePlan\b/', self::withoutErasePlanSignature($offence));
        $this->assertDoesNotMatchRegularExpression(
            '/\bErasurePlan\b/',
            self::withoutErasePlanSignature($renamed),
            'The parameter may have any name, and a helper may take the plan it was handed.'
        );
        $this->assertMatchesRegularExpression('/\bErasurePlan\b/', self::withoutErasePlanSignature($built));
    }

    /**
     * The erase() signature and its `use` line name the class every
     * provider must type, and a helper may take the plan erase() was handed
     * as a typed parameter. So the type is removed from every function's
     * parameter list, whatever the parameter is called; anything else
     * naming the class — `new ErasurePlan`, `ErasurePlan::approve()` — is an
     * offence.
     */
    private static function withoutErasePlanSignature(string $code): string
    {
        $code = (string) preg_replace('/^use\s+Core\\\\Privacy\\\\ErasurePlan;\s*$/m', '', $code);

        return (string) preg_replace_callback(
            '/\bfunction\s+&?\w+\s*\((?:[^()]|\([^()]*\))*\)/',
            static fn(array $parameters): string => (string) preg_replace(
                '/\??\\\\?(?:Core\\\\Privacy\\\\)?\bErasurePlan(?=\s+\$\w+)/',
                '',
                $parameters[0]
            ),
            $code
        );
    }

    /**
     * @return array<string, string> relative path => source
     */
    private static function sources(string $directory): array
    {
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
        );
        $sources = [];
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if ($source !== false) {
                $sources[str_replace($root . '/', '', $file->getPathname())] = $source;
            }
        }

        return $sources;
    }

    private static function withoutComments(string $source): string
    {
        $kept = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kept .= is_array($token) ? $token[1] : $token;
        }

        return $kept;
    }
}
