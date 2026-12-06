<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\SpreadsheetResponse;
use Core\Journal\JournalService;
use Core\Pdf\DocumentPdfService;
use Core\Privacy\LegalBasis;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Register\PrivacyRegisterSpreadsheet;
use Core\Privacy\Register\RegisterChange;
use Core\Privacy\Register\RegisterComplement;
use Core\Privacy\Register\RegisterInputException;
use Core\Privacy\Register\UnitProcessing;
use Core\Security\AuthSession;
use Core\Service\IntegerInput;
use Core\View\DateFilterExtension;
use Twig\Environment;

/**
 * Configuration › RGPD › Registre (chantier RGPD #1672, IT-08): the
 * register of processing activities. Every route is `superadmin` — the
 * register is not public, and it carries texts that may name somebody.
 *
 * What the site declares is shown and never edited here; the unit adds a
 * complement to a declared processing, or writes a processing of its own.
 * The journal names the entry and the KEYS of the fields that changed,
 * never their text (roadmap IT-08, « Pièges »). The Excel file is the
 * main export; the PDF is a dated snapshot, and says the register in the
 * site is what counts.
 */
class PrivacyRegisterController extends AbstractController
{
    public const PATH = '/config/rgpd/registre';

    public function __construct(
        protected Environment $twig,
        private readonly PrivacyRegisterService $register,
        private readonly JournalService $journal,
        private readonly DocumentPdfService $pdf
    ) {
    }

    /**
     * GET /config/rgpd/registre
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->render('config/rgpd/register.html.twig', [
            'register' => $this->register->register(),
            'complement_fields' => RegisterComplement::FIELDS,
            'processing_fields' => UnitProcessing::FIELDS,
            'required_fields' => UnitProcessing::REQUIRED,
            'legal_bases' => LegalBasis::cases(),
            'name_max_length' => PrivacyRegisterService::NAME_MAX_LENGTH,
            'text_max_length' => PrivacyRegisterService::TEXT_MAX_LENGTH,
        ]);
    }

    /**
     * POST /config/rgpd/registre/complement — the unit's complement to one
     * declared processing; emptied of every field, it is deleted.
     *
     * @param array<string, string> $params
     */
    public function saveComplement(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $reference = (string) $request->getBody('processing', '');

        try {
            $change = $this->register->saveComplement(
                $reference,
                $this->fields($request, array_keys(RegisterComplement::FIELDS)),
                new \DateTimeImmutable()
            );
        } catch (RegisterInputException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect(self::PATH);
        }

        if ($change->isEmpty()) {
            FlashMessage::set('warning', 'Rien n\'a changé.');

            return $this->redirect(self::PATH);
        }
        [$moduleId, $processingKey] = explode('/', $reference, 2);
        $this->journal->log(
            'core',
            'privacy_register_complement_saved',
            'info',
            'Complément de l\'unité à un traitement du registre RGPD enregistré',
            ['module_id' => $moduleId, 'processing_key' => $processingKey, 'fields' => $change->fields],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('success', 'Complément enregistré dans le registre.');

        return $this->redirect(self::PATH);
    }

    /**
     * POST /config/rgpd/registre/traitement — a processing of the unit's
     * own, created (no `id`) or rewritten.
     *
     * @param array<string, string> $params
     */
    public function saveProcessing(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $rawId = (string) $request->getBody('id', '');
        $id = $rawId === '' ? null : IntegerInput::id($rawId);
        if ($rawId !== '' && $id === null) {
            FlashMessage::set('error', 'Ce traitement n\'existe plus : il a peut-être été supprimé entre-temps.');

            return $this->redirect(self::PATH);
        }

        try {
            $change = $this->register->saveUnitProcessing(
                $id,
                $this->fields($request, [...array_keys(UnitProcessing::FIELDS), UnitProcessing::LEGAL_BASIS_FIELD]),
                new \DateTimeImmutable()
            );
        } catch (RegisterInputException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect(self::PATH);
        }

        if ($change->isEmpty()) {
            FlashMessage::set('warning', 'Rien n\'a changé.');

            return $this->redirect(self::PATH);
        }
        $this->journalProcessing($change);
        FlashMessage::set(
            'success',
            $change->created ? 'Traitement ajouté au registre.' : 'Traitement du registre enregistré.'
        );

        return $this->redirect(self::PATH);
    }

    /**
     * POST /config/rgpd/registre/traitement/supprimer — removes one of the
     * unit's own processings. A declared one cannot be: it is the site's.
     *
     * @param array<string, string> $params
     */
    public function deleteProcessing(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $id = IntegerInput::id((string) $request->getBody('id', ''));
        if ($id === null || !$this->register->deleteUnitProcessing($id)) {
            FlashMessage::set('warning', 'Ce traitement n\'existe plus : rien n\'a été supprimé.');

            return $this->redirect(self::PATH);
        }

        $this->journal->log(
            'core',
            'privacy_register_processing_deleted',
            'info',
            'Traitement propre à l\'unité supprimé du registre RGPD',
            ['processing_id' => $id],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('success', 'Traitement supprimé du registre.');

        return $this->redirect(self::PATH);
    }

    /**
     * GET /config/rgpd/registre/excel — the main export.
     *
     * @param array<string, string> $params
     */
    public function exportExcel(Request $request, array $params): Response
    {
        $at = new \DateTimeImmutable();
        $register = $this->register->register();
        $this->journalExport('xlsx', $register->isComplete());

        return SpreadsheetResponse::download(
            PrivacyRegisterSpreadsheet::build($register, $at),
            'registre-rgpd-' . $at->format('Y-m-d') . '.xlsx'
        )->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /config/rgpd/registre/pdf — a dated snapshot, never the register
     * itself: the document says the register in the site is what counts.
     *
     * @param array<string, string> $params
     */
    public function exportPdf(Request $request, array $params): Response
    {
        $at = new \DateTimeImmutable();
        $register = $this->register->register();
        $body = $this->renderToString('config/rgpd/pdf/register.html.twig', ['register' => $register]);
        $bytes = $this->pdf->generate(
            'Registre des activités de traitement',
            $body,
            $register->controller(),
            [
                'Photographie du registre au ' . DateFilterExtension::frenchDate($at) . ' à '
                    . DateFilterExtension::timeFr($at) . '.',
                'Seul le registre tenu dans le site fait foi.',
            ],
            'Registre des activités de traitement — document interne, non public'
        );
        $this->journalExport('pdf', $register->isComplete());

        // Texts the unit typed may name somebody: never kept by a browser
        // or a proxy cache once the session that may read them has ended.
        return (new Response($bytes))
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader(
                'Content-Disposition',
                'attachment; filename="registre-rgpd-' . $at->format('Y-m-d') . '.pdf"'
            );
    }

    /**
     * The submitted value of each field, as text: anything else (an array
     * smuggled in a field name) reads as empty.
     *
     * @param list<string> $fields
     * @return array<string, string>
     */
    private function fields(Request $request, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $request->getBody($field, '');
            $values[$field] = is_string($value) ? $value : '';
        }

        return $values;
    }

    private function journalProcessing(RegisterChange $change): void
    {
        $this->journal->log(
            'core',
            $change->created ? 'privacy_register_processing_created' : 'privacy_register_processing_updated',
            'info',
            $change->created
                ? 'Traitement propre à l\'unité ajouté au registre RGPD'
                : 'Traitement propre à l\'unité modifié dans le registre RGPD',
            ['processing_id' => $change->processingId, 'fields' => $change->fields],
            AuthSession::getUserAccountId()
        );
    }

    /** Reading the whole register out of the site is journaled, by format. */
    private function journalExport(string $format, bool $complete): void
    {
        $this->journal->log(
            'core',
            'privacy_register_exported',
            'info',
            'Registre RGPD exporté',
            ['format' => $format, 'complete' => $complete],
            AuthSession::getUserAccountId()
        );
    }
}
