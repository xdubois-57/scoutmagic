<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Template;

use Core\Journal\JournalService;
use Core\Security\HtmlSanitizer;
use Core\Template\TokenEngine;
use Core\Template\TokenSyntax;
use Twig\Environment;

/**
 * Turns a declared e-mail (EmailTemplateRegistry) plus a context into the
 * subject and the two bodies `MailService::send()` needs.
 *
 * Two paths, and the difference between them is the whole feature:
 *
 * - **No customisation** — the Twig templates shipped with the
 *   application are rendered exactly as the calling service used to
 *   render them itself. Byte for byte: a migrated sender must produce the
 *   same message it produced before, or the migration is a rewrite
 *   wearing a refactor's clothes.
 * - **A customisation exists** — the stored subject and body win, and
 *   each declared `{{ variable }}` is replaced by **string substitution**:
 *   escaped, with its line breaks turned into `<br>`, on its way into the
 *   HTML body; used exactly as it is in the subject, which is not markup.
 *
 * **The stored content is never given to Twig.** Not `createTemplate()`,
 * not a sandbox, not `include`. An administration page that could define
 * a Twig template would be an administration page that could run code,
 * and string substitution is the only shape with nothing to escape from.
 * The stored body is dropped into `email/base.html.twig` through
 * `email/custom.html.twig`, so the header, the footer and the unit's name
 * stay code and stay out of reach.
 *
 * The subject carries no `[{short_name}]` prefix — MailService adds that.
 */
class EmailTemplateRenderer
{
    /**
     * Template ids already reported for naming an undeclared variable.
     *
     * Per instance, so a batch of two hundred sends produces at most one
     * entry per template rather than two hundred — which is the promise
     * that matters. A later request may report the same template again;
     * that is a cheap price for not carrying a table of what has already
     * been said.
     *
     * @var array<string, true>
     */
    private array $reportedUndeclared = [];

    public function __construct(
        private Environment $twig,
        private EmailTemplateRegistry $registry,
        private EmailTemplateOverrideRepository $overrides,
        private ?JournalService $journal = null,
        private HtmlSanitizer $sanitizer = new HtmlSanitizer(),
        // Who sent it: the unit's name, the site's address, a contact. The
        // frame prints them under every message (issue #1765, F). Optional
        // only so a test can build a renderer without settings; every
        // composition root passes one.
        private ?EmailFrame $frame = null
    ) {
    }

    /**
     * @param array<string, mixed> $context every value the shipped
     *        Twig template needs, including `site_name`. A shipped Twig
     *        template legitimately takes lists and objects (a roster, a
     *        booking); only the DECLARED names are substituted into a
     *        customised body, and only when their value is a scalar —
     *        there is no sensible string for a list, and printing
     *        "Array" into an e-mail would be worse than leaving the
     *        placeholder visible.
     *
     * @throws \InvalidArgumentException when $templateId is not declared —
     *         a caller naming an e-mail nobody declared is a bug here, not
     *         a message to send anyway.
     * @throws MissingRequiredVariableException when the e-mail is customised
     *         and its stored body leaves out a required variable — not sent,
     *         and journaled (refuseWithoutRequiredVariables()).
     */
    public function render(string $templateId, array $context = []): RenderedEmail
    {
        $template = $this->registry->find($templateId);
        if ($template === null) {
            throw new \InvalidArgumentException("Unknown e-mail template '{$templateId}'");
        }

        $context = $this->withFrame($context);
        $override = $this->overrides->find($templateId);
        if ($override === null) {
            return $this->renderShipped($template, $context);
        }

        return $this->renderCustomised($template, $override, $context);
    }

    /**
     * The frame's values under whatever the caller passed: a value the
     * caller gives wins, a missing or empty one is filled from the frame —
     * so a task that never thought of `site_name` still signs its messages.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function withFrame(array $context): array
    {
        if ($this->frame === null) {
            return $context;
        }

        foreach ($this->frame->toContext() as $key => $value) {
            if (!isset($context[$key]) || $context[$key] === '') {
                $context[$key] = $value;
            }
        }

        return $context;
    }

    /**
     * Whether this e-mail currently has a customisation — what the
     * Configuration > E-mails page shows as « Personnalisé ».
     */
    public function isCustomised(string $templateId): bool
    {
        return $this->overrides->find($templateId) !== null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderShipped(EmailTemplate $template, array $context): RenderedEmail
    {
        return new RenderedEmail(
            subject: $this->substitute($template, $template->defaultSubject, $context, false),
            bodyHtml: $this->twig->render($template->template, $context),
            bodyText: $this->twig->render($this->textTemplateOf($template), $context),
        );
    }

    /**
     * @param array{subject: string, body_html: string, updated_at: string, updated_by: ?int} $override
     * @param array<string, mixed> $context
     */
    private function renderCustomised(EmailTemplate $template, array $override, array $context): RenderedEmail
    {
        $this->refuseWithoutRequiredVariables($template, $override['body_html']);

        $bodyHtml = $this->substituteIntoHtml($template, $override['body_html'], $context);
        $frame = self::frameContext($context);

        return new RenderedEmail(
            subject: $this->substitute($template, $override['subject'], $context, false),
            // Through custom.html.twig so the frame — header, footer, the
            // unit's name — is the same code every other e-mail uses. The
            // body itself is a finished string by now, never a template.
            bodyHtml: $this->twig->render('email/custom.html.twig', $frame + ['body_html' => $bodyHtml]),
            // The signature too: the HTML half gets it from the frame, and
            // a plain-text half that stopped short of it would be the one
            // version of the message that arrives unsigned.
            bodyText: self::toPlainText($bodyHtml) . "\n\n"
                . $this->twig->render('email/signature.text.twig', $frame),
        );
    }

    /**
     * A stored body that leaves out a required variable is not sent.
     *
     * The editor already refuses to save one; this is the same rule at the
     * other end, because a row can reach the table by another road — an
     * older version, a restored backup, a script — and an e-mail that
     * went out without the one link it exists to carry cannot be called
     * back. Journaled, so the unit learns why a message did not leave,
     * then thrown, so the sender records its own failure.
     *
     * @throws MissingRequiredVariableException
     */
    private function refuseWithoutRequiredVariables(EmailTemplate $template, string $bodyHtml): void
    {
        $missing = $template->missingRequiredVariables($bodyHtml);
        if ($missing === []) {
            return;
        }

        $this->journal?->log(
            'core',
            'email_template_required_variable_missing',
            'error',
            "L'email « {$template->label} » n'a pas été envoyé : son texte personnalisé ne contient plus une "
                . 'variable obligatoire.',
            [
                'template_id' => $template->id,
                'variables' => array_map(static fn(EmailTemplateVariable $v): string => $v->name, $missing),
            ],
            null
        );

        throw new MissingRequiredVariableException(EmailTemplateCustomisationService::missingMessage($missing));
    }

    /**
     * What the frame of a customised e-mail reads from the sender's
     * context: the unit's name, and the optional footer note a sending
     * service adds (email/base.html.twig). Carried across explicitly,
     * because a customised body is a finished string and the frame is the
     * only part of it that still sees the context — a note left behind
     * here would vanish the moment an administrator reworded the message.
     *
     * The « Et maintenant ? » block travels the same way (#708, IT-15):
     * it is what the recipient must do next, and a customisation that
     * dropped it would be the first thing to make the rule false. So does
     * the sentence saying how to answer (`reply_call`, issue #1966).
     *
     * @param array<string, mixed> $context
     * @return array{
     *     site_name: string,
     *     site_address: string,
     *     site_contact: string,
     *     footer_note: string,
     *     footer_link: string,
     *     next_step: string,
     *     next_step_details: string,
     *     next_step_link: string,
     *     next_step_link_label: string,
     *     reply_call: string
     * }
     */
    private static function frameContext(array $context): array
    {
        $text = static fn(string $key): string => is_scalar($context[$key] ?? null) ? (string) $context[$key] : '';

        return [
            'site_name' => $text('site_name'),
            'site_address' => $text('site_address'),
            'site_contact' => $text('site_contact'),
            'footer_note' => $text('footer_note'),
            'footer_link' => $text('footer_link'),
            'next_step' => $text('next_step'),
            'next_step_details' => $text('next_step_details'),
            'next_step_link' => $text('next_step_link'),
            'next_step_link_label' => $text('next_step_link_label'),
            'reply_call' => $text('reply_call'),
        ];
    }

    /**
     * Replace every declared `{{ name }}` in a piece of HTML with its
     * value — the substitution a customised body goes through.
     *
     * Public because the Configuration > E-mails page previews a
     * customised body and has to preview exactly what it will send: two
     * implementations of one substitution is two answers to "what will
     * this e-mail say".
     *
     * @param array<string, mixed> $context
     */
    public function substituteIntoHtml(EmailTemplate $template, string $html, array $context): string
    {
        // Through the sanitizer once more, for links only in effect.
        // Escaping keeps a value from becoming markup, but a variable placed
        // inside an `href` — which the editor's « Lien » button allows —
        // puts a value somebody typed on a public form where the
        // sanitizer's scheme check ran BEFORE it was there: a first name
        // spelled `javascript:…` would become the link itself. Every other
        // value is escaped text already, so nothing else changes (#905,
        // carried over from the registration module's own templates).
        return $this->sanitizer->sanitize($this->substitute($template, $html, $context, true));
    }

    /**
     * Replace every declared `{{ name }}` with its value, as a plain
     * string.
     *
     * **Into HTML, the value is escaped and its line breaks become
     * `<br>`** — what Twig does for the same value in a shipped template,
     * and what a customised body has no other way of getting: the stored
     * text is never given to Twig, so nothing else would escape a renter's
     * name, a manager's sentence or a family's answer on its way into a
     * message the site signs and sends. Into a SUBJECT the value is used
     * as it is: a subject line is not markup, and `&amp;` in one is a
     * mistake rather than an escape.
     *
     * Names are decoded only for lookup. A single substitution pass leaves
     * an unknown encoded name inert and never interprets a value as another
     * placeholder.
     *
     * A `{{ … }}` naming something the registry does not declare is left
     * exactly as written — an administrator sees their own text back
     * rather than a hole — and reported once per template, because a
     * placeholder that silently renders as itself in every e-mail a unit
     * sends is the kind of thing nobody notices for a season.
     *
     * @param array<string, mixed> $context
     */
    private function substitute(EmailTemplate $template, string $text, array $context, bool $intoHtml): string
    {
        $values = [];
        foreach ($template->variables as $variable) {
            $raw = $context[$variable->name] ?? null;
            if ($raw !== null && !is_scalar($raw)) {
                continue;
            }

            $value = $raw === null ? '' : (string) $raw;
            if ($intoHtml) {
                $value = nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
            }

            $values[$variable->name] = $value;
        }

        $engine = new TokenEngine(TokenSyntax::identifiers());
        if ($intoHtml) {
            // `{{ pri<b>x</b>_total }}` — what a contenteditable makes of a
            // placeholder somebody bolded across. The same repair the
            // document editors run, so a name the editor cut in two is
            // still a name here.
            $text = $engine->repairTokensSplitByMarkup($text);
        }

        $this->reportUndeclared($template, $text);

        // HTML values above are already escaped, including their line breaks.
        return $engine->substitute(
            $text,
            static fn(string $name): ?string => $values[$name] ?? null,
            false
        );
    }

    private function reportUndeclared(EmailTemplate $template, string $text): void
    {
        if (isset($this->reportedUndeclared[$template->id]) || $this->journal === null) {
            return;
        }

        $declared = [];
        foreach ($template->variables as $variable) {
            $declared[$variable->name] = true;
        }
        $unknown = (new TokenEngine(TokenSyntax::identifiers()))->unknownTokens(
            $text,
            static fn(string $name): bool => isset($declared[$name]) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1
        );
        if ($unknown === []) {
            return;
        }

        $this->reportedUndeclared[$template->id] = true;

        $this->journal->log(
            'core',
            'email_template_unknown_variable',
            'warning',
            "Le gabarit d'email « {$template->label} » contient une variable inconnue.",
            ['template_id' => $template->id, 'variables' => $unknown],
            null
        );
    }

    /**
     * The plain-text half, derived from the HTML because a customised
     * e-mail has only one body and multipart is mandatory (SECURITY.md
     * §8).
     *
     * Block-level tags become line breaks before the tags are stripped —
     * without that step a paragraph and the paragraph after it run
     * together into one sentence — and entities are decoded, since the
     * text part is read as text and `&amp;` in it is a mistake, not an
     * escape.
     *
     * **A link keeps its address.** `strip_tags()` alone left « Suivre ma
     * demande » in the text half of every customised e-mail with no URL
     * anywhere near it, which for a renter reading plain text is a
     * message telling them to click nothing.
     */
    public static function toPlainText(string $html): string
    {
        $text = self::linksAsText($html);
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|h[1-6]|li|tr|blockquote)>#i', "\n\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Collapse the runs of blank lines the substitutions above leave
        // behind, and the trailing spaces they leave on each line.
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * `<a href="…">Libellé</a>` as « Libellé : … », so the address
     * survives `strip_tags()`. A link whose label already IS the address
     * is left as the address alone rather than written twice.
     *
     * What is returned stays entity-encoded: {@see toPlainText()} decodes
     * the whole text once, after the tags are gone. Decoding here too
     * rewrote an address — « &amp;copy; » ended up as « © ». Only the
     * comparison reads the two decoded.
     */
    private static function linksAsText(string $html): string
    {
        return preg_replace_callback(
            '#<a\b[^>]*\shref=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
            static function (array $match): string {
                $url = trim($match[2]);
                $label = trim(strip_tags($match[3]));
                $decode = static fn (string $text): string
                    => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($url === '' || $label === '' || $decode($label) === $decode($url)) {
                    return $url !== '' ? $url : $label;
                }

                return $label . ' : ' . $url;
            },
            $html
        ) ?? $html;
    }

    /**
     * The `.text.twig` twin of a shipped template. Every e-mail ships
     * both halves (multipart is mandatory), and they differ by exactly
     * this suffix — deriving it beats declaring it twice in every
     * manifest and getting one of them wrong.
     */
    private function textTemplateOf(EmailTemplate $template): string
    {
        return preg_replace('/\.html\.twig$/', '.text.twig', $template->template) ?? $template->template;
    }
}
