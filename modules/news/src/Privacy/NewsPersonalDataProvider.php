<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Privacy;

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
use Core\Security\EncryptionService;
use Modules\News\Repository\FormFieldRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsPrivacyRepository;

/**
 * What the news module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « news », and section 5).
 *
 * - **Form responses** — sent from the person's account, for one of their
 *   member years, or from one of their addresses for no member — are deleted with their
 *   answers and their ticket. A capped field's running total is recounted
 *   afterwards, so the places they held go back to the pool. A receivable
 *   the response raised lives in Finance and is Finance's to treat.
 *   Found by the address alone while sent for ANOTHER member, a response
 *   is that member's, on a family address: listed to be checked by hand
 *   and never erased automatically (maintainer decision of 5 December 2026).
 * - **Articles the person wrote stay**: they are the unit's. Their author
 *   is let go (`news_articles.created_by` → NULL), which is also what lets
 *   the core delete the account — the column has no cascade, on purpose.
 *   The article then shows no author.
 * - **A form's daily summary** sent to one of the person's addresses stops:
 *   the address is removed from the form.
 * - Article texts can name anybody: they are not searchable, and the
 *   preview does not pretend they were searched.
 */
final class NewsPersonalDataProvider implements PersonalDataProvider
{
    private const RESPONSES = 'form_responses';
    private const ARTICLES = 'article_authorship';
    private const DIGESTS = 'form_digest_addresses';
    private const SHARED_ADDRESS_RESPONSES = 'form_responses_on_shared_address';

    private NewsPrivacyRepository $repository;

    private FormFieldRepository $fields;

    private FormResponseRepository $responses;

    private EncryptionService $encryption;

    public function __construct(TaskContext $context)
    {
        $pdo = $context->connection->getPdo();
        $this->encryption = $context->encryption;
        $this->repository = new NewsPrivacyRepository($pdo, $context->encryption);
        $this->fields = new FormFieldRepository($pdo);
        $this->responses = new FormResponseRepository($pdo, $context->encryption);
    }

    public function moduleId(): string
    {
        return 'news';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $accounts = $subject->userAccountIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Réponses aux formulaires des actualités', array_map(static fn(array $row): array => [
                'Actualité' => $row['article'],
                'Envoyée le' => $row['submitted_at'],
                'Adresse de contact' => $row['contact_email'],
                'Réponses' => $row['answers'],
                'Billet' => $row['ticket'],
            ], $this->repository->responses($this->responseIds($subject)))),
            new PersonalDataBlock(
                'Actualités que vous avez écrites',
                array_map(static fn(array $row): array => [
                    'Titre' => $row['title'],
                    'Créée le' => $row['created_at'],
                ], $this->repository->articlesOf($accounts)),
                'Le texte des actualités est celui de l\'unité ; il reste en ligne.'
            ),
            new PersonalDataBlock('Formulaires dont le résumé quotidien vous est envoyé', array_map(
                static fn(string $title): array => ['Actualité' => $title],
                $this->repository->formArticleTitles($this->repository->digestFormIdsOf($subject->emailAddresses()))
            )),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->isEmpty()) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::RESPONSES,
                'Vos réponses aux formulaires des actualités, avec leurs billets',
                ErasureAction::Delete,
                count($this->responseIds($subject))
            ),
            new ErasurePreviewLine(
                self::ARTICLES,
                'Actualités que vous avez écrites : elles restent, sans nom d\'auteur',
                ErasureAction::Anonymise,
                $this->repository->countArticlesOf($subject->userAccountIds())
            ),
            new ErasurePreviewLine(
                self::DIGESTS,
                'Formulaires qui vous envoient le résumé quotidien des réponses : l\'envoi s\'arrête',
                ErasureAction::Anonymise,
                count($this->repository->digestFormIdsOf($subject->emailAddresses()))
            ),
            ErasurePreviewLine::toCheckByHand(
                self::SHARED_ADDRESS_RESPONSES,
                'Réponses aux formulaires envoyées depuis la même adresse e-mail pour un autre membre',
                count($this->repository->addressOnlyResponseIdsOf(
                    $this->responseIds($subject),
                    $this->contactIndexes($subject)
                ))
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $deleted = 0;
        $anonymised = 0;

        if ($plan->covers(self::RESPONSES)) {
            $responseIds = $this->responseIds($subject);
            $cappedFields = $this->repository->cappedFieldIdsOf($responseIds);
            $deleted += $this->repository->deleteResponses($responseIds);
            foreach ($cappedFields as $fieldId) {
                $this->fields->recomputeUsedCapacity($fieldId, $this->responses);
            }
        }
        if ($plan->covers(self::ARTICLES)) {
            $anonymised += $this->repository->unlinkArticlesOf($subject->userAccountIds());
        }
        if ($plan->covers(self::DIGESTS)) {
            $anonymised += $this->repository->clearDigestAddresses(
                $this->repository->digestFormIdsOf($subject->emailAddresses())
            );
        }

        return new ErasureResult($deleted, $anonymised);
    }

    /** @return list<int> */
    private function responseIds(PrivacySubject $subject): array
    {
        return $this->repository->responseIdsOf(
            $subject->memberIds(),
            $subject->userAccountIds(),
            $this->contactIndexes($subject)
        );
    }

    /** @return list<string> */
    private function contactIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->encryption, NewsPrivacyRepository::CONTACT_EMAIL_PURPOSE);
    }
}
