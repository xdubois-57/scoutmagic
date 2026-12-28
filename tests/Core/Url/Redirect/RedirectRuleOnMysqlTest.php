<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Http\Request;
use Core\Url\Redirect\RedirectException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The table as `schema/core.sql` creates it, on the engine the site runs on:
 * an old link found through its index, counted, and never written twice.
 *
 * @group database
 */
#[Group('database')]
final class RedirectRuleOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testARuleIsStoredFoundAndCounted(): void
    {
        $site = new RedirectSite($this->productionEngine());
        $id = $site->insert('/v4/nouvelles.php', ['uuid' => 'é&=1', 'lang' => 'fr']);

        $request = new Request('GET', '/v4/nouvelles.php', [], [], [], [
            'QUERY_STRING' => 'lang=fr&uuid=' . rawurlencode('é&=1'),
        ]);
        $this->assertSame(RedirectSite::ORIGIN . '/articles/12', $site->resolver->locationFor($request));
        $site->resolver->recordUse(new \DateTimeImmutable('2026-12-28 23:59'));

        $rule = $site->service->find($id);
        $this->assertSame(['lang' => 'fr', 'uuid' => 'é&=1'], $rule->params);
        $this->assertSame(1, $rule->useCount);
        $this->assertSame('2026-12-28', $rule->lastUsedOn);
        // The collation folds case and accents; an address does not.
        $this->assertSame([], $site->rules->findActiveByPath('/V4/nouvelles.php'));

        $this->expectException(\PDOException::class);
        $site->insert('/v4/nouvelles.php', ['lang' => 'fr', 'uuid' => 'é&=1']);
    }

    /** Two superadmins at once: the second is told so, and writes nothing. */
    public function testARuleIsNotWrittenWhileAnotherIsBeingWritten(): void
    {
        $site = new RedirectSite($this->productionEngine());
        $other = new RedirectSite(self::productionEngineConnection(self::$productionEngineDatabase)->getPdo());
        $mine = $site->service->check(0, '/v4', [['name' => 'a', 'value' => '1']], '/articles', true);
        $theirs = $other->service->check(0, '/v4', [['name' => 'b', 'value' => '2']], '/articles', true);
        $off = $site->insert('/v5', [], '/articles', false);

        $this->assertTrue($other->rules->lock());
        foreach ([fn () => $site->service->save($mine), fn () => $site->service->setActive($off, true)] as $write) {
            $this->assertSame(RedirectException::FIELD_NONE, $this->refusal($write)->field);
        }
        $other->rules->unlock();
        $this->assertCount(1, $site->rules->findAll());

        // Free again, after a success as after a refusal: the pair is refused.
        $site->service->save($mine);
        $this->assertSame(
            RedirectException::FIELD_PARAMS,
            $this->refusal(fn () => $other->service->save($theirs))->field
        );
        $this->assertTrue($site->rules->lock());
        $site->rules->unlock();
        $this->assertCount(2, $site->rules->findAll());
    }

    private function refusal(callable $write): RedirectException
    {
        try {
            $write();
        } catch (RedirectException $e) {
            return $e;
        }
        $this->fail('Nothing was refused.');
    }
}
