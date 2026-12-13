<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Modules\SupportDashboard\Service\TriageExtractScrubber;
use PHPUnit\Framework\TestCase;

/**
 * What the extract replaces, and what it must leave alone
 * (ARCHITECTURE.md §8.49sexies).
 *
 * The two halves matter equally. A scrubber that misses an address
 * leaks; one that eats `Foo::bar` or `12:30:45` hands the triage a log
 * it cannot read. Every case here is one of those two failures, seen
 * before it happened.
 */
class TriageExtractScrubberTest extends TestCase
{
    private TriageExtractScrubber $scrubber;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $this->scrubber = new TriageExtractScrubber();
    }

    public function testAnIpv4AddressBecomesAStableToken(): void
    {
        $out = $this->scrubber->scrub(
            "203.0.113.7 - - [06/Sep/2026] GET /members\n"
            . "198.51.100.2 - - [06/Sep/2026] GET /login\n"
            . "203.0.113.7 - - [06/Sep/2026] POST /login\n"
        );

        $this->assertStringNotContainsString('203.0.113.7', $out);
        $this->assertStringNotContainsString('198.51.100.2', $out);
        $this->assertSame(2, substr_count($out, 'ip-1'), 'the same address must map to the same token');
        $this->assertSame(1, substr_count($out, 'ip-2'));
        $this->assertSame(2, $this->scrubber->count('ip'));
    }

    public function testAThreePartVersionNumberIsNotAnAddress(): void
    {
        $this->assertSame('ScoutMagic 1.0.41 sur PHP 8.4.0', $this->scrubber->scrub('ScoutMagic 1.0.41 sur PHP 8.4.0'));
    }

    public function testAnAddressClosingASentenceIsStillAnAddress(): void
    {
        $this->assertSame('depuis ip-1. Puis (ip-1)', $this->scrubber->scrub('depuis 203.0.113.50. Puis (203.0.113.50)'));
    }

    public function testIpv6AddressesAreReplacedInBothShapes(): void
    {
        $out = $this->scrubber->scrub(
            'full 2001:0db8:85a3:0000:0000:8a2e:0370:7334 compressed 2001:db8::1 loopback ::1 mapped ::ffff:203.0.113.7'
        );

        $this->assertStringNotContainsString('2001:0db8', $out);
        $this->assertStringNotContainsString('2001:db8::1', $out);
        $this->assertStringNotContainsString('::1', $out);
        $this->assertStringNotContainsString('203.0.113.7', $out);
        $this->assertMatchesRegularExpression('/full ip-\d+ compressed ip-\d+ loopback ip-\d+ mapped/', $out);
    }

    public function testATimeAndAClassMethodAreNotIpv6Addresses(): void
    {
        $line = '[2026-09-06 12:30:45] Modules\\Groups\\Service\\ModerationService::isAvailable()';

        $this->assertSame($line, $this->scrubber->scrub($line));
    }

    public function testAnIpv6AddressMadeOfLettersOnlyIsStillAnAddress(): void
    {
        $this->assertSame('client ip-1 puis ip-2', $this->scrubber->scrub('client dead:beef::cafe puis face::1'));
    }

    public function testAPersonsIdIsTokenisedWhereItIsRecognisable(): void
    {
        $out = $this->scrubber->scrub(
            "GET /members/42/edit HTTP/1.1\nGET /membres/42 HTTP/1.1\nGET /users/7/photo\n"
            . '{"member_id":42,"user_account_id":7,"source_ip":"203.0.113.9"} member_id=42 page=3'
        );

        $this->assertStringNotContainsString('/members/42', $out);
        $this->assertStringContainsString('GET /members/id-1/edit', $out);
        $this->assertStringContainsString('GET /membres/id-1 ', $out, 'the same id is the same token whatever the path spelling');
        $this->assertStringContainsString('GET /users/id-2/photo', $out);
        $this->assertSame('GET /mass-mail/recipients/id-1 GET /passage/membre/id-1', $this->scrubber->scrub('GET /mass-mail/recipients/42 GET /passage/membre/42'));
        $this->assertStringContainsString('"member_id":id-1', $out);
        $this->assertStringContainsString('"user_account_id":id-2', $out);
        $this->assertStringContainsString('member_id=id-1', $out);
        $this->assertStringContainsString('page=3', $out, 'a plain number outside those shapes is left alone');
        $this->assertSame(2, $this->scrubber->count('id'));
    }

    public function testAPathThatIsNotAboutAPersonKeepsItsNumbers(): void
    {
        $line = 'GET /articles/12 GET /calendar/2026/9 GET /gallery/3081 GET /finance/accounts/5';

        $this->assertSame($line, $this->scrubber->scrub($line));
    }

    /**
     * An installation running a version from before the support package
     * masked tokens sends its access log as the server wrote it. The
     * extract must not be the place where a sign-in link, a calendar feed
     * or a shared page reaches the triage. Every token here is made up.
     */
    public function testATokenAnOlderInstallationLeftInItsLogIsMaskedInTheExtract(): void
    {
        $out = $this->scrubber->scrub(
            '203.0.113.7 - - [06/Sep/2026:10:00:00 +0200] "GET /r/myboard HTTP/1.1" 200 10'
            . ' "https://example.org/calendar/feed/personal/feedword.ics" "Mozilla/5.0"' . "\n"
            . '"GET /s/abcdef HTTP/1.1" "GET /files/AbCdEfGhIjKlMnOpQrStUv/thumbnail HTTP/1.1"'
            . ' "GET /password-reset/12#resetword HTTP/1.1" "GET /zz/Zx81secretTokenValue0000 HTTP/1.1"'
        );

        foreach (['myboard', 'feedword', '/s/abcdef', 'AbCdEfGhIjKlMnOpQrStUv', 'resetword', 'Zx81secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
        $this->assertStringContainsString('ip-1 - - [06/Sep/2026:10:00:00 +0200] "GET /r/[jeton] HTTP/1.1" 200 10', $out);
        $this->assertStringContainsString('/calendar/feed/personal/[jeton].ics', $out);
        $this->assertStringContainsString('/files/[jeton]/thumbnail', $out);
    }

    public function testAnEmailAddressBecomesAStableToken(): void
    {
        $out = $this->scrubber->scrub('to chef@unite.be, cc Chef@Unite.be and parent@example.org');

        $this->assertStringNotContainsString('@unite.be', $out);
        $this->assertStringNotContainsString('@example.org', $out);
        $this->assertSame('to email-1, cc email-1 and email-2', $out, 'case must not split one address in two');
    }

    public function testALongHexadecimalIdentifierIsReplacedAndAShortOneKept(): void
    {
        $session = str_repeat('ab12', 8);
        $out = $this->scrubber->scrub("PHPSESSID={$session}; commit 3f2a9c1 file deadbeef01234567");

        $this->assertStringNotContainsString($session, $out);
        $this->assertStringContainsString('PHPSESSID=hex-1', $out);
        $this->assertStringContainsString('commit 3f2a9c1', $out);
        $this->assertStringContainsString('file deadbeef01234567', $out);
    }

    public function testEveryQueryValueThatIsNotABareNumberIsMasked(): void
    {
        $out = $this->scrubber->scrub('GET /reset?token=abc.def-123&page=2&email=x%40y.be&q=Dupont&sort=name&ids[]=4 HTTP/1.1');

        $this->assertSame('GET /reset?token=…&page=2&email=…&q=…&sort=…&ids[]=4 HTTP/1.1', $out);
    }

    public function testADottedOrPercentEncodedParameterNameIsStillAParameter(): void
    {
        $out = $this->scrubber->scrub('GET /members?filter.name=Marie&%66ilter=Dupont&page=1 HTTP/1.1');

        $this->assertSame('GET /members?filter.name=…&%66ilter=…&page=1 HTTP/1.1', $out);
    }

    public function testACamelCasedPersonIdIsTokenisedAndAWordEndingInIdIsNot(): void
    {
        $out = $this->scrubber->scrub('{"memberId":42,"userId":7,"userAccountId":42,"valid":3,"paid":1}');

        $this->assertSame('{"memberId":id-1,"userId":id-2,"userAccountId":id-1,"valid":3,"paid":1}', $out);
    }

    public function testATokenIsAllocatedOnceWhateverTheKindLooksLike(): void
    {
        $this->assertSame('user-1', $this->scrubber->token('user', '42'));
        $this->assertSame('user-2', $this->scrubber->token('user', '7'));
        $this->assertSame('user-1', $this->scrubber->token('user', '42'));
        $this->assertSame(2, $this->scrubber->count('user'));
        $this->assertSame(0, $this->scrubber->count('ip'));
    }

    public function testAnIpv6ClientWithItsPortIsOneTokenAndTheSamePortSurvives(): void
    {
        $out = $this->scrubber->scrub(
            "[client 2a02:1811:b21f:4f00:8d5e:21ff:fe3c:9a01:52344] AH01630: denied\n"
            . "[client 2001:db8::1:443] AH01630: denied\n"
            . "[remote 2001:db8::1:8080] AH01630: denied\n"
        );

        $this->assertStringNotContainsString('2a02', $out);
        $this->assertStringNotContainsString('db8', $out);
        $this->assertStringContainsString('[client ip-1:52344]', $out);
        $this->assertStringContainsString('[client ip-2:443]', $out);
        $this->assertStringContainsString('[remote ip-2:8080]', $out);
    }

    public function testAMappedIpv4SharesTheTokenOfTheIpv4AndAnEmbeddedOneIsMasked(): void
    {
        $out = $this->scrubber->scrub("203.0.113.7 a ::ffff:203.0.113.7 b rl_203.0.113.7 c");

        $this->assertStringNotContainsString('203.0.113.7', $out);
        $this->assertSame(3, substr_count($out, 'ip-1'));
        $this->assertStringNotContainsString('ip-2', $out);
    }

    public function testAHyphenatedHostNameThatEncodesAnAddressIsMasked(): void
    {
        $out = $this->scrubber->scrub('ip-192-0-2-33.dyn.example.net and 192.0.2.33');

        $this->assertStringNotContainsString('192-0-2-33', $out);
        $this->assertSame(2, substr_count($out, 'ip-1'));
    }

    public function testAVersionNumberIsAKnownLimitAndTheAddressNextToItIsStillMasked(): void
    {
        $out = $this->scrubber->scrub('v8.4.1.2 and 8.4.1.2 and 198.51.100.9x');

        $this->assertStringContainsString('v8.4.1.2', $out, 'documented limit: glued to a letter');
        $this->assertStringNotContainsString(' 8.4.1.2', $out);
        $this->assertStringContainsString('198.51.100.9x', $out, 'documented limit: glued to a letter');
    }

    public function testALongNumberInAQueryValueIsMaskedAndAPageNumberKept(): void
    {
        $out = $this->scrubber->scrub('GET /search?phone=0470123456&page=2 HTTP/1.1');

        $this->assertStringNotContainsString('0470123456', $out);
        $this->assertStringContainsString('page=2', $out);
    }

    public function testAnEncodedOrAccentedEmailSharesTheTokenOfThePlainOne(): void
    {
        $out = $this->scrubber->scrub('a@example.org b%40example.org c@exämple.org a@example.org');

        $this->assertStringNotContainsString('example', $out);
        $this->assertSame(2, substr_count($out, 'email-1'));
    }

    public function testTheAuthenticatedUserOfAnAccessLogLineIsATokenAndAnAnonymousOneIsNot(): void
    {
        $out = $this->scrubber->scrub(
            '203.0.113.7 - jdupont [06/Sep/2026:10:00:00 +0200] "GET / HTTP/1.1" 200 12' . "\n"
            . '203.0.113.7 - - [06/Sep/2026:10:00:01 +0200] "GET / HTTP/1.1" 200 12'
        );

        $this->assertStringNotContainsString('jdupont', $out);
        $this->assertStringContainsString('ip-1 - remote-user-1 [', $out);
        $this->assertStringContainsString('ip-1 - - [', $out);
    }

    public function testAnAccountFolderInAPathIsATokenWhateverTheHost(): void
    {
        $out = $this->scrubber->scrub(
            "/home/jdupont/public_html/index.php\n/var/www/vhosts/example.org/httpdocs\n/home2/jdupont/www"
        );

        $this->assertStringNotContainsString('jdupont', $out);
        $this->assertStringNotContainsString('example.org', $out);
        $this->assertStringContainsString('/public_html/index.php', $out);
        $this->assertStringContainsString('/httpdocs', $out);
        $this->assertSame(2, substr_count($out, 'account-1'));
    }

    public function testAClassConstantAndATimeOfDaySurviveTheIpv6Rule(): void
    {
        $text = 'Foo::bar called at 12:30:45 in Modules\\Finance::run';

        $this->assertSame($text, $this->scrubber->scrub($text));
    }

    public function testAConfigurationKeepsAVisitorLogRuleOutOfItsText(): void
    {
        $comment = '# /files/… streams the application serves with Content-Length/Range';

        $this->assertSame($comment, $this->scrubber->scrubConfiguration($comment));
        $this->assertNotSame($comment, $this->scrubber->scrub($comment), 'the log rule would have rewritten it');
        $this->assertStringNotContainsString(
            'jdupont',
            $this->scrubber->scrubConfiguration('AuthUserFile /home/jdupont/.htpasswd a@example.org')
        );
    }

    /**
     * A rule written as a regular expression escapes the dots of an address
     * (`^203\.0\.113\.7$`): still the same address, still the same token.
     */
    public function testAConfigurationStillLosesItsCredentialsButKeepsItsUrlsAndPaths(): void
    {
        $text = "# see /files/guide?page=2\nRewriteRule ^a$ /b?x=1 [L]\n"
            . "SomeDirective password=hunter2 token=abcdef\nKnown " . str_repeat('ab', 20) . "\n";
        $out = $this->scrubber->scrubConfiguration($text);

        $this->assertStringContainsString("# see /files/guide?page=2\nRewriteRule ^a$ /b?x=1 [L]\n", $out);
        $this->assertStringNotContainsString('hunter2', $out);
        $this->assertStringNotContainsString('abcdef', $out);
        $this->assertStringNotContainsString(str_repeat('ab', 20), $out);
    }

    public function testAnIpv6AddressWithAnEmbeddedIpv4ClosingASentenceIsMaskedWhole(): void
    {
        $out = $this->scrubber->scrub("depuis 2001:db8::192.0.2.33. Puis 2001:db8:0:0:0:0:192.0.2.34.\n");

        $this->assertStringNotContainsString('2001', $out);
        $this->assertStringNotContainsString('db8', $out);
        $this->assertMatchesRegularExpression('/^depuis ip-\d+\. Puis ip-\d+\.$/m', $out);
    }

    public function testAnAddressWithEscapedDotsInARuleIsMaskedLikeAPlainOne(): void
    {
        $rule = 'RewriteCond %{REMOTE_ADDR} ^203\.0\.113\.7$';
        $setenv = 'SetEnvIf Remote_Addr "^198\.51\.100\.42$" BLOCK=1';

        $cond = $this->scrubber->scrubConfiguration($rule);
        $env = $this->scrubber->scrubConfiguration($setenv);
        $plain = $this->scrubber->scrubConfiguration('from 203.0.113.7');

        $this->assertSame('RewriteCond %{REMOTE_ADDR} ^ip-1$', $cond);
        $this->assertSame('SetEnvIf Remote_Addr "^ip-2$" BLOCK=1', $env);
        $this->assertSame('from ip-1', $plain, 'the escaped and the plain spelling share one token');
        $this->assertSame('a \.1\.2\.3 b', $this->scrubber->scrubConfiguration('a \.1\.2\.3 b'));
    }

    public function testAnIpv6ClientWithoutAPortIsTheWholeAddress(): void
    {
        $out = $this->scrubber->scrub(
            "[client 2001:db8::1] AH01630: denied\n[client 2001:db8::2] denied\n"
            . "[client 2001:db8:0:0:0:0:0:6789] denied\n"
        );

        $this->assertStringNotContainsString('2001', $out);
        $this->assertStringNotContainsString(':1]', $out);
        $this->assertStringNotContainsString('6789', $out);
        $this->assertStringContainsString('[client ip-1]', $out);
        $this->assertStringContainsString('[client ip-2]', $out, 'two clients stay two tokens');
        $this->assertStringContainsString('[client ip-3]', $out);
    }

    public function testADateShapedTextInTheUserAgentDoesNotMoveTheUserAnchor(): void
    {
        $out = $this->scrubber->scrub(
            '203.0.113.7 - realuser [06/Sep/2026:10:00:00 +0200] "GET / HTTP/1.1" 200 1234 "-" '
            . '"Mozilla/5.0 [06/Sep/2026:1"' . "\n"
            . '203.0.113.7 - - [06/Sep/2026:10:00:01 +0200] "GET / HTTP/1.1" 200 12 "-" "UA [06/Sep/2026:1"'
        );

        $this->assertStringNotContainsString('realuser', $out);
        $this->assertStringContainsString('ip-1 - remote-user-1 [06/Sep/2026:10:00:00', $out);
        $this->assertStringContainsString('"Mozilla/5.0 [06/Sep/2026:1"', $out, 'the user agent is left alone');
        $this->assertStringContainsString('ip-1 - - [06/Sep/2026:10:00:01', $out, 'an anonymous line stays anonymous');
        $this->assertStringContainsString('"UA [06/Sep/2026:1"', $out);
    }

    public function testTheAuthenticatedUserIsFoundWhateverPrecedesTheClientField(): void
    {
        $out = $this->scrubber->scrub(
            'example.org:443 203.0.113.7 - jdupont [06/Sep/2026:10:00:00 +0200] "GET / HTTP/1.1" 200 12' . "\n"
            . 'example.org:443 203.0.113.7 - - [06/Sep/2026:10:00:01 +0200] "GET / HTTP/1.1" 200 12'
        );

        $this->assertStringNotContainsString('jdupont', $out);
        $this->assertStringContainsString('ip-1 - remote-user-1 [', $out);
        $this->assertStringContainsString('ip-1 - - [', $out);
    }
}
