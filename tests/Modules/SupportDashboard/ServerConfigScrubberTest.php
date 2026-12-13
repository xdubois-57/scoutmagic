<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Modules\SupportDashboard\Service\ServerConfigScrubber;
use Modules\SupportDashboard\Service\TriageExtractScrubber;
use PHPUnit\Framework\TestCase;

/**
 * Which values of a server configuration are masked, and which rule
 * is kept byte for byte (issue #1535).
 */
class ServerConfigScrubberTest extends TestCase
{
    private TriageExtractScrubber $tokens;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->tokens = new TriageExtractScrubber();
    }

    private function scrub(string $text): string
    {
        return ServerConfigScrubber::scrub($text, $this->tokens);
    }

    public function testTheValueOfSetEnvIsMaskedAndItsNameKept(): void
    {
        $this->assertSame("SetEnv API_KEY [retiré]\n", $this->scrub("SetEnv API_KEY s3cr3t-value with spaces\n"));
    }

    public function testTheAssignmentsOfConditionalEnvironmentDirectivesAreMasked(): void
    {
        $out = $this->scrub(
            "SetEnvIf Request_URI \"^/x\" TOKEN=abc other=\"d e\" flag\n"
            . "SetEnvIfNoCase User-Agent bot SECRET=zzz\n"
            . "BrowserMatch Firefox KEY=k1\n"
            . "BrowserMatchNoCase msie KEY=k2\n"
        );

        $this->assertSame(
            "SetEnvIf Request_URI \"^/x\" TOKEN=[retiré] other=[retiré] flag\n"
            . "SetEnvIfNoCase User-Agent bot SECRET=[retiré]\n"
            . "BrowserMatch Firefox KEY=[retiré]\n"
            . "BrowserMatchNoCase msie KEY=[retiré]\n",
            $out
        );
    }

    public function testARequestHeaderValueIsMaskedButAResponseHeaderIsNot(): void
    {
        $out = $this->scrub(
            "RequestHeader set Authorization \"Bearer abc\"\n"
            . "Header always set X-Frame-Options \"SAMEORIGIN\"\n"
            . "PassEnv HOME\n"
        );

        $this->assertSame(
            "RequestHeader set Authorization [retiré]\n"
            . "Header always set X-Frame-Options \"SAMEORIGIN\"\n"
            . "PassEnv HOME\n",
            $out
        );
    }

    public function testThePathOfACredentialFileIsMasked(): void
    {
        $out = $this->scrub(
            "AuthUserFile /srv/x/.htpasswd\nAuthGroupFile /srv/x/groups\n"
            . "AuthDBMUserFile /srv/x/u.db\nAuthDBMGroupFile /srv/x/g.db\n"
        );

        $this->assertSame(
            "AuthUserFile [retiré]\nAuthGroupFile [retiré]\nAuthDBMUserFile [retiré]\nAuthDBMGroupFile [retiré]\n",
            $out
        );
    }

    public function testRequiredUserNamesBecomeStableTokens(): void
    {
        $out = $this->scrub("Require user marie paul\nRequire not user marie\nRequire all denied\n");

        $this->assertSame("Require user user-1 user-2\nRequire not user user-1\nRequire all denied\n", $out);
    }

    public function testTheDirectivesAreRecognisedWhateverTheirCaseAndIndentation(): void
    {
        $out = $this->scrub("  setenv Foo bar\n\trequire USER marie\n");

        $this->assertSame("  setenv Foo [retiré]\n\trequire USER user-1\n", $out);
    }

    public function testARewriteRuleAndAnOrdinaryDirectiveAreUntouched(): void
    {
        $text = "RewriteEngine On\nRewriteRule ^(.*)$ index.php [L]\nDirectoryIndex index.php\n";

        $this->assertSame($text, $this->scrub($text));
    }
}
