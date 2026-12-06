<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\SettingService;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Privacy\Retention\FormerMemberRetention;
use Core\Privacy\Retention\RetentionPurge;
use Core\Scheduler\TaskContext;
use Core\Security\AuthSession;
use Twig\Environment;

/**
 * Configuration > RGPD > « Effacement des anciens membres » (chantier
 * #1672, IT-04): what the retention purge would erase, and the
 * superadmin's confirmation without which it erases nobody by the
 * duration.
 *
 * The page shows numbers only — how many former members and accounts are
 * past the duration, and the rows a first batch of them holds — never a
 * name: the list of who is concerned is the purge's to read, not a page's
 * to print. Confirming stores the duration that was shown; the purge
 * erases while the duration in force is that one or a longer one.
 */
class PrivacyRetentionController extends AbstractController
{
    public const PATH = '/config/rgpd/purge';

    public function __construct(
        protected Environment $twig,
        private readonly TaskContext $context,
        private readonly SettingService $settings
    ) {
    }

    /**
     * GET /config/rgpd/purge
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $purge = new RetentionPurge($this->context);
        $preview = $purge->preview(new \DateTimeImmutable());
        $retention = $purge->retention();

        // The preview is a read of personal data at scale: journaled, in
        // numbers (`privacy_erasure_previewed`).
        $this->context->journal->log(
            'core',
            'privacy_erasure_previewed',
            'info',
            'Aperçu de l\'effacement des anciens membres affiché.',
            [
                'subjects' => $preview['members'] + $preview['accounts'],
                'rows_to_delete' => $preview['rows_to_delete'],
                'rows_to_anonymise' => $preview['rows_to_anonymise'],
                'rows_kept' => $preview['rows_kept'],
            ],
            AuthSession::getUserAccountId()
        );

        return $this->render('config/rgpd_purge.html.twig', [
            'preview' => $preview,
            'confirmed_years' => $retention->confirmedYears(),
            'is_confirmed' => $retention->isConfirmedFor($preview['years']),
            'batch' => RetentionPurge::BATCH,
        ]);
    }

    /**
     * POST /config/rgpd/purge/confirm — the superadmin confirms the
     * duration shown. The form carries it: a duration changed between the
     * display and the click is not what was seen, and is refused.
     *
     * @param array<string, string> $params
     */
    public function confirm(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $shown = (string) $request->getBody('years', '');
        $years = (new FormerMemberRetention($this->context->connection->getPdo(), $this->settings))->years();
        if ($shown !== (string) $years) {
            FlashMessage::set(
                'error',
                'La durée de conservation a changé depuis l\'affichage de l\'aperçu. Relisez-le avant de confirmer.'
            );

            return $this->redirect(self::PATH);
        }
        $preview = (new RetentionPurge($this->context))->preview(new \DateTimeImmutable());
        if ($preview['incomplete']) {
            FlashMessage::set(
                'error',
                'Un module n\'a pas pu répondre à l\'aperçu : l\'effacement ne peut pas être confirmé tant que '
                    . 'ce n\'est pas réglé.'
            );

            return $this->redirect(self::PATH);
        }

        $this->settings->setInternal(FormerMemberRetention::CONFIRMED_SETTING_KEY, (string) $years);
        $this->context->journal->log(
            'core',
            'privacy_retention_confirmed',
            'security',
            sprintf('Effacement des anciens membres confirmé, après %d ans.', $years),
            ['years' => $years, 'members' => $preview['members'], 'accounts' => $preview['accounts']],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set(
            'success',
            'Effacement confirmé. La prochaine exécution de la tâche planifiée efface les anciens membres concernés, '
                . 'par lots.'
        );

        return $this->redirect(self::PATH);
    }
}
