<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Modules\Calendar\Api\ImportedEventSourceInterface;
use Modules\Calendar\Repository\CalendarEvent;
use Modules\Calendar\Repository\CalendarEventRepository;

/**
 * Takes the former site's « [Dauphins] » off the stored titles of the events
 * imported before the feeds wrote it themselves (#2264) — once per
 * installation, from the composition root.
 *
 * `MigrationRunner` never touches data, so this lives behind an internal
 * `settings` flag, the shape of
 * `Modules\Leadership\Service\FormationStepMigration`. A second pass would
 * find nothing left to take off; the flag spares every request the query.
 *
 * What it could not decide is journaled and left alone: a title still
 * starting with something between brackets that is neither a name of its
 * calendar nor a usual remark (« [Annulé] »).
 */
final class ImportedTitleCleanup
{
    public const SETTING = 'calendar_imported_titles_cleaned';

    /** Attempts at an event something else keeps revising. */
    private const ATTEMPTS = 5;

    /** How many undecided events the journal entry names; it gives the count of all. */
    public const JOURNALED_EVENTS = 30;

    /**
     * What a title may announce between brackets without naming a calendar,
     * as TextNormalizerService::fold() reads it.
     */
    private const REMARK = '/^(annulee?s?|annulation|reportee?s?|report|modifiee?s?'
        . '|complete?s?|provisoire|rappel|info)$/';

    public function __construct(
        private CalendarEventRepository $events,
        private CalendarService $calendars,
        private SettingService $settingService,
        private JournalService $journalService
    ) {
    }

    /** @return int titles changed by THIS call — 0 once it has run. */
    public function runOnce(ImportedEventSourceInterface $source): int
    {
        $this->settingService->register(
            self::SETTING,
            '0',
            'boolean',
            'Nettoyage des titres importés effectué',
            'Marque interne : indique que le nom du calendrier a été retiré du début des titres des évènements '
                . 'importés, les liens d\'agenda l\'ajoutant désormais. Jamais modifié à la main.',
            'calendar',
            null,
            null,
            false
        );

        if ((string) $this->settingService->get(self::SETTING, 'calendar', '0') === '1') {
            return 0;
        }

        $cleaned = $this->clean($source->importedEventIds());
        $this->settingService->setInternal(self::SETTING, '1', 'calendar');

        return $cleaned;
    }

    /**
     * @param list<int> $eventIds
     */
    public function clean(array $eventIds): int
    {
        $normalizer = new ImportedTitleNormalizer($this->calendars);
        $cleaned = 0;
        $undecided = [];
        foreach ($this->events->findWithBracketedTitle($eventIds) as $event) {
            $kept = $this->cleanOne($normalizer, $event);
            if ($kept === null) {
                continue;
            }
            if ($kept->title !== $event->title) {
                $cleaned++;
            }
            if ($this->isUndecided($kept->title)) {
                $undecided[] = $kept;
            }
        }

        $this->journal($cleaned, $undecided);

        return $cleaned;
    }

    /**
     * The event as it is once cleaned — or as it stays, when nothing certain
     * starts its title. Read again when it was revised meanwhile: the
     * background geocoding revises an event without touching its title, and
     * this pass has no second one. An edited title is judged as edited.
     */
    private function cleanOne(ImportedTitleNormalizer $normalizer, CalendarEvent $event): ?CalendarEvent
    {
        $current = $event;
        for ($attempt = 0; $attempt < self::ATTEMPTS && $current !== null; $attempt++) {
            $title = $normalizer->normalize($current->calendarId, $current->title);
            if ($title === $current->title) {
                return $current;
            }
            $this->events->retitle($current, $title);
            $current = $this->events->findById($current->id);
        }

        return $current;
    }

    private function isUndecided(string $title): bool
    {
        if (preg_match('/^\s*\[([^\]]*)\]/u', $title, $match) !== 1) {
            return false;
        }

        return preg_match(self::REMARK, TextNormalizerService::fold($match[1])) !== 1;
    }

    /**
     * Counts, days and calendars — never a title, which may name somebody.
     *
     * @param list<CalendarEvent> $undecided
     */
    private function journal(int $cleaned, array $undecided): void
    {
        if ($cleaned > 0) {
            $this->journalService->log(
                'calendar',
                'imported_titles_cleaned',
                'info',
                "Nom du calendrier retiré du début du titre d'évènements importés : {$cleaned}",
                ['count' => $cleaned]
            );
        }
        if ($undecided === []) {
            return;
        }

        $labels = $this->calendars->feedLabelsByCalendarId();
        $where = array_map(
            static fn(CalendarEvent $event): string => sprintf(
                '%s (%s)',
                DateInput::fromStorage($event->startDate)?->format('d/m/Y') ?? $event->startDate,
                $labels[$event->calendarId] ?? 'Calendrier'
            ),
            array_slice($undecided, 0, self::JOURNALED_EVENTS)
        );
        $this->journalService->log(
            'calendar',
            'imported_titles_undecided',
            'warning',
            'Évènements importés dont le titre commence par un texte entre crochets que le site ne reconnaît pas, '
                . 'laissés tels quels : ' . count($undecided) . '. À corriger à la main si ce texte est un ancien '
                . 'nom de section.',
            ['count' => count($undecided), 'events' => $where]
        );
    }
}
