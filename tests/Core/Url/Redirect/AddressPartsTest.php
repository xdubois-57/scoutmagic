<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Url\Redirect\AddressParts;
use Core\Url\Redirect\RedirectRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressPartsTest extends TestCase
{
    #[DataProvider('paths')]
    public function testAPathIsReadOneWay(string $raw, ?string $expected): void
    {
        $this->assertSame($expected, AddressParts::path($raw));
    }

    /** @return array<string, array{string, ?string}> */
    public static function paths(): array
    {
        return [
            'kept as it is' => ['/v4/nouvelles.php', '/v4/nouvelles.php'],
            'a trailing slash is another address' => ['/v4/', '/v4/'],
            'a letter outside ASCII is encoded' => ['/équipe', '/%C3%A9quipe'],
            'an escape is in capitals' => ['/%c3%a9quipe', '/%C3%A9quipe'],
            'a space' => ['/a b', '/a%20b'],
            'empty' => ['', null],
            'no slash' => ['v4', null],
            'another host' => ['//evil.example/x', null],
            'backslash' => ['/\\evil.example', null],
            'encoded backslash' => ['/%5Cevil.example', null],
            'query' => ['/a?b=1', null],
            'fragment' => ['/a#b', null],
            'line break' => ["/a\nb", null],
            'encoded line break' => ['/a%0D%0Ab', null],
            'broken escape' => ['/a%zz', null],
            'dot segment' => ['/a/../news', null],
            'encoded dot segment' => ['/a/%2e%2e/news', null],
            'not UTF-8' => ['/Andr%E9', null],
            'not UTF-8, not encoded' => ["/Andr\xE9", null],
            'too long' => ['/' . str_repeat('a', 500), null],
        ];
    }

    public function testEveryValueOfAParameterIsKept(): void
    {
        $this->assertSame(
            ['uuid' => ['A', 'B', null], 'a.b' => ['x y'], 'nu' => ['']],
            AddressParts::query('uuid=A&uuid=B&uuid[]=C&a.b=x+y&&nu&=perdu')
        );
    }

    #[DataProvider('queries')]
    public function testARuleMatchesOnItsOwnParametersOnly(string $query, bool $expected): void
    {
        $rule = new RedirectRule(1, '/v4', ['lang' => 'fr', 'uuid' => 'A'], '/articles', true);

        $this->assertSame($expected, $rule->matchesQuery(AddressParts::query($query)));
    }

    /** @return array<string, array{string, bool}> */
    public static function queries(): array
    {
        return [
            'in order' => ['lang=fr&uuid=A', true],
            'in another order' => ['uuid=A&lang=fr', true],
            'with more' => ['uuid=A&xsrf_token=zz&lang=fr', true],
            'missing' => ['uuid=A', false],
            'different' => ['uuid=B&lang=fr', false],
            'another case' => ['uuid=a&lang=fr', false],
            'repeated' => ['uuid=A&uuid=B&lang=fr', false],
            'repeated with the same value' => ['uuid=A&uuid=A&lang=fr', false],
            'also as a list' => ['uuid[]=A&uuid=A&lang=fr', false],
            'only as a list' => ['uuid[]=A&lang=fr', false],
            'as an encoded list' => ['uuid%5Bx%5D=A&lang=fr', false],
            'beside unreadable bytes' => ['uuid=A&lang=fr&nom=Andr%E9', true],
            'none' => ['', false],
        ];
    }

    /**
     * @param array<string, string> $one
     * @param array<string, string> $other
     */
    #[DataProvider('pairs')]
    public function testTwoRulesOverlapUnlessASharedParameterTellsThemApart(
        array $one,
        array $other,
        bool $expected
    ): void {
        $a = new RedirectRule(1, '/v4', $one, '/articles', true);
        $b = new RedirectRule(2, '/v4', $other, '/articles', true);

        $this->assertSame($expected, $a->overlaps($b));
        $this->assertSame($expected, $b->overlaps($a));
        $this->assertFalse($a->overlaps(new RedirectRule(3, '/v5', $other, '/articles', true)));
    }

    /** @return array<string, array{array<string, string>, array<string, string>, bool}> */
    public static function pairs(): array
    {
        return [
            'two values of one parameter' => [['uuid' => 'A'], ['uuid' => 'B'], false],
            'beside the bare path' => [['uuid' => 'A'], [], true],
            'two parameters' => [['a' => '1'], ['b' => '2'], true],
            'one more parameter' => [['a' => '1'], ['a' => '1', 'b' => '2'], true],
            'a shared parameter differs' => [['a' => '1', 'c' => '3'], ['a' => '2', 'b' => '2'], false],
            'the same rule' => [['a' => '1'], ['a' => '1'], true],
        ];
    }
}
