<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Calendar\Repository\CalendarPrivacyRepository;

/**
 * What the calendar holds on a person, copied and erased
 * (docs/privacy/inventory.md, « calendar »).
 *
 * - The **personal subscription token** is deleted (the key cascades with
 *   the account too; deleted here so the preview counts it). The token
 *   itself is a credential: the copy says it exists, never what it is,
 *   with the first and last fetch of it the site recorded (#1867).
 * - **Events the person wrote stay** — they are the unit's agenda — and
 *   lose their author. Their texts may name anybody; that is not counted.
 */
final class CalendarPersonalDataProvider implements PersonalDataProvider
{
    private const TOKENS = 'personal_tokens';
    private const EVENTS = 'event_authorship';

    private CalendarPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new CalendarPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'calendar';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $accounts = $subject->userAccountIds();

        return new PersonalDataExport([
            new PersonalDataBlock(
                'Abonnement personnel à l\'agenda',
                array_map(
                    static fn(array $token): array => [
                        'Créé le' => $token['created_at'],
                        'Première consultation observée (UTC)' => $token['first_fetched_at'] ?? 'aucune',
                        'Dernière consultation observée (UTC)' => $token['last_fetched_at'] ?? 'aucune',
                    ],
                    $this->repository->personalTokensOf($accounts)
                ),
                'Le lien d\'abonnement lui-même n\'est pas recopié : il donne accès à votre agenda. '
                    . 'Les deux consultations servent seulement à ne plus vous proposer de vous abonner.'
            ),
            new PersonalDataBlock(
                'Évènements que vous avez ajoutés à l\'agenda',
                array_map(static fn(array $row): array => [
                    'Évènement' => $row['title'],
                    'Date' => $row['start_date'],
                ], $this->repository->eventsOf($accounts))
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $accounts = $subject->userAccountIds();
        if ($accounts === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::TOKENS,
                'Votre lien d\'abonnement personnel à l\'agenda',
                ErasureAction::Delete,
                count($this->repository->personalTokensOf($accounts))
            ),
            new ErasurePreviewLine(
                self::EVENTS,
                'Évènements que vous avez ajoutés à l\'agenda : ils restent, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countEventsOf($accounts)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $accounts = $subject->userAccountIds();

        return new ErasureResult(
            $plan->covers(self::TOKENS) ? $this->repository->deletePersonalTokensOf($accounts) : 0,
            $plan->covers(self::EVENTS) ? $this->repository->unlinkEventsOf($accounts) : 0
        );
    }
}
