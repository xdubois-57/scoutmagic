<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Mail\Template\EmailTemplateRenderer;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;

/**
 * Task\SendResponseDigestHandler's business logic: for every form carrying
 * a digest address, mail THAT address a summary of the responses submitted
 * since the last digest — no email at all when there are none (module
 * spec §7).
 *
 * The address used to be the article's author's, derived on every run from
 * `created_by` (issue #738). Two things were wrong with that: nobody could
 * change it without changing the article's author, and the registrations
 * of an event usually want a function's mailbox rather than whoever
 * happened to type the article. The form now carries the address, seeded
 * from the author's when it is created and its own from then on.
 *
 * One consequence worth naming: this class no longer reads the article's
 * author at all. The article is still fetched — the digest names it and
 * links to its responses — but an article whose author's account has
 * since been deleted now gets its digest sent, where before it was
 * silently skipped.
 */
class DigestService
{
    public function __construct(
        private FormRepository $formRepository,
        private FormResponseRepository $responseRepository,
        private ArticleRepository $articleRepository,
        private MailService $mailService,
        private EmailTemplateRenderer $emailTemplateRenderer,
        private string $siteName,
        private string $baseUrl,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * Mails every form's digest, one form at a time.
     *
     * **A refused send costs that form its digest, not the others theirs**
     * (issue #1446). A recipient the relay refuses is not queued for later,
     * `MailService::send()` raises — and the loop used to leave with it, so
     * the forms after the failing one were never looked at, the task ended
     * failed and, since it re-armed after this call, never ran again until
     * somebody opened the management page. Now each send is its own
     * `try`: the failure is counted, the form is NOT marked as sent (its
     * responses go out in the next digest, with the ones that come after),
     * and the next form is taken.
     *
     * Journaled, with no address and no article title:
     * `digest_email_failed` (`warning`, the form and the class of the
     * error) for each form that failed, and one `digest_pass_summary`
     * (`info`) when at least one digest was due.
     */
    public function sendPendingDigests(): void
    {
        $forms = 0;
        $sent = 0;
        $failed = 0;

        foreach ($this->formRepository->findAllWithDigestEmail() as $form) {
            $forms++;
            // '1970-01-01' (not $form->createdAt) as the first-run
            // baseline: a response submitted the same second the form was
            // created would tie with createdAt under a strict ">"
            // comparison and be silently skipped by the very first digest.
            $since = $form->lastDigestSentAt ?? '1970-01-01 00:00:00';
            $newResponses = $this->responseRepository->findByFormIdSince($form->id, $since);

            $now = date('Y-m-d H:i:s');
            if ($newResponses === []) {
                $this->formRepository->markDigestSent($form->id, $now);
                continue;
            }

            $article = $this->articleRepository->findById($form->newsArticleId);

            // The address is re-checked here rather than trusted from the
            // query: `findAllWithDigestEmail()` already excludes the empty
            // string, and this is what keeps a row edited by hand, or by a
            // future caller, from reaching MailService with nothing to
            // send to.
            $to = trim((string) $form->digestEmail);
            if ($article !== null && $to !== '') {
                try {
                    $this->sendDigestEmail($to, $article->title, $article->id, count($newResponses));
                } catch (\Throwable $failure) {
                    $failed++;
                    $this->journalSafely(
                        'digest_email_failed',
                        'warning',
                        'Résumé des réponses non envoyé : le message a été refusé',
                        ['form_id' => $form->id, 'error_class' => $failure::class]
                    );

                    continue;
                }
                $sent++;
            }

            $this->formRepository->markDigestSent($form->id, $now);
        }

        if ($sent + $failed > 0) {
            $this->journalSafely(
                'digest_pass_summary',
                'info',
                'Résumés des réponses : passe terminée',
                ['forms' => $forms, 'sent' => $sent, 'failed' => $failed]
            );
        }
    }

    /**
     * A journal line that cannot be written must not end the pass.
     *
     * `JournalService::log()` lets a database failure reach its caller on
     * purpose, and a caller that must carry on regardless catches it — as
     * `SchedulerRunner::journalSafely()` does. Called bare in the `catch` of
     * a failed send, a journal that is down would escape it, leave the loop
     * and skip every form after, which is the abort this method exists to
     * prevent, moved into the journal. The line goes to the PHP error log.
     *
     * @param array<string, mixed> $context
     */
    private function journalSafely(string $type, string $level, string $description, array $context): void
    {
        try {
            $this->journal?->log('news', $type, $level, $description, $context);
        } catch (\Throwable $e) {
            error_log(sprintf(
                'ScoutMagic news digest: could not journal %s %s (%s)',
                $type,
                json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}',
                $e::class
            ));
        }
    }

    private function sendDigestEmail(string $to, string $articleTitle, int $articleId, int $count): void
    {
        $context = [
            'site_name' => $this->siteName,
            'article_title' => $articleTitle,
            'count' => $count,
            'responses_url' => rtrim($this->baseUrl, '/') . '/news/' . $articleId . '/form/responses',
        ];

        // Through the register (ARCHITECTURE.md §8.7bis): the declared
        // subject is « Nouvelles réponses — {{ article_title }} », so with
        // nothing customised this is the message it replaces, unchanged.
        $email = $this->emailTemplateRenderer->render('news.digest', $context);

        $this->mailService->send(
            to: $to,
            subject: $email->subject,
            bodyHtml: $email->bodyHtml,
            bodyText: $email->bodyText
        );
    }
}
