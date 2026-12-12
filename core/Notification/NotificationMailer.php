<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Mail\Template\EmailTemplateRenderer;

/**
 * The email copy of a notification (ARCHITECTURE.md §8.24).
 *
 * Its own class rather than three more constructor parameters on
 * Core\Notification\NotificationService: rendering a template and talking
 * to a mail transport is a different job from resolving who gets what,
 * and keeping it separate is what lets NotificationService stay
 * constructible without Twig or a mail transport at all (the same
 * degradation its $webPush already has — a test, or an entry point with no
 * view layer, passes null and the email channel is simply skipped).
 *
 * Deliberately dumb about eligibility: whether this recipient wanted an
 * email for this type is settled by NotificationService's channel
 * resolution long before anything here runs. This class only ever answers
 * "render it and hand it to the transport".
 */
class NotificationMailer
{
    /**
     * The subject and body a recipient with discretion on gets — the same
     * substitution the push payload makes (NotificationService's
     * DISCRETION_TITLE). Discretion is a statement about screens somebody
     * else can read, and a mail notification lands on the same lock screen
     * a push does; honouring it in one channel and not the other would
     * make the setting mean nothing.
     */
    private const DISCRETION_SUBJECT = 'Un message vous attend dans votre espace';

    /**
     * What the body says when there is nothing to say — a notification
     * whose recipient asked for discretion, and one that carries a title
     * and no text at all.
     *
     * A sentence rather than an empty string, because `body` and `url` are
     * DECLARED variables (Core\Mail\Template\EmailTemplateRegistry): a
     * customised body substitutes them as plain strings and has no `{% if
     * %}` to hide an empty one behind, so an empty value would arrive as a
     * blank paragraph in the middle of somebody's message.
     */
    private const DISCRETION_BODY = "Un nouveau message vous attend dans votre espace sur %s%s. Son contenu n'est pas "
        . "repris ici : vous avez activé la discrétion dans vos préférences de notification.";

    private const EMPTY_BODY = 'Ouvrez le site pour en savoir plus.';

    public function __construct(
        private MailService $mailService,
        private EmailTemplateRenderer $emailTemplateRenderer,
        private string $siteName,
        private string $baseUrl
    ) {
    }

    /**
     * Renders and sends one notification as an email.
     *
     * @param string $to the account's own address, already decrypted by
     *        Core\Security\UserAccountRepository — never a member contact
     *        address: this is a notification for the person who signs in,
     *        not correspondence about a member.
     * @return bool whether the transport accepted it. False on a send
     *         failure, which the caller journals; it never throws, because
     *         one unreachable mailbox must not abandon the rest of a batch.
     * @param string|null $rubric the group the notification's type belongs
     *        to (« Locations », « Sécurité »). A discreet e-mail names it —
     *        never the content — so the reader knows which part of the site
     *        wrote, rather than receiving a bare « you have something »
     *        that every phishing kit sends (issue #1765, D).
     */
    public function send(NotificationRecord $record, string $to, bool $discretion, ?string $rubric = null): bool
    {
        $rubric = trim((string) $rubric);
        $body = $discretion
            ? sprintf(self::DISCRETION_BODY, $this->siteName, $rubric !== '' ? ', rubrique « ' . $rubric . ' »' : '')
            : trim($record->body);

        $context = [
            'site_name' => $this->siteName,
            'title' => $discretion ? self::DISCRETION_SUBJECT : $record->title,
            'body' => $body !== '' ? $body : self::EMPTY_BODY,
            // Never null: a notification that points nowhere in particular
            // still has somewhere to send its reader, and the alternative
            // — a declared variable that is sometimes empty — is an
            // `href=""` in every customised body.
            'url' => $this->absoluteUrl($record->url) ?? rtrim($this->baseUrl, '/') . '/notifications',
            'preferences_url' => $this->absoluteUrl('/notifications/preferences'),
        ];

        try {
            // The subject is the notification's own title (or the
            // discretion stand-in), never the register's default one: it
            // says what happened, and a customised subject would say the
            // same thing about every notification. The BODY still goes
            // through the register, so an administrator can reword the
            // frame around it.
            $email = $this->emailTemplateRenderer->render('notification', $context);

            $this->mailService->send(
                to: $to,
                subject: $discretion ? self::DISCRETION_SUBJECT : $record->title,
                bodyHtml: $email->bodyHtml,
                bodyText: $email->bodyText,
                // The site picked this recipient: a notification goes to
                // the account it belongs to, at the address that account
                // is registered under. Nobody outside can aim it. So a
                // bounce coming back from here is worth believing
                // (roadmap IT-05).
                vouchesForRecipient: true
            );
        } catch (MailException) {
            // `SuppressedRecipientException` is a `MailException`, so a
            // suspended address lands here and answers false — which is
            // the true answer: nobody was written to. There is nothing to
            // tell apart at this level, because the caller's only question
            // is whether the e-mail channel carried this notification, and
            // it did not.
            return false;
        }

        return true;
    }

    /**
     * A notification's `url` is a same-origin path ("/gallery/42") because
     * that is all an in-app link needs; an email is read outside the site
     * and needs the whole address. Null stays null — plenty of
     * notifications point nowhere, and the templates handle that.
     */
    private function absoluteUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }
}
