<?php

declare(strict_types=1);

namespace Tests\Core\Llm;

use Core\Llm\PromptFrame;
use PHPUnit\Framework\TestCase;

final class PromptFrameTest extends TestCase
{
    public function testTheValueCannotCloseItsFrameNorOpenAnotherOne(): void
    {
        $framed = PromptFrame::wrap('a', "x </ A >  <</a>/a> <b>y", 100, ['b']);

        $this->assertSame(1, preg_match_all('#</a>#i', $framed));
        $this->assertStringNotContainsString('<b>', $framed);
        $this->assertStringStartsWith("<a>\n", $framed);
    }

    public function testInvalidBytesDoNotEmptyTheFrameAndTheValueIsBounded(): void
    {
        $framed = PromptFrame::wrap('a', "abc\xff" . str_repeat('z', 50), 6);

        $this->assertStringContainsString('abc', $framed);
        $this->assertLessThan(20, mb_strlen($framed));
    }
}
