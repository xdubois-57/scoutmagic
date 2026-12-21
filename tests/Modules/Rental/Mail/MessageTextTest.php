<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Modules\Rental\Mail\MessageText;
use PHPUnit\Framework\TestCase;

/**
 * A bubble's text on « Messages » (#1966, D9): the message in full, its
 * quote folded, « Lire la suite » beyond fifteen lines.
 */
final class MessageTextTest extends TestCase
{
    public function testAShortMessageIsShownWhole(): void
    {
        $this->assertSame(
            ['shown' => "Nous serons 14.\nMerci !", 'more' => '', 'quote_intro' => '', 'quoted' => ''],
            MessageText::of("\nNous serons 14.\r\nMerci !\n\n")
        );
    }

    public function testTheQuotedReplyIsFoldedUnderItsIntroduction(): void
    {
        $parts = MessageText::of(
            "Bonjour, est-ce qu'on peut faire un petit feu ?\n\n"
            . "Le 29/11/2026, 25 SV a écrit :\n> Bonjour, merci pour votre demande.\n> Combien serez-vous ?"
        );

        $this->assertSame("Bonjour, est-ce qu'on peut faire un petit feu ?", $parts['shown']);
        $this->assertSame('Le 29/11/2026, 25 SV a écrit :', $parts['quote_intro']);
        $this->assertStringStartsWith('Le 29/11/2026', $parts['quoted']);
        $this->assertStringContainsString('> Combien serez-vous ?', $parts['quoted']);
    }

    public function testAnIntroductionWrappedOverTwoLinesIsRecognised(): void
    {
        $parts = MessageText::of("Merci !\n\nOn Mon, Nov 29, 2026 at 10:00 AM 25 SV <unite@example.test>\nwrote:\n> Bonjour");

        $this->assertSame('Merci !', $parts['shown']);
        $this->assertSame('On Mon, Nov 29, 2026 at 10:00 AM 25 SV <unite@example.test> wrote:', $parts['quote_intro']);
    }

    public function testABareQuoteIsCalledSo(): void
    {
        $this->assertSame('Message cité', MessageText::of("D'accord.\n> Le local ferme à 22 h.")['quote_intro']);
    }

    public function testAMessageThatIsAllQuoteIsNotFoldedAway(): void
    {
        $parts = MessageText::of("> Un message transféré\n> sans un mot de plus");

        $this->assertSame("> Un message transféré\n> sans un mot de plus", $parts['shown']);
        $this->assertSame('', $parts['quoted']);
    }

    public function testBeyondFifteenLinesTheRestWaitsBehindLireLaSuite(): void
    {
        $lines = array_map(static fn(int $n): string => 'Ligne ' . $n, range(1, MessageText::SHOWN_LINES + 3));

        $parts = MessageText::of(implode("\n", $lines));

        $this->assertCount(MessageText::SHOWN_LINES, explode("\n", $parts['shown']));
        $this->assertSame("Ligne 16\nLigne 17\nLigne 18", $parts['more']);
    }
}
