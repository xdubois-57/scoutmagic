<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Modules\Rental\Mail\MessageText;
use PHPUnit\Framework\TestCase;

/**
 * A message's text as a bubble shows it (#1966): its own words in full,
 * what it quotes of the earlier exchange folded, the end of a long one
 * behind « Lire la suite ».
 */
final class MessageTextTest extends TestCase
{
    public function testAReplyKeepsItsWordsAndFoldsWhatItQuotes(): void
    {
        $parts = MessageText::of("Merci, à samedi !\r\n\r\nLe 10/12/2026 à 08:00, 25 SV a écrit :\r\n> Oui.\r\n");

        $this->assertSame('Merci, à samedi !', $parts['shown']);
        $this->assertSame('', $parts['more']);
        $this->assertSame('Le 10/12/2026 à 08:00, 25 SV a écrit :', $parts['quote_intro']);
        $this->assertSame("Le 10/12/2026 à 08:00, 25 SV a écrit :\n> Oui.", $parts['quoted']);
    }

    public function testAnIntroductionWrappedOverTwoLinesIsOneIntroduction(): void
    {
        $parts = MessageText::of(
            "D'accord.\nOn Thu, Dec 10, 2026 at 8:00 AM 25 SV <locations@25sv.be>\nwrote:\n> Yes."
        );

        $this->assertSame("D'accord.", $parts['shown']);
        $this->assertSame('On Thu, Dec 10, 2026 at 8:00 AM 25 SV <locations@25sv.be> wrote:', $parts['quote_intro']);
    }

    public function testABareQuoteIsNamedAsOne(): void
    {
        $parts = MessageText::of("Voici.\n> une ligne citée");

        $this->assertSame('Message cité', $parts['quote_intro']);
    }

    public function testAMessageThatIsAllQuoteIsShownWhole(): void
    {
        $parts = MessageText::of("> Tout est cité\n> ici");

        $this->assertSame("> Tout est cité\n> ici", $parts['shown']);
        $this->assertSame('', $parts['quoted']);
    }

    /**
     * A reply written below or between the lines it quotes is shown whole:
     * folding from the first quote would hide the words after it.
     */
    public function testAReplyWrittenBelowItsQuoteIsShownWhole(): void
    {
        $bottom = "Le 10/12/2026 à 08:00, 25 SV a écrit :\n> Une question ?\nMa réponse est oui.";
        $between = "Bonjour,\n> Une question ?\nOui.\n> Une autre ?\nNon.";

        foreach ([$bottom, $between] as $text) {
            $parts = MessageText::of($text);
            $this->assertSame($text, $parts['shown']);
            $this->assertSame('', $parts['quoted']);
        }
    }

    /** A long quote above a short answer never pushes the answer behind « Lire la suite ». */
    public function testAShortAnswerBelowALongQuoteStaysInSight(): void
    {
        $text = "Le 10/12/2026 à 08:00, 25 SV a écrit :\n" . str_repeat("> ligne citée\n", 16) . 'Oui.';

        $parts = MessageText::of($text);
        $this->assertStringEndsWith('Oui.', $parts['shown']);
        $this->assertSame('', $parts['more']);
    }

    public function testAForwardedOriginalFoldsWhole(): void
    {
        $parts = MessageText::of("Voir ci-dessous.\n-----Original Message-----\nFrom: 25 SV\nBonjour.");

        $this->assertSame('Voir ci-dessous.', $parts['shown']);
        $this->assertSame("-----Original Message-----\nFrom: 25 SV\nBonjour.", $parts['quoted']);
    }

    public function testALongMessageKeepsItsEndBehindReadMore(): void
    {
        $lines = array_map(static fn(int $i): string => 'Ligne ' . $i, range(1, MessageText::SHOWN_LINES + 3));

        $parts = MessageText::of(implode("\n", $lines));

        $this->assertSame(MessageText::SHOWN_LINES, substr_count($parts['shown'], 'Ligne'));
        $this->assertSame("Ligne 16\nLigne 17\nLigne 18", $parts['more']);
    }

    public function testAPlainMessageHasNothingFolded(): void
    {
        $this->assertSame(
            ['shown' => 'Bonjour', 'more' => '', 'quote_intro' => '', 'quoted' => ''],
            MessageText::of("\n\nBonjour\n\n")
        );
    }
}
