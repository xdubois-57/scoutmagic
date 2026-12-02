<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\RootHtaccessUpgrader;
use PHPUnit\Framework\TestCase;

if (!defined('BOOTSTRAP_TEST')) {
    define('BOOTSTRAP_TEST', true);
}
require_once dirname(__DIR__, 3) . '/bootstrap/bootstrap.php';

/**
 * The root `.htaccess` of a layout-B installation, brought up to the rules
 * that refuse the project's own files (issue #1271). It is written once, at
 * install, so the update has to do it — and must never guess: a file that
 * is not what the installer wrote is left exactly as it is.
 */
final class RootHtaccessUpgraderTest extends TestCase
{
    private const HOST_LINES = "AddHandler application/x-httpd-php84 .php\nSetEnv PHP_VER 8.4\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/root_htaccess_upgrader_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0755, true);
        file_put_contents($this->root . '/index.php', "<?php // stub\n");
        file_put_contents($this->root . '/public/index.php', "<?php // front controller\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (is_file($entry)) {
                @unlink($entry);
            }
        }
        @unlink($this->root . '/public/index.php');
        @rmdir($this->root . '/public');
        @rmdir($this->root);
    }

    private function previousFile(string $extra = ''): string
    {
        return "RewriteEngine On\n" . self::HOST_LINES . "DirectoryIndex index.php\n\n"
            . RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE . "\n\n# Deny dotfiles\nRewriteRule (^|/)\\. - [F,L]\n"
            . $extra;
    }

    public function testAnOldFileGetsTheNewRulesAndKeepsEverythingTheHostPutThere(): void
    {
        file_put_contents($this->root . '/.htaccess', $this->previousFile("Header set X-Test 1\n"));

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));

        $after = (string) file_get_contents($this->root . '/.htaccess');
        $this->assertStringContainsString(self::HOST_LINES, $after, 'a line of the host was lost');
        $this->assertStringContainsString("Header set X-Test 1\n", $after);
        $this->assertStringContainsString(RootHtaccessUpgrader::DIRECTORY_RULE, $after);
        $this->assertStringNotContainsString(RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE, $after);
        $this->assertStringContainsString('RewriteRule ^(VERSION|LICENSE|NOTICE|', $after);
        $this->assertStringContainsString("# Deny dotfiles\n", $after, 'what follows the rule moved');
    }

    public function testItIsDoneOnceAndOnlyOnce(): void
    {
        file_put_contents($this->root . '/.htaccess', $this->previousFile());

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));
        $once = (string) file_get_contents($this->root . '/.htaccess');

        $this->assertSame(RootHtaccessUpgrader::CURRENT, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($once, (string) file_get_contents($this->root . '/.htaccess'));
        $this->assertSame(1, substr_count($once, 'RewriteRule ^(VERSION|'));
    }

    /** A rule that is only a comment refuses nothing: not found as current, not replaced as previous. */
    public function testACommentedRuleIsNeitherTakenForTheRuleNorReplacedInsteadOfIt(): void
    {
        $commentedCurrent = $this->previousFile("# " . RootHtaccessUpgrader::DIRECTORY_RULE . "\n");
        file_put_contents($this->root . '/.htaccess', $commentedCurrent);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));
        $after = (string) file_get_contents($this->root . '/.htaccess');
        $this->assertStringContainsString("\n" . RootHtaccessUpgrader::DIRECTORY_RULE . "\n", $after);
        $this->assertStringContainsString(
            '# ' . RootHtaccessUpgrader::DIRECTORY_RULE . "\n",
            $after,
            'the comment stays'
        );
        $this->assertStringNotContainsString("\n" . RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE . "\n", $after);

        // Only a COMMENTED previous rule: there is no active rule to replace.
        $onlyCommented = "RewriteEngine On\n# " . RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE . "\n";
        file_put_contents($this->root . '/.htaccess', $onlyCommented);
        $this->assertSame(RootHtaccessUpgrader::UNRECOGNISED, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($onlyCommented, (string) file_get_contents($this->root . '/.htaccess'));
    }

    /**
     * The directory rule alone — what an administrator who followed half of the
     * guide, or an earlier partial upgrade, leaves — is not « current »: the
     * root files are still served. The missing rules are added; a file with
     * only some of them is not guessed at.
     */
    public function testTheDirectoryRuleWithoutTheRootFileRulesGetsThem(): void
    {
        $half = "RewriteEngine On\n" . RootHtaccessUpgrader::DIRECTORY_RULE . "\n# Deny dotfiles\n";
        file_put_contents($this->root . '/.htaccess', $half);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));
        $after = (string) file_get_contents($this->root . '/.htaccess');
        $this->assertStringContainsString('RewriteRule ^(VERSION|LICENSE|NOTICE|', $after);
        $this->assertSame(1, substr_count($after, RootHtaccessUpgrader::DIRECTORY_RULE));
        $this->assertSame(RootHtaccessUpgrader::CURRENT, RootHtaccessUpgrader::upgrade($this->root));

        $partial = "RewriteEngine On\n" . RootHtaccessUpgrader::DIRECTORY_RULE . "\n"
            . "RewriteRule ^(VERSION|LICENSE|NOTICE|composer\\.(json|lock)|package(-lock)?\\.json)$ - [F,L]\n";
        file_put_contents($this->root . '/.htaccess', $partial);
        $this->assertSame(RootHtaccessUpgrader::UNRECOGNISED, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($partial, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testAFileOfANewInstallationIsLeftAlone(): void
    {
        $fresh = \bootstrapHtaccessContent();
        file_put_contents($this->root . '/.htaccess', $fresh);

        $this->assertSame(RootHtaccessUpgrader::CURRENT, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($fresh, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testAFileWhereTheRuleIsNotFoundAsWrittenIsNeverGuessedAt(): void
    {
        $edited = "RewriteEngine On\nRewriteRule ^(storage|core|vendor)(/|$) - [F,L]\n";
        file_put_contents($this->root . '/.htaccess', $edited);

        $this->assertSame(RootHtaccessUpgrader::UNRECOGNISED, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($edited, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testARuleFoundTwiceIsNotGuessedAtEither(): void
    {
        $twice = $this->previousFile(RootHtaccessUpgrader::PREVIOUS_DIRECTORY_RULE . "\n");
        file_put_contents($this->root . '/.htaccess', $twice);

        $this->assertSame(RootHtaccessUpgrader::UNRECOGNISED, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($twice, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testLayoutAAndASiteWithoutAHtaccessAreLeftAlone(): void
    {
        // No root `.htaccess` at all (a host that ignores them, or one removed on purpose).
        $this->assertSame(RootHtaccessUpgrader::ABSENT, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertFileDoesNotExist($this->root . '/.htaccess');

        // Layout A: the installation is beside the document root, no stub in it.
        unlink($this->root . '/index.php');
        file_put_contents($this->root . '/.htaccess', $this->previousFile());
        $this->assertSame(RootHtaccessUpgrader::NOT_APPLICABLE, RootHtaccessUpgrader::upgrade($this->root));
        $this->assertSame($this->previousFile(), (string) file_get_contents($this->root . '/.htaccess'));
    }

    /** A suite run as root cannot make a write fail by permissions; the write is a seam. */
    public function testAWriteThatFailsLeavesTheFileAsItWasAndSaysSo(): void
    {
        $failing = new class extends RootHtaccessUpgrader {
            protected static function replace(string $path, string $content): bool
            {
                return false;
            }
        };
        $before = $this->previousFile();
        file_put_contents($this->root . '/.htaccess', $before);

        $this->assertSame(RootHtaccessUpgrader::UNWRITABLE, $failing::upgrade($this->root));
        $this->assertSame($before, (string) file_get_contents($this->root . '/.htaccess'));
    }

    public function testTheModeOfTheFileIsKeptAndNoTemporaryFileIsLeft(): void
    {
        file_put_contents($this->root . '/.htaccess', $this->previousFile());
        chmod($this->root . '/.htaccess', 0640);

        $this->assertSame(RootHtaccessUpgrader::UPGRADED, RootHtaccessUpgrader::upgrade($this->root));

        $this->assertSame(0640, fileperms($this->root . '/.htaccess') & 0777);
        $this->assertSame([], glob($this->root . '/.htaccess.tmp-*') ?: []);
    }

    public function testADirectoryWhereTheFileShouldBeIsReportedNotThrown(): void
    {
        mkdir($this->root . '/.htaccess');

        try {
            $this->assertSame(RootHtaccessUpgrader::ABSENT, RootHtaccessUpgrader::upgrade($this->root));
        } finally {
            rmdir($this->root . '/.htaccess');
        }
    }
}
