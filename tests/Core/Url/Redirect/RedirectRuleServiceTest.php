<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Url\Redirect\RedirectException;
use Core\Url\Redirect\RedirectRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[Group('database')]
final class RedirectRuleServiceTest extends TestCase
{
    private RedirectSite $site;

    protected function setUp(): void
    {
        $this->site = new RedirectSite(DatabaseTestHelper::createTestDatabase());
    }

    public function testAPastedLinkGivesItsPathAndTheParametersWorthRequiring(): void
    {
        $this->assertSame(
            ['path' => '/v4/nouvelles.php', 'params' => ['uuid' => 'A1']],
            $this->site->service->readLink(
                ' HTTPS://Unite.example:443/v4/nouvelles.php?xsrf_token=abc&uuid=A1&utm_source=x&fbclid=y#bas '
            )
        );
        $this->assertSame(
            ['path' => '/v4/', 'params' => []],
            $this->site->service->readLink('/v4/')
        );
    }

    #[DataProvider('foreignLinks')]
    public function testALinkFromAnotherSiteIsRefused(string $link): void
    {
        $refusal = $this->refusal(fn () => $this->site->service->readLink($link));

        $this->assertSame(RedirectException::FIELD_LINK, $refusal->field);
    }

    /** @return array<string, array{string}> */
    public static function foreignLinks(): array
    {
        return [
            'another host' => ['https://evil.example/v4'],
            'another scheme' => ['http://unite.example/v4'],
            'another port' => ['https://unite.example:8443/v4'],
            'a sub-domain' => ['https://www.unite.example/v4'],
            'a look-alike' => ['https://unite.example.evil.example/v4'],
            'the site as a user name' => ['https://unite.example@evil.example/v4'],
            'a user name on the site' => ['https://moi@unite.example/v4'],
            'no scheme' => ['//evil.example/v4'],
            'a backslash' => ['/\\evil.example'],
            'a script' => ['javascript:alert(1)'],
            'a word' => ['nouvelles'],
        ];
    }

    public function testAnAmbiguousLinkIsRefused(): void
    {
        $refusal = $this->refusal(
            fn () => $this->site->service->readLink(RedirectSite::ORIGIN . '/v4?uuid=A&uuid=B')
        );

        $this->assertStringContainsString('« uuid » figure plusieurs fois', $refusal->getMessage());
    }

    #[DataProvider('unreadableLinks')]
    public function testALinkThatCannotBeReadIsRefusedUnderItsField(string $link, string $sentence): void
    {
        $refusal = $this->refusal(fn () => $this->site->service->readLink($link));

        $this->assertSame(RedirectException::FIELD_LINK, $refusal->field);
        $this->assertStringContainsString($sentence, $refusal->getMessage());
        $this->assertTrue(mb_check_encoding($refusal->getMessage(), 'UTF-8'));
    }

    /** @return array<string, array{string, string}> */
    public static function unreadableLinks(): array
    {
        return [
            'a value that is not UTF-8' => ['/v4?nom=Andr%E9', 'illisibles'],
            'a name that is not UTF-8' => ['/v4?pr%E9nom=A', 'illisibles'],
            'the same twice' => ['/v4?nom=%E9&nom=%E9', 'illisibles'],
            'two halves of one character' => ['/v4?%C3=%A9', 'illisibles'],
            'a path that is not UTF-8' => ['/Andr%E9', 'pas lisible'],
            'a list' => ['/v4?uuid[]=A', 'est une liste'],
        ];
    }

    public function testBracketsAreTextInAValue(): void
    {
        $link = $this->site->service->readLink('/v4?title=Camp%20%5B2026%5D');
        $rule = $this->check($link['path'], [['title', $link['params']['title']]]);

        $this->assertSame(['title' => 'Camp [2026]'], $rule->params);
    }

    public function testSavingAsksTheOtherRulesAgain(): void
    {
        $first = $this->check('/v4', [['a', '1']]);
        $second = $this->check('/v4', [['b', '2']]);
        $this->site->service->save($first);

        $refusal = $this->refusal(fn () => $this->site->service->save($second));
        $this->assertSame(RedirectException::FIELD_PARAMS, $refusal->field);
        $this->assertCount(1, $this->site->rules->findAll());
    }

    public function testARuleIsStoredInItsCanonicalForm(): void
    {
        $rule = $this->check('/équipe', [['uuid', 'A'], ['', ''], ['lang', 'fr']], '/articles/12?vue=é');
        $id = $this->site->service->save($rule);
        $stored = $this->site->service->find($id);

        $this->assertSame('/%C3%A9quipe', $stored->sourcePath);
        $this->assertSame(['lang' => 'fr', 'uuid' => 'A'], $stored->params);
        $this->assertSame('/articles/12?vue=%C3%A9', $stored->destination);
        $this->assertSame('Article', $this->site->service->destinationLabel($stored));
        $this->assertTrue($stored->isActive);
        $this->assertSame(0, $stored->useCount);
    }

    #[DataProvider('refusedSources')]
    public function testAReservedOrUnreadableOldAddressIsRefused(string $source, string $sentence): void
    {
        $refusal = $this->refusal(fn () => $this->check($source, [['uuid', 'A']]));

        $this->assertSame(RedirectException::FIELD_SOURCE, $refusal->field);
        $this->assertStringContainsString($sentence, $refusal->getMessage());
    }

    /** @return array<string, array{string, string}> */
    public static function refusedSources(): array
    {
        return [
            'empty' => [' ', 'Indiquez'],
            'with a query' => ['/v4?uuid=A', 'le chemin seul'],
            'a whole address' => ['https://unite.example/v4', 'pas valide'],
            'a page' => ['/articles', 'une page du site (/articles)'],
            'a page with an unknown id' => ['/articles/999', 'une page du site (/articles/{id})'],
            'a module that is off' => ['/news', 'une page du site (/news, module Actualités)'],
            'a file' => ['/sw.js', 'un fichier du site'],
            'the API' => ['/api/x', 'un espace technique du site (/api)'],
            'short links' => ['/s/abc', 'un espace technique du site (/s)'],
        ];
    }

    #[DataProvider('refusedDestinations')]
    public function testADestinationIsAPageOfThisSite(string $destination, string $sentence): void
    {
        $refusal = $this->refusal(fn () => $this->check('/v4', [], $destination));

        $this->assertSame(RedirectException::FIELD_DESTINATION, $refusal->field);
        $this->assertStringContainsString($sentence, $refusal->getMessage());
    }

    /** @return array<string, array{string, string}> */
    public static function refusedDestinations(): array
    {
        return [
            'empty' => ['', 'Indiquez'],
            'another site' => ['https://evil.example/articles', 'n\'est pas sur ce site'],
            'another host without scheme' => ['//evil.example', 'n\'est pas sur ce site'],
            'nothing there' => ['/absent', 'Aucune page'],
            'a download' => ['/articles/12/export', 'Aucune page'],
            'a form\'s address' => ['/envoi', 'Aucune page'],
            'a private link' => ['/prive/abcdef', 'lien privé'],
            'a token in the query' => ['/articles?token=abc', 'lien privé'],
            'itself' => ['/v4', 'la même'],
        ];
    }

    public function testAWholeAddressOfThisSiteIsAcceptedAsADestination(): void
    {
        $this->assertSame('/articles/12', $this->check('/v4', [], RedirectSite::ORIGIN . '/articles/12')->destination);
    }

    /** @param list<array{string, string}> $params */
    #[DataProvider('refusedParams')]
    public function testUnclearParametersAreRefused(array $params, string $sentence): void
    {
        $refusal = $this->refusal(fn () => $this->check('/v4', $params));

        $this->assertSame(RedirectException::FIELD_PARAMS, $refusal->field);
        $this->assertStringContainsString($sentence, $refusal->getMessage());
    }

    /** @return array<string, array{list<array{string, string}>, string}> */
    public static function refusedParams(): array
    {
        return [
            'twice' => [[['uuid', 'A'], [' uuid ', 'B']], 'indiqué deux fois'],
            'no name' => [[['', 'A']], 'Donnez un nom'],
            'a list' => [[['uuid[]', 'A']], 'pas accepté'],
            'too long' => [[['uuid', str_repeat('a', 501)]], 'trop long'],
            'too many' => [
                array_map(static fn (int $i): array => ['p' . $i, 'x'], range(1, 11)),
                'Dix paramètres',
            ],
        ];
    }

    public function testTwoRulesThatCouldAnswerTheSameLinkAreRefused(): void
    {
        $this->site->service->save($this->check('/v4', [['uuid', 'A']]));
        // Another value of the same parameter is another link.
        $this->site->service->save($this->check('/v4', [['uuid', 'B']], '/articles'));

        foreach ([[], [['uuid', 'A']], [['lang', 'fr']], [['uuid', 'A'], ['lang', 'fr']]] as $params) {
            $refusal = $this->refusal(fn () => $this->check('/v4', $params));
            $this->assertSame(RedirectException::FIELD_PARAMS, $refusal->field);
            $this->assertStringContainsString('/v4?uuid=A', $refusal->getMessage());
        }
    }

    public function testTheBarePathIsNamedInTheRefusal(): void
    {
        // Inactive rules count: they can be switched on again.
        $this->site->insert('/v4', [], '/articles', false);

        $this->assertStringContainsString(
            '/v4 sans paramètre.',
            $this->refusal(fn () => $this->check('/v4', [['uuid', 'A']]))->getMessage()
        );
    }

    public function testRulesDoNotChainEitherWay(): void
    {
        // Rows from elsewhere: no check of this service lets them in.
        $this->site->insert('/v4', [], '/v5');
        $this->assertStringContainsString(
            'ne s\'enchaînent pas',
            $this->refusal(fn () => $this->check('/v5', []))->getMessage()
        );
        $this->assertStringContainsString(
            'la page finale',
            $this->refusal(fn () => $this->check('/v3', [], '/v4'))->getMessage()
        );
    }

    public function testARuleCanBeEditedInPlaceAndKeepsItsCount(): void
    {
        $id = $this->site->service->save($this->check('/v4', [['uuid', 'A']]));
        $this->site->rules->countUse($id, '2026-12-28');

        $edited = $this->site->service->check($id, '/v4', [['name' => 'uuid', 'value' => 'A']], '/articles', false);
        $this->assertSame($id, $this->site->service->save($edited));

        $stored = $this->site->service->find($id);
        $this->assertSame('/articles', $stored->destination);
        $this->assertFalse($stored->isActive);
        $this->assertSame(1, $stored->useCount);
        $this->assertSame('2026-12-28', $stored->lastUsedOn);
    }

    public function testARuleThatIsGoneIsSaidSo(): void
    {
        foreach (
            [
                fn () => $this->site->service->setActive(99, true),
                fn () => $this->site->service->delete(99),
                fn () => $this->site->service->save(new RedirectRule(99, '/v4', [], '/articles', true)),
            ] as $action
        ) {
            $this->assertStringContainsString('n\'existe plus', $this->refusal($action)->getMessage());
        }
    }

    public function testSwitchingOnChecksAgainAndSwitchingOffNever(): void
    {
        $taken = $this->site->insert('/articles');
        $this->site->service->setActive($taken, false);
        $this->assertFalse($this->site->service->find($taken)->isActive);

        $this->assertStringContainsString(
            'appartient à',
            $this->refusal(fn () => $this->site->service->setActive($taken, true))->getMessage()
        );
        $this->assertFalse($this->site->service->find($taken)->isActive);
    }

    public function testARuleBecomesAConflictTheDayAPageTakesItsAddress(): void
    {
        $id = $this->site->service->save($this->check('/pages/charte', []));
        $this->assertNull($this->state($id)['conflict']);

        // The day a module brings the page: what the router says changes, the
        // rule does not.
        $this->site->textPages->insert('charte', 'Charte', 'La charte', 'notre_unite', null, 1);

        $this->assertSame(
            'Une page du site occupe maintenant cette adresse : elle l\'emporte.',
            $this->state($id)['conflict']
        );
        $this->assertTrue($this->site->service->find($id)->isActive);
    }

    public function testTheConflictNamesTheModule(): void
    {
        $id = $this->site->insert('/news');

        $this->assertSame(
            'Une page du site occupe maintenant cette adresse (module Actualités) : elle l\'emporte.',
            $this->state($id)['conflict']
        );
    }

    public function testARuleThatLeadsNowhereIsFlagged(): void
    {
        $gone = $this->site->insert('/v4', [], '/disparue');
        $this->assertStringContainsString('n\'existe plus', (string) $this->state($gone)['warning']);

        $a = $this->site->insert('/v5', ['a' => '1']);
        $b = $this->site->insert('/v5', ['b' => '1']);
        $this->assertStringContainsString('aucune des deux', (string) $this->state($a)['warning']);

        $this->site->rules->setActive($b, false);
        $this->assertNull($this->state($a)['warning']);
    }

    /** @param list<array{string, string}> $params */
    private function check(string $source, array $params, string $destination = '/articles/12'): RedirectRule
    {
        return $this->site->service->check(
            0,
            $source,
            array_map(static fn (array $p): array => ['name' => $p[0], 'value' => $p[1]], $params),
            $destination,
            true
        );
    }

    private function refusal(callable $action): RedirectException
    {
        try {
            $action();
        } catch (RedirectException $e) {
            return $e;
        }
        $this->fail('Nothing was refused.');
    }

    /** @return array{rule: RedirectRule, conflict: ?string, warning: ?string} */
    private function state(int $id): array
    {
        foreach ($this->site->service->listWithState() as $entry) {
            if ($entry['rule']->id === $id) {
                return $entry;
            }
        }
        $this->fail('No rule ' . $id);
    }
}
