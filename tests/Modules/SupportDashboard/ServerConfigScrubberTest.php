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

    public function testTheAssignmentsOfSetEnvIfExprAreMaskedAndItsExpressionIsKept(): void
    {
        $out = $this->scrub(
            "SetEnvIfExpr \"%{HTTP_HOST} == 'x'\" API_KEY=s3cr3t flag\n"
            . "setenvifexpr \"%{REQUEST_URI} =~ m#^/a b#\" A=1 B=\"two words\"\n"
        );

        $this->assertStringNotContainsString('s3cr3t', $out);
        $this->assertStringNotContainsString('two words', $out);
        $this->assertStringContainsString("SetEnvIfExpr \"%{HTTP_HOST} == 'x'\" API_KEY=[retiré] flag", $out);
        $this->assertStringContainsString('A=[retiré] B=[retiré]', $out);
    }

    public function testTheSecretsOfAnNginxConfigurationAreMaskedAndItsStructureKept(): void
    {
        $out = $this->scrub(
            "fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n"
            . "fastcgi_param DB_PASSWORD \"hunter2\";\n"
            . "proxy_set_header Authorization \"Bearer abc.def\";\n"
            . "proxy_set_header Host \$host;\n"
            . "env API_TOKEN=s3cr3t;\n"
            . "set \$api_key s3cr3t-key;\n"
            . "auth_basic_user_file /etc/nginx/.htpasswd;\n"
        );

        foreach (['hunter2', 'abc.def', 's3cr3t', '.htpasswd'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
        $this->assertStringContainsString('fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;', $out);
        $this->assertStringContainsString('proxy_set_header Host $host;', $out);
        $this->assertStringContainsString('fastcgi_param DB_PASSWORD [retiré];', $out);
        $this->assertStringContainsString('proxy_set_header Authorization [retiré];', $out);
    }

    public function testApacheDirectivesThatHoldASecretAreMasked(): void
    {
        $out = $this->scrub(
            "Define API_TOKEN s3cr3t-value\nAuthLDAPBindPassword \"hunter2\"\n"
            . "# password: see the wiki\nDefine DOCROOT /var/www\n"
        );

        $this->assertSame(
            "Define API_TOKEN [retiré]\nAuthLDAPBindPassword [retiré]\n# password: see the wiki\n"
            . "Define DOCROOT /var/www\n",
            $out
        );
    }

    public function testAnUnbalancedQuoteDoesNotCarryASecretPastItsLine(): void
    {
        $out = $this->scrub("SetEnvIf Host \"x API_KEY=s3cr3t\n# note \" VERSION=1.2 kept\n");

        $this->assertStringNotContainsString('s3cr3t', $out);
    }

    public function testASecretOnAContinuationLineIsMaskedAndTheContinuationKept(): void
    {
        $out = $this->scrub(
            "AuthLDAPBindPassword \\\n    hunter2\nDefine API_TOKEN \\\n    s3cr3t\nOptions -Indexes\n"
        );

        $this->assertSame(
            "AuthLDAPBindPassword \\\n    [retiré]\nDefine API_TOKEN \\\n    [retiré]\nOptions -Indexes\n",
            $out
        );
    }

    public function testABareKeyNameIsASecretToo(): void
    {
        $out = $this->scrub(
            "Define APP_KEY hunter2\nfastcgi_param APP_KEY \"hunter3\";\nset \$app_key hunter4;\n"
        );

        $this->assertSame(
            "Define APP_KEY [retiré]\nfastcgi_param APP_KEY [retiré];\nset \$app_key [retiré];\n",
            $out
        );
    }

    public function testALongRunOfBlanksNeverEmptiesTheFile(): void
    {
        $text = "SetEnv" . str_repeat(' ', 80) . "\nOptions -Indexes\n";

        $this->assertSame($text, $this->scrub($text));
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

    public function testAContinuedDirectiveIsMaskedToItsLastLine(): void
    {
        $out = $this->scrub(
            "SetEnv API_KEY \\\n    s3cr3t\\\n    more\nAuthUserFile \\\n  /srv/x/.htpasswd\n"
            . "RequestHeader set X-Token \\\n  abc\nRequire user \\\n  marie paul\nRewriteEngine On\n"
        );

        $this->assertStringNotContainsString('s3cr3t', $out);
        $this->assertStringNotContainsString('more', $out);
        $this->assertStringNotContainsString('htpasswd', $out);
        $this->assertStringNotContainsString('abc', $out);
        $this->assertStringNotContainsString('marie', $out);
        $this->assertStringContainsString("SetEnv API_KEY \\\n    [retiré]\n", $out);
        $this->assertStringContainsString("Require user \\\n  user-1 user-2\n", $out);
        $this->assertStringEndsWith("RewriteEngine On\n", $out);
    }

    public function testEveryValueSettingRequestHeaderActionIsMaskedAndUnsetIsKept(): void
    {
        $out = $this->scrub(
            "RequestHeader setifempty X-Token secret1\nRequestHeader edit X-Token secret2 hidden\n"
            . "RequestHeader edit* X-Token secret3 hidden\nRequestHeader append X-A secret4\n"
            . "RequestHeader unset X-Token\n"
        );

        $this->assertStringNotContainsString('secret', $out);
        $this->assertStringNotContainsString('hidden', $out);
        $this->assertStringContainsString("RequestHeader unset X-Token\n", $out);
        $this->assertSame(4, substr_count($out, ServerConfigScrubber::MARKER));
    }

    public function testAQuotedAssignmentWithBlanksIsMaskedWholeAndItsNameKept(): void
    {
        $out = $this->scrub(
            "SetEnvIf Request_URI x \"API_KEY=Bearer credential\"\n"
            . "SetEnvIf Request_URI x TOKEN=\"two words\" other='a b' flag\n"
        );

        $this->assertStringNotContainsString('credential', $out);
        $this->assertStringNotContainsString('words', $out);
        $this->assertStringNotContainsString('a b', $out);
        $this->assertStringContainsString("\"API_KEY=[retiré]\"\n", $out);
        $this->assertStringContainsString("TOKEN=[retiré] other=[retiré] flag\n", $out);
    }

    public function testAnIndentedContinuationAfterAnAssignmentDoesNotLeaveTheValue(): void
    {
        $out = $this->scrub(
            "SetEnvIf Request_URI \"x\" TOKEN=\\\n    s3cr3t\nBrowserMatch Firefox KEY=\\\n\thunter2 flag\n"
        );

        $this->assertStringNotContainsString('s3cr3t', $out);
        $this->assertStringNotContainsString('hunter2', $out);
        $this->assertStringContainsString('TOKEN=[retiré]', $out);
        $this->assertStringContainsString('KEY=[retiré]', $out);
    }

    public function testAValueBrokenByAContinuationInsideItsArgumentIsMaskedWhole(): void
    {
        $out = $this->scrub(
            "SetEnvIf User-Agent \".*\" API_KEY=pre\\\nsecret flag\n"
            . "BrowserMatch Firefox KEY=ab\\\ncd\n"
            . "SetEnvIf User-Agent \".*\" \"API_KEY=Bearer pre\\\nsecret\" flag\n"
        );

        $this->assertStringNotContainsString('secret', $out);
        $this->assertStringNotContainsString('cd', $out);
        $this->assertStringContainsString("API_KEY=[retiré] flag\n", $out);
        $this->assertStringContainsString("KEY=[retiré]\n", $out);
        $this->assertStringContainsString("\"API_KEY=[retiré]\" flag\n", $out);
        $this->assertStringNotContainsString('Bearer', $out);
    }
}
