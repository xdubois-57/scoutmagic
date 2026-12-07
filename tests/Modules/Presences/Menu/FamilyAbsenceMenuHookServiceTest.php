<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Menu;

use Core\View\MenuBuilder;
use Modules\Presences\Menu\FamilyAbsenceMenuHookService;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Presences\Family\FamilyAbsenceFixture;

/**
 * Issue #1713, D1: « Absences » in Espace membres › Activités, before
 * Photos, for an account linked to at least one animé — and for nobody
 * else.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyAbsenceMenuHookServiceTest extends TestCase
{
    private FamilyAbsenceFixture $unit;

    protected function setUp(): void
    {
        $this->unit = new FamilyAbsenceFixture();
    }

    public function testAParentGetsTheEntryInActivitesBeforePhotos(): void
    {
        $entries = $this->hook()->getMenuEntries(FamilyAbsenceFixture::PARENT);

        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame(MenuBuilder::MENU_ESPACE_ANIMES, $entry->menuId);
        self::assertSame('Absences', $entry->label);
        self::assertSame('/presences/absences', $entry->url);
        self::assertSame('identified', $entry->roleMin);
        self::assertSame('activites', $entry->menuGroup);
        self::assertSame('bi-calendar-x', $entry->icon);
        self::assertSame(15, $entry->order, 'Photos is at 20 and Covoiturage at 25');
        self::assertSame(MenuBuilder::SORT_GROUP_MODULE, $entry->sortGroup);
    }

    public function testAnAnimateurLinkedOnlyToTheirOwnProfileGetsNone(): void
    {
        self::assertSame([], $this->hook()->getMenuEntries(FamilyAbsenceFixture::STAFF_ONLY));
    }

    public function testAnAccountLinkedToNobodyAndAnAnonymousVisitorGetNone(): void
    {
        self::assertSame([], $this->hook()->getMenuEntries('personne@example.org'));
        self::assertSame([], $this->hook()->getMenuEntries(null));
    }

    public function testTheEntryFollowsTheYearItIsAskedAbout(): void
    {
        $nextYear = (new FamilyAbsenceMenuHookService($this->unit->absences(), $this->unit->year + 1))
            ->getMenuEntries(FamilyAbsenceFixture::PARENT);

        self::assertSame([], $nextYear, 'a child is an animé of a section in a given scout year, not forever');
    }

    public function testTheEntryLandsInTheRealMenuBeforePhotos(): void
    {
        $builder = new MenuBuilder(\Core\Security\Role::IDENTIFIED);
        // Photos as modules/gallery/module.json declares it.
        $builder->addPage(
            MenuBuilder::MENU_ESPACE_ANIMES, 'Photos', '/gallery', 'identified', 20, false, null,
            MenuBuilder::SORT_GROUP_MODULE, 'bi-images', null, 'activites'
        );
        (new \Core\View\DynamicMenuRegistrar())->register($builder, [$this->hook()], FamilyAbsenceFixture::PARENT);

        $labels = [];
        foreach ($builder->build() as $menu) {
            if ($menu['id'] === MenuBuilder::MENU_ESPACE_ANIMES) {
                $labels = array_column($menu['pages'], 'label');
            }
        }

        self::assertSame(['Absences', 'Photos'], array_values(array_intersect($labels, ['Absences', 'Photos'])));
    }

    private function hook(): FamilyAbsenceMenuHookService
    {
        return new FamilyAbsenceMenuHookService($this->unit->absences(), $this->unit->year);
    }
}
