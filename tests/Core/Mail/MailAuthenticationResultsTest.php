<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Mail\MailAuthenticationResults;
use Core\Mail\SenderAuthentication;
use PHPUnit\Framework\TestCase;

/**
 * What a raw header block is read to say (roadmap IT-27).
 *
 * The distinction this file exists to pin is the one a maintainer must
 * not have to make themselves: an ABSENT header is not a failing check.
 * « Non renseigné » and « échec » lead to opposite actions, and reading
 * the first as the second would send somebody chasing a DNS record that
 * is perfectly fine.
 */
class MailAuthenticationResultsTest extends TestCase
{
    public function testAnAuthenticationResultsHeaderIsReadAsWritten(): void
    {
        $parsed = MailAuthenticationResults::parse(
            "Authentication-Results: mx.example.be; spf=pass; dkim=fail; dmarc=none\r\n"
        );

        $this->assertSame('pass', $parsed['spf']);
        $this->assertSame('fail', $parsed['dkim']);
        $this->assertSame('none', $parsed['dmarc']);
    }

    /**
     * The header folds, and a verdict on a continuation line is still
     * that header's verdict.
     */
    public function testAFoldedHeaderIsReadWhole(): void
    {
        $parsed = MailAuthenticationResults::parse(
            "Authentication-Results: mx.example.be;\r\n"
                . "\tspf=pass smtp.mailfrom=unite.be;\r\n"
                . "\tdmarc=pass header.from=unite.be\r\n"
        );

        $this->assertSame('pass', $parsed['spf']);
        $this->assertSame('pass', $parsed['dmarc']);
    }

    /**
     * Plenty of hosts write `Received-SPF` and no `Authentication-Results`
     * at all.
     */
    public function testReceivedSpfIsUsedWhenThereIsNoSummaryHeader(): void
    {
        $parsed = MailAuthenticationResults::parse("Received-SPF: pass (mx.example.be: domain of unite.be)\r\n");

        $this->assertSame('pass', $parsed['spf']);
    }

    /**
     * A signature nobody wrote a verdict for is « signée, verdict
     * inconnu » — deliberately not a pass.
     */
    public function testASignatureWithNoVerdictIsNotAPass(): void
    {
        $parsed = MailAuthenticationResults::parse("DKIM-Signature: v=1; a=rsa-sha256; d=unite.be;\r\n");

        $this->assertSame('unverified', $parsed['dkim']);
    }

    public function testAMissingHeaderIsSaidToBeMissingAndNotFailing(): void
    {
        $parsed = MailAuthenticationResults::parse("Subject: Sonde\r\n");

        $this->assertSame('absent', $parsed['spf']);
        $this->assertSame('absent', $parsed['dkim']);
        $this->assertSame('absent', $parsed['dmarc']);
        $this->assertSame([], $parsed['relays']);
    }

    public function testNoHeadersAtAllIsTheSameCompleteAnswer(): void
    {
        $this->assertSame(
            ['spf' => 'absent', 'dkim' => 'absent', 'dmarc' => 'absent', 'relays' => []],
            MailAuthenticationResults::parse(null)
        );
    }

    public function testTheRelayChainIsKeptInOrderAndBounded(): void
    {
        $headers = '';
        for ($i = 1; $i <= 20; $i++) {
            $headers .= "Received: from relay{$i}.example.be by mx.example.be\r\n";
        }

        $relays = MailAuthenticationResults::parse($headers)['relays'];

        // Bounded: past a dozen hops the chain is noise, and it is stored
        // encrypted precisely because it carries hosts and IP addresses.
        $this->assertCount(12, $relays);
        $this->assertStringContainsString('relay1.example.be', $relays[0]);
        $this->assertStringContainsString('relay12.example.be', $relays[11]);
    }

    public function testAFoldedReceivedLineIsOneRelayAndNotTwo(): void
    {
        $relays = MailAuthenticationResults::parse(
            "Received: from relay.example.be (relay.example.be [198.51.100.7])\r\n"
                . "\tby mx.example.be with ESMTPS id abc123\r\n"
        )['relays'];

        $this->assertCount(1, $relays);
        $this->assertStringContainsString('relay.example.be', $relays[0]);
        $this->assertStringContainsString('mx.example.be', $relays[0]);
    }
    /**
     * Every hop that checks anything prepends an `Authentication-Results`
     * of its own, and plenty of providers write one header per mechanism.
     * Reading only the first reported « non renseigné » for a verdict
     * that was written two lines further down — which, next to an IMAP
     * client that passed no headers at all, is the second reason a
     * correctly-configured domain read as unconfigured.
     */
    public function testAVerdictIsFoundInAnyAuthenticationResultsHeaderAndNotOnlyTheFirst(): void
    {
        $results = MailAuthenticationResults::parse(
            "Authentication-Results: mx2.receveur.be; dmarc=pass header.from=example.be\r\n"
                . "Authentication-Results: mx1.receveur.be; spf=pass smtp.mailfrom=example.be\r\n"
                . "Authentication-Results: mx1.receveur.be; dkim=pass header.d=example.be\r\n"
        );

        $this->assertSame('pass', $results['spf']);
        $this->assertSame('pass', $results['dkim']);
        $this->assertSame('pass', $results['dmarc']);
    }

    /**
     * The topmost header naming a mechanism wins, because headers are
     * prepended: the top one is the last server to have checked.
     */
    public function testTheTopmostVerdictForOneMechanismIsTheOneReported(): void
    {
        $results = MailAuthenticationResults::parse(
            "Authentication-Results: mx2.receveur.be; spf=fail smtp.mailfrom=example.be\r\n"
                . "Authentication-Results: mx1.receveur.be; spf=pass smtp.mailfrom=example.be\r\n"
        );

        $this->assertSame('fail', $results['spf']);
    }

    // --- senderVerified(): the trust decision (issue #1121) ---

    public function testADmarcPassFromTheReceivingServerVerifiesTheSender(): void
    {
        $headers = "Authentication-Results: mx.google.com;\r\n"
            . "       dkim=pass header.i=@exemple.be;\r\n"
            . "       spf=pass smtp.mailfrom=locataire@exemple.be;\r\n"
            . "       dmarc=pass (p=NONE sp=NONE dis=NONE) header.from=exemple.be\r\n"
            . "Received: from mail.exemple.be\r\n";

        $this->assertTrue(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    public function testADmarcFailIsNotVerifiedWhateverSpfSays(): void
    {
        $headers = "Authentication-Results: mx.google.com; spf=pass smtp.mailfrom=bounce@exemple.be;"
            . " dmarc=fail header.from=exemple.be\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    public function testADmarcPassForAnotherFromDomainDoesNotVerify(): void
    {
        $headers = "Authentication-Results: mx.google.com; dmarc=pass header.from=attaquant.be\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    public function testWithoutDmarcOnlyAnAlignedPassCounts(): void
    {
        $aligned = "Authentication-Results: mx.ovh.net; spf=pass smtp.mailfrom=bounces@mail.exemple.be\r\n";
        $unaligned = "Authentication-Results: mx.ovh.net; spf=pass smtp.mailfrom=x@attaquant.be;"
            . " dkim=pass header.d=attaquant.be\r\n";
        $dkimAligned = "Authentication-Results: mx.ovh.net; spf=softfail smtp.mailfrom=x@relais.net;"
            . " dkim=pass header.d=exemple.be\r\n";

        $this->assertTrue(MailAuthenticationResults::senderVerified($aligned, 'locataire@exemple.be'));
        $this->assertFalse(MailAuthenticationResults::senderVerified($unaligned, 'locataire@exemple.be'));
        $this->assertTrue(MailAuthenticationResults::senderVerified($dkimAligned, 'locataire@exemple.be'));
    }

    public function testNoVerdictAtAllIsNotVerified(): void
    {
        $this->assertFalse(MailAuthenticationResults::senderVerified(null, 'locataire@exemple.be'));
        $this->assertFalse(MailAuthenticationResults::senderVerified("Subject: x\r\n", 'locataire@exemple.be'));
        $this->assertFalse(MailAuthenticationResults::senderVerified(
            "Authentication-Results: mx.google.com; dmarc=none header.from=exemple.be\r\n",
            'locataire@exemple.be'
        ));
    }

    /**
     * The audited forgery: the sender writes its own passing header, and
     * the receiving server prepends its real (failing) one above it. Only
     * the topmost is believed — parse(), a diagnosis, still reads them all.
     */
    public function testAForgedHeaderBelowTheReceivingServersIsIgnored(): void
    {
        $headers = "Authentication-Results: mx.google.com; spf=fail smtp.mailfrom=x@attaquant.be;"
            . " dmarc=fail header.from=exemple.be\r\n"
            . "Received: from attaquant.be\r\n"
            . "Authentication-Results: mx.google.com; dmarc=pass header.from=exemple.be\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    public function testCommentsCannotSmuggleAVerdict(): void
    {
        $headers = "Authentication-Results: mx.google.com;"
            . " spf=pass smtp.mailfrom=x@attaquant.be (relayed for smtp.mailfrom=locataire@exemple.be )\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    /** Comments nest (RFC 5322): the outer one must not survive the inner one's removal. */
    public function testANestedCommentCannotSmuggleAProperty(): void
    {
        $headers = "Authentication-Results: mx.example; spf=pass smtp.mailfrom=x@attaquant.be"
            . " (outer (inner) smtp.mailfrom=locataire@exemple.be )\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    /** An escaped parenthesis inside a comment neither opens nor closes it. */
    public function testAnEscapedParenthesisDoesNotEndAComment(): void
    {
        $headers = "Authentication-Results: mx.example; spf=pass smtp.mailfrom=x@attaquant.be"
            . " (note \\) smtp.mailfrom=locataire@exemple.be )\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    /** A `;` inside a quoted `reason=` is text, not the start of another result. */
    public function testAQuotedReasonCannotInventAResult(): void
    {
        $headers = "Authentication-Results: mx.example; spf=fail"
            . " reason=\"diagnostic; dkim=pass header.d=exemple.be ;\"\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    /** And a genuine header that quotes a reason still verifies. */
    public function testAGenuineHeaderWithAQuotedReasonStillVerifies(): void
    {
        $headers = "Authentication-Results: mx.example; dkim=pass reason=\"2048-bit key; ok\""
            . " header.d=exemple.be; dmarc=pass (p=none) header.from=exemple.be\r\n";

        $this->assertTrue(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }

    /**
     * Microsoft 365 writes no authserv-id: the header starts with a result.
     * That first result counts — a pass verifies, and a failing DMARC there
     * still vetoes an aligned SPF pass after it.
     */
    public function testAHeaderWithoutAuthservIdIsReadFromItsFirstPart(): void
    {
        $pass = "Authentication-Results: dmarc=pass action=none header.from=exemple.be;"
            . " spf=pass (sender IP is 192.0.2.1) smtp.mailfrom=exemple.be; compauth=pass reason=100\r\n";
        $vetoed = "Authentication-Results: dmarc=fail action=quarantine header.from=exemple.be;"
            . " spf=pass smtp.mailfrom=exemple.be\r\n";

        $this->assertTrue(MailAuthenticationResults::senderVerified($pass, 'locataire@exemple.be'));
        $this->assertFalse(MailAuthenticationResults::senderVerified($vetoed, 'locataire@exemple.be'));
    }

    /** A DMARC pass whose header.from cannot be read is no alignment — absent or quoted. */
    public function testADmarcPassWithoutAReadableHeaderFromIsNotVerified(): void
    {
        foreach ([
            "Authentication-Results: mx.example; dmarc=pass\r\n",
            "Authentication-Results: mx.example; dmarc=pass header.from=\"attaquant.be\"\r\n",
        ] as $headers) {
            $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'), $headers);
        }
    }

    /**
     * The sender's envelope address is echoed inside a comment, and a quoted
     * local part may carry `)`, `;`, `(`: closing the comment early injects
     * a result. Whether the injection reopens comments to swallow the real
     * verdict (left open to the end) or balances them, it is refused.
     */
    public function testAnEnvelopeAddressInACommentCannotInjectAResult(): void
    {
        $unbalanced = "Authentication-Results: mx.google.com; spf=softfail (google.com: domain of"
            . " \"x); dkim=pass header.d=exemple.be ((\"@evil.com does not designate 1.2.3.4) smtp.mailfrom=x@evil.com;"
            . " dkim=fail header.d=evil.com; dmarc=fail header.from=exemple.be\r\n";
        $balanced = "Authentication-Results: mx.ovh.net; spf=softfail (domain of"
            . " \"x); dkim=pass header.d=exemple.be (\"@evil.com does not designate) smtp.mailfrom=x@evil.com\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($unbalanced, 'locataire@exemple.be'));
        $this->assertFalse(MailAuthenticationResults::senderVerified($balanced, 'locataire@exemple.be'));
    }

    /** A header that does not close what it opens is not read at all. */
    public function testAnInconsistentHeaderIsNotVerified(): void
    {
        foreach ([
            "Authentication-Results: mx.example; dmarc=pass header.from=exemple.be (never closed\r\n",
            "Authentication-Results: mx.example; dmarc=pass header.from=exemple.be ) stray\r\n",
            "Authentication-Results: mx.example; dmarc=pass header.from=exemple.be reason=\"open\r\n",
        ] as $headers) {
            $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'), $headers);
        }
    }

    /**
     * `smtp.helo` is the sender's own EHLO text. With a quoted local part
     * the real `smtp.mailfrom` reads as nothing — and must not fall back
     * on the HELO name the sender chose.
     */
    public function testTheHeloNameNeverStandsInForTheMailFrom(): void
    {
        $headers = "Authentication-Results: mx.ovh.net; spf=pass"
            . " smtp.mailfrom=\"a\"@attaquant.be smtp.helo=exemple.be\r\n";

        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, 'locataire@exemple.be'));
    }
    // --- senderAuthentication(): why a sender is not verified (issue #1964) ---

    private const FROM = 'locataire@exemple.be';

    /** The LWS probe of the ticket: the SMTP login passed, and nothing says anything about SPF/DKIM/DMARC. */
    public function testASmtpLoginAloneIsNoVerdictAboutTheSender(): void
    {
        $headers = "Authentication-Results: mx.lws.fr; auth=pass smtp.auth=sonde@exemple.be\r\n"
            . "DKIM-Signature: v=1; a=rsa-sha256; d=exemple.be; s=default\r\n";

        $this->assertSame(SenderAuthentication::Unreported, MailAuthenticationResults::senderAuthentication(
            $headers,
            self::FROM
        ));
        $this->assertFalse(MailAuthenticationResults::senderVerified($headers, self::FROM));
    }

    public function testNoHeaderAtAllIsNoVerdict(): void
    {
        $this->assertSame(
            SenderAuthentication::Unreported,
            MailAuthenticationResults::senderAuthentication(null, self::FROM)
        );
        $this->assertSame(
            SenderAuthentication::Unreported,
            MailAuthenticationResults::senderAuthentication("Subject: x\r\n", self::FROM)
        );
    }

    public function testAnExplicitFailureIsAFailure(): void
    {
        foreach (['spf=fail smtp.mailfrom=x@exemple.be', 'dkim=fail header.d=exemple.be',
            'spf=softfail smtp.mailfrom=x@exemple.be', 'dmarc=fail header.from=exemple.be',
            'spf=permerror smtp.mailfrom=x@exemple.be'] as $result) {
            $this->assertSame(
                SenderAuthentication::Failed,
                MailAuthenticationResults::senderAuthentication(
                    'Authentication-Results: mx.ovh.net; ' . $result . "\r\n",
                    self::FROM
                ),
                $result
            );
        }
    }

    public function testResultsThatProveNothingAreInconclusiveAndNotAFailure(): void
    {
        $cases = [
            'dmarc=none header.from=exemple.be',
            'spf=neutral smtp.mailfrom=x@exemple.be',
            'spf=temperror smtp.mailfrom=x@exemple.be',
            'spf=none; dkim=none',
            // A pass that is not aligned with the From: domain is no proof.
            'spf=pass smtp.mailfrom=x@attaquant.be; dkim=pass header.d=attaquant.be',
            'dmarc=pass header.from=attaquant.be',
        ];
        foreach ($cases as $result) {
            $this->assertSame(
                SenderAuthentication::Inconclusive,
                MailAuthenticationResults::senderAuthentication(
                    'Authentication-Results: mx.ovh.net; ' . $result . "\r\n",
                    self::FROM
                ),
                $result
            );
        }
    }

    public function testAValidAlignedProofIsNotSpoiledByASecondarySignatureThatFails(): void
    {
        $headers = "Authentication-Results: mx.google.com; dkim=fail header.d=relais.net;"
            . " dkim=pass header.d=exemple.be; spf=softfail smtp.mailfrom=x@relais.net\r\n";

        $this->assertSame(
            SenderAuthentication::Verified,
            MailAuthenticationResults::senderAuthentication($headers, self::FROM)
        );
    }

    public function testAnAlignedPassDoesNotRescueAnExplicitDmarcFailure(): void
    {
        $headers = "Authentication-Results: mx.google.com; spf=pass smtp.mailfrom=bounce@exemple.be;"
            . " dmarc=fail header.from=exemple.be\r\n";

        $this->assertSame(
            SenderAuthentication::Failed,
            MailAuthenticationResults::senderAuthentication($headers, self::FROM)
        );
    }

    /** Only the topmost header is read, here as for the trust decision: a forged pass below it counts for nothing. */
    public function testAForgedPassBelowTheReceivingServersHeaderChangesNothing(): void
    {
        $headers = "Authentication-Results: mx.ovh.net; spf=fail smtp.mailfrom=x@exemple.be\r\n"
            . "Authentication-Results: mx.attaquant.be; dmarc=pass header.from=exemple.be\r\n";

        $this->assertSame(
            SenderAuthentication::Failed,
            MailAuthenticationResults::senderAuthentication($headers, self::FROM)
        );
    }

    public function testAHeaderThatCannotBeReadIsInconclusive(): void
    {
        $headers = "Authentication-Results: mx.ovh.net; spf=pass (comment never closed smtp.mailfrom=x@exemple.be\r\n";

        $this->assertSame(
            SenderAuthentication::Inconclusive,
            MailAuthenticationResults::senderAuthentication($headers, self::FROM)
        );
    }

    /**
     * The reading never disagrees with the trust decision: it is Verified
     * exactly when senderVerified() is true, whatever the header says.
     */
    public function testTheReadingIsVerifiedExactlyWhenTheSenderIs(): void
    {
        $headers = [
            null,
            "Subject: x\r\n",
            "Authentication-Results: mx; auth=pass\r\n",
            "Authentication-Results: mx; dmarc=pass header.from=exemple.be\r\n",
            "Authentication-Results: mx; dmarc=fail header.from=exemple.be\r\n",
            "Authentication-Results: mx; spf=pass smtp.mailfrom=a@exemple.be\r\n",
            "Authentication-Results: mx; spf=pass smtp.mailfrom=a@attaquant.be\r\n",
            "Authentication-Results: mx; dkim=pass header.d=exemple.be; spf=fail\r\n",
            "Authentication-Results: mx; dmarc=none\r\n",
            "Authentication-Results: mx; spf=pass (open smtp.mailfrom=a@exemple.be\r\n",
        ];
        foreach ($headers as $block) {
            $this->assertSame(
                MailAuthenticationResults::senderVerified($block, self::FROM),
                MailAuthenticationResults::senderAuthentication($block, self::FROM) === SenderAuthentication::Verified,
                (string) $block
            );
        }
    }

    // ── the address a message of the site's own arrived from (#2016) ──

    /** @return array<string, array{string, ?string}> */
    public static function arrivals(): array
    {
        $returnPath = "Return-Path: <info@exemple.be>\r\n";

        return [
            'Gmail: the address after the comment' => [
                "Delivered-To: x@gmail.com\r\nReceived: by 2002:a05:6a10:1 with SMTP id a\r\n" . $returnPath
                . "Received-SPF: pass (google.com: domain of info@exemple.be designates 198.51.100.7 as permitted"
                . " sender) client-ip=198.51.100.7;\r\n",
                '198.51.100.7',
            ],
            'Microsoft: folded, and its own internal hops ignored' => [
                "Received: from A (2603:10a6:20b:1::2) by B (2603:10a6:20b:2::3)\r\n"
                . "Received-SPF: Pass (protection.outlook.com: domain of exemple.be designates 198.51.100.7 as\r\n"
                . " permitted sender) receiver=protection.outlook.com;\r\n client-ip=198.51.100.7;"
                . " helo=mail.test; pr=C\r\n" . $returnPath,
                '198.51.100.7',
            ],
            'IPv6' => [$returnPath . "Received-SPF: Pass (mailfrom) client-ip=2a01:111:f40::7;\r\n", '2a01:111:f40::7'],
            'only the topmost Received-SPF, the last receiver' => [
                $returnPath . "Received-SPF: pass client-ip=198.51.100.7;\r\n"
                . "Received-SPF: pass client-ip=198.51.100.8;\r\n",
                '198.51.100.7',
            ],
            'the topmost failed' => [
                $returnPath . "Received-SPF: fail client-ip=198.51.100.7;\r\n"
                . "Received-SPF: pass client-ip=198.51.100.8;\r\n",
                null,
            ],
            'a softfail' => [$returnPath . "Received-SPF: softfail client-ip=198.51.100.7;\r\n", null],
            'a pass for the domain of a forwarder' => [
                "Return-Path: <info=exemple.be@redirection.example>\r\n"
                . "Received-SPF: pass client-ip=198.51.100.7;\r\n",
                null,
            ],
            'an address only the comment gives' => [
                $returnPath . "Received-SPF: pass (client-ip=198.51.100.7) receiver=mx.test;\r\n",
                null,
            ],
            'an unreadable header' => [$returnPath . "Received-SPF: pass (open client-ip=198.51.100.7;\r\n", null],
            'a private address' => [$returnPath . "Received-SPF: pass client-ip=10.0.0.4;\r\n", null],
            'not an address' => [$returnPath . "Received-SPF: pass client-ip=1.2.3;\r\n", null],
            'no Return-Path' => ["Received-SPF: pass client-ip=198.51.100.7;\r\n", null],
            'no Received-SPF' => [$returnPath, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('arrivals')]
    public function testTheAddressAMessageOfOursArrivedFrom(string $headers, ?string $address): void
    {
        $this->assertSame($address, MailAuthenticationResults::spfVouchedAddress($headers, 'Exemple.be'));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function spfFields(): iterable
    {
        yield 'the envelope sender was checked' => ['identity=mailfrom; client-ip=198.51.100.7', '198.51.100.7'];
        yield 'quoted' => ['identity="mailfrom"; client-ip="2a01:111:f40::7"', '2a01:111:f40::7'];
        yield 'a forwarder passing for its own name' => ['identity=helo; client-ip=198.51.100.7', null];
        yield 'said after the address' => ['client-ip=198.51.100.7; helo=x.example; identity="helo"', null];
        yield 'spaces around the equals sign' => ['identity = mailfrom; client-ip ="198.51.100.7"', '198.51.100.7'];
        yield 'another identity behind a space' => ['identity =helo; client-ip=198.51.100.7', null];
        yield 'or behind a comment' => ['identity (rfc 7208) = "helo"; client-ip=198.51.100.7', null];
        yield 'an identity nobody can read' => ['identity="a b"; client-ip=198.51.100.7', null];
        yield 'an address inside another value' => ['helo="client-ip=198.51.100.7"', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('spfFields')]
    public function testOnlyAPassForTheEnvelopeSenderCounts(string $fields, ?string $address): void
    {
        $headers = "Return-Path: <info@exemple.be>\r\nReceived-SPF: Pass (mx.test: ok) {$fields};\r\n";

        $this->assertSame($address, MailAuthenticationResults::spfVouchedAddress($headers, 'exemple.be'));
    }

    public function testNoAddressWithoutHeadersOrWithoutADomainOfOurs(): void
    {
        $headers = "Return-Path: <>\r\nReceived-SPF: pass client-ip=198.51.100.7;\r\n";

        $this->assertNull(MailAuthenticationResults::spfVouchedAddress(null, 'exemple.be'));
        $this->assertNull(MailAuthenticationResults::spfVouchedAddress($headers, ''));
    }
}
