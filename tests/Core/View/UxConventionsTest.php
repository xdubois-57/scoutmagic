<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * Mechanical guards for the UI conventions written down in design.md §7.
 *
 * Every rule here exists because the codebase diverged once already and a
 * review had to count the damage by hand (114 inline touch-target patches,
 * five ways to render an empty state, seven dead confirmations...). A
 * convention no test defends drifts back into divergence within months —
 * the first version of this very file was delivered on a review branch
 * that was deleted without being merged, and the drift resumed.
 *
 * Each rule works the same way: scan the real templates/manifests/sources,
 * compare the violations found against an explicit allowlist of the
 * violations that existed when the rule landed. The assertion cuts BOTH
 * ways — a new violation fails ("follow design.md §7"), and a fixed one
 * still listed fails too ("remove it from the allowlist"), so the lists
 * only ever shrink. An empty list means the rule is fully enforced.
 */
final class UxConventionsTest extends TestCase
{
    /**
     * design.md §7.5 — inline `on*=` handlers are dead code under this
     * site's CSP (`script-src 'self' 'nonce-…'`; a nonce never covers an
     * attribute handler). They fail silently: the confirmation or submit
     * hook they promise simply never runs. base.html.twig documents the
     * trap; `data-confirm` (delegated) is the site's mechanism.
     *
     * @var array<string, int> template path (repo-relative) => count
     */
    private const INLINE_HANDLER_ALLOWLIST = [];

    /**
     * A link to a file must never be able to strand the installed app.
     *
     * The manifest declares `display: standalone` with `scope: /`
     * (`Http\Controller\PwaController::manifest()`): the window has no
     * address bar and no back button, and every URL of this site stays
     * inside it. A link to a file is a NAVIGATION — the window leaves the
     * application and lands on the file, and on iOS nothing is left to
     * press. « Aucun moyen de revenir sauf tuer l\'application », reported
     * exactly like that.
     *
     * `download` is what stops it: the browser saves the file and the
     * window does not move. `data-file-viewer` is the other allowed
     * answer — the file opens in the in-app viewer, which has a Fermer
     * button (`partials/file_viewer.html.twig`).
     *
     * When this rule landed, four of the ten `/files/…` links carried
     * `target="_blank"` and six carried nothing. Nobody was wrong: there
     * was no convention to follow. There is one now —
     * `partials/file_link.html.twig` writes it — and this is what keeps
     * the next one from being written without it.
     *
     * Re-evaluated with issue #502, and kept. In the installed application
     * the SERVER is now the guarantee: a navigation that would end on a
     * file is answered with a viewer page whatever the markup says
     * (`Core\File\Held\InstalledAppFileInterceptor`), which also covers
     * the forms, the export routes and the addresses built in JavaScript
     * this rule could never see. What this rule still buys is the browser
     * TAB, where nothing is intercepted: there `download` is what saves
     * the file instead of replacing the page the visitor was on.
     *
     * @var array<string, int> template path (repo-relative) => count
     */
    private const UNSAFE_FILE_LINK_ALLOWLIST = [];

    public function testEveryFileLinkDownloadsOrOpensInTheInAppViewer(): void
    {
        $found = [];
        foreach (self::templates() as $path) {
            $source = self::templateSource($path);
            $count = 0;
            // The whole <a …> tag, however many lines it spans: these
            // attributes are regularly written under the href.
            if (preg_match_all('/<a\b[^>]*?>/s', $source, $tags) > 0) {
                foreach ($tags[0] as $tag) {
                    if (!str_contains($tag, 'href="/files/')) {
                        continue;
                    }
                    if (str_contains($tag, 'download') || str_contains($tag, 'data-file-viewer')) {
                        continue;
                    }
                    $count++;
                }
            }
            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        ksort($found);
        $expected = self::UNSAFE_FILE_LINK_ALLOWLIST;
        ksort($expected);

        $this->assertSame(
            $expected,
            $found,
            'A link to /files/ carries neither `download` nor `data-file-viewer`: in the installed '
            . 'app that navigation replaces the window and leaves no way back (design.md §7, '
            . 'partials/file_link.html.twig).'
        );
    }

    /**
     * A Twig comment is not a comment to anything that lexes the file as
     * HTML — and SonarQube's HTML analyser does exactly that.
     *
     * The failure this rule exists for: a partial explained itself with
     * « the `<select>` above is the one control that answers », written
     * with real angle brackets inside a `{# … #}`. The analyser read a
     * genuine, label-less form control there, rated it a reliability bug,
     * and failed the quality gate on a sentence. Nothing in PHPUnit,
     * PHPStan or the browser could see it: the template renders perfectly,
     * and the comment is invisible in the output.
     *
     * Narrow on purpose — `select`, `input` and `textarea` are the tags
     * that trip SonarHTML's InputWithoutLabelCheck. A `<button>` or an
     * `<a>` spelled out in a comment is untidy and harmless, and widening
     * this to every tag would turn a build-breaking trap into a style
     * argument over two dozen files. Write the word instead of the tag.
     *
     * @var array<string, int> template path (repo-relative) => count
     */
    private const HTML_CONTROL_IN_TWIG_COMMENT_ALLOWLIST = [
        'modules/finance/views/_nav.html.twig' => 1,
        'modules/groups/views/partials/poll.html.twig' => 1,
    ];

    public function testNoTwigCommentSpellsAFormControlAsARealTag(): void
    {
        // The RAW file, deliberately — `templateSource()` strips comments
        // precisely so the other rules do not count documentation as a
        // violation, and this is the one rule whose subject IS the
        // comment.
        $found = [];
        foreach (self::templates() as $path) {
            $source = (string) file_get_contents(self::repoRoot() . '/' . $path);
            $count = 0;
            if (preg_match_all('/\{#.*?#\}/s', $source, $comments) > 0) {
                foreach ($comments[0] as $comment) {
                    $count += preg_match_all('/<\s*(?:select|input|textarea)\b/i', $comment);
                }
            }
            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        ksort($found);
        $expected = self::HTML_CONTROL_IN_TWIG_COMMENT_ALLOWLIST;
        ksort($expected);

        $this->assertSame(
            $expected,
            $found,
            'A Twig comment spells a form control as a real tag: HTML analysers read it as markup '
            . '(SonarQube rates it a label-less control and fails the quality gate). Write the word, '
            . 'not the tag — and remove a template from the allowlist once it is fixed.'
        );
    }

    /**
     * design.md §7.5 — `data-confirm` works ONLY on the `<form>` element:
     * the delegated handler listens on `submit` and reads
     * `e.target.closest('form[data-confirm]')`. On a button (or anything
     * else) the attribute is silently inert and the "are you sure?" text
     * someone carefully wrote is never shown.
     *
     * @var array<string, int> template path => count of non-form carriers
     */
    private const DATA_CONFIRM_ALLOWLIST = [];

    /**
     * The verbs that make a POST destructive, read from its OWN address.
     *
     * design.md §7.5 names them: delete, remove, refuse, revoke, archive,
     * withdraw — plus « ignorer », where the reading a chief refuses is
     * deleted and never offered again.
     */
    /**
     * The OTHER half of design.md §7.5, and the half nothing held until a
     * reviewer noticed the gap.
     *
     * An action that UNDOES another must NOT ask: nothing is lost, and a
     * dialog on it teaches the reader to dismiss dialogs — which is what
     * makes the dialogs that matter worthless. `testEveryDestructivePostFormAsksFirst()`
     * cannot see this drift in either direction: it reports only MISSING
     * confirmations, and an undo verb never matches `DESTRUCTIVE_ACTION`
     * anyway.
     *
     * It was not a hypothetical. #485 opened on the asymmetry that
     * « Refuser » asked nothing while « Remettre en attente », on the same
     * row, asked — and the first version of this pull request fixed one
     * half, wrote the rule for the other, then left `/revert` carrying its
     * dialog against the rule it had just written.
     */
    private const UNDOES_SOMETHING = '/(^|[\/_-])(revert|restore|restaurer|unarchive|desarchiver|reactivate|reactiver|reinstate|reprendre|unblock|debloquer)([\/_-]|$)/i';

    private const DESTRUCTIVE_ACTION = '/(^|[\/_-])(delete|supprimer|remove|retirer|refuse|refuser|revoke|revoquer|archive|archiver|withdraw|ignorer)([\/_-]|$)/i';

    /**
     * Sending a message to somebody else, which #485 added to the rule: it
     * leaves immediately and clicking again does not recall it.
     *
     * **Bilingual, like its sibling above, and it was not.** A reviewer
     * found the consequence rather than the omission:
     * `/config/reinscription/relance` mails EVERY family that has not
     * answered a re-enrolment campaign, and this guard said nothing —
     * `relance` is not `send…email`. The rule this change writes into
     * design.md §7.5 claims the allowlist is the complete set of
     * exceptions, so a verb the reader cannot see made that claim false.
     *
     * Route addresses in this repository are French (`AGENTS.md`
     * § Language), so the English half is the one that needs the excuse:
     * `send…email`, `resend` and `notify` appear because a few older routes
     * use them. The reviewer's second guess was right too —
     * `/finance/campaigns/{id}/notify` reaches every account that still owes
     * something, and its own code comment says a failed round « must still
     * leave the campaign marked rather than invite a second round of
     * messages to the families who did get one ». That is the definition of
     * not recallable.
     *
     * **What that route does NOT do is send an e-mail**, and the first draft
     * of this docblock said it did — twice over, since it also said « every
     * family ». It dispatches through `NotificationService`, and
     * `finance.payment_due` declares `email: default_off`: in-app and push
     * unless a recipient opted the channel in, and only for the accounts
     * that still owe. So the name of this constant is narrower than what it
     * has to catch. The property that matters is « reaches somebody else and
     * cannot be recalled »; an e-mail is its commonest shape, not its
     * definition — and a confirmation message must state the former, never
     * assume the latter.
     *
     * **A verb in an address is not proof of a send**, which is why the
     * exception list exists rather than a longer pattern:
     * `/finance/campaigns/{id}/reminder` says « rappel » and only prepares a
     * DRAFT — « Le brouillon est prêt — relisez-le, il n'a pas été
     * envoyé. » It is English here and so escapes by accident; a French
     * sibling would need a line in ASKS_NOTHING.
     */
    private const SENDS_AN_EMAIL = '/(send[\w-]*email|resend|(^|[\/_-])(envoyer|renvoyer|relance|relancer|rappeler|notify|notifier)([\/_-]|$))/i';

    /**
     * **The three readers, on literal tags** — because the sweep above
     * cannot hold them.
     *
     * Measured rather than assumed, and the measurement is the reason this
     * test exists: reverting the French half of `SENDS_AN_EMAIL` leaves the
     * sweep GREEN, because the form it was missing now carries a dialog, so
     * a narrower pattern simply stops reporting it. Same for the exact
     * attribute: no form today carries `data-confirm-label` alone, so a
     * substring match reports nothing either way.
     *
     * A sweep over real templates answers « is anything wrong NOW ». Only a
     * fixture whose answer is known in advance answers « would this reader
     * notice ». Both halves are needed, and this file has learnt that twice.
     */
    public function testTheReadersRecogniseWhatTheyClaimTo(): void
    {
        // A French route that mails somebody else. This is the one the
        // sweep missed: `relance` is not `send…email`.
        $this->assertMatchesRegularExpression(
            self::SENDS_AN_EMAIL,
            '/config/reinscription/relance',
            'a French « relance » route is a message to somebody else, whatever the English half says'
        );
        // The verb has to be its own segment, or every address containing
        // it becomes a send — and each of these carries its own proof that
        // the anchors are what rejects it, rather than the verb being
        // absent. A fixture that contains no verb at all scores 0 whether
        // the anchors are there or not, which is how a vacuous assertion
        // gets into a file like this one (a reviewer found two).
        foreach (['/config/reinscription/relances-envoyees', '/admin/notifyall'] as $url) {
            $this->assertDoesNotMatchRegularExpression(
                self::SENDS_AN_EMAIL,
                $url,
                "« {$url} » carries the verb inside a longer word, so it is not a send"
            );
            $this->assertMatchesRegularExpression(
                '/(relance|notify)/i',
                $url,
                "and the verb IS in « {$url} » — without that, the assertion above would pass for nothing"
            );
        }
        $this->assertMatchesRegularExpression(
            self::SENDS_AN_EMAIL,
            '/finance/campaigns/12/notify',
            'notifying the families of a campaign reaches them and cannot be recalled'
        );
        // The plainest French verbs of all, and the first version of this
        // pattern — written to BE bilingual — did not carry them. Two live
        // routes use exactly them, and a reviewer named both.
        $this->assertMatchesRegularExpression(
            self::SENDS_AN_EMAIL,
            '/mes-locations/document-envoyer',
            'sending a rental document mails it to the renter'
        );
        $this->assertMatchesRegularExpression(
            self::SENDS_AN_EMAIL,
            '/admin/members/12/documents/3/renvoyer',
            're-sending a member document mails it again'
        );
        // A page LISTING what was sent sends nothing. Kept for the shape it
        // documents, and labelled for what it actually proves: « envoyes »
        // is not « envoyer », so this one never reaches the anchors — it
        // says the pattern does not match a past participle, not that the
        // anchoring works. The two fixtures above are what prove that.
        $this->assertDoesNotMatchRegularExpression(
            self::SENDS_AN_EMAIL,
            '/locations/documents-envoyes',
            'a page listing what was sent sends nothing: the pattern wants the infinitive'
        );

        // Either quote style, for the method and for the action.
        $this->assertTrue(self::isAPostForm('<form method=\'post\' action="/x">'));
        $this->assertTrue(self::isAPostForm('<form method="POST" action="/x">'));
        $this->assertFalse(self::isAPostForm('<form method="get" action="/x">'));
        $this->assertSame('/supprimer', self::actionOf('<form method="post" action=\'/supprimer\'>'));
        $this->assertNull(self::actionOf('<form method="post">'));

        // And the EXACT attribute: a label is not a dialog.
        $this->assertTrue(self::asksFirst('<form method="post" action="/x" data-confirm="Sûr ?">'));
        $this->assertFalse(
            self::asksFirst('<form method="post" action="/x" data-confirm-label="Supprimer">'),
            'data-confirm-label only names the button of a dialog somebody else opens'
        );
        // A dialog the template may or may not print is not a dialog — and
        // this fixture carries the shape the rental documents panel really
        // had, NEWLINE AND INDENTATION INCLUDED, because that detail is the
        // whole finding: `\sdata-confirm` needs whitespace before the
        // attribute, so a compact `%}data-confirm="…"` was already rejected
        // by accident while the indented form — the one that existed — read
        // as a dialog. A fixture written compact passes without the
        // conditional-stripping it is meant to prove.
        $this->assertFalse(
            self::asksFirst(
                "<form method=\"post\" action=\"/mes-locations/document-envoyer\" class=\"d-inline\"\n"
                . "      {% if not document.hasBeenSent and document.type.isGenerated %}\n"
                . "          data-confirm=\"Envoyer ?\"\n"
                . "          data-confirm-label=\"Envoyer\"\n"
                . "      {% endif %}>"
            ),
            'an attribute inside {% if %} leaves the other branch asking nothing'
        );
        $this->assertTrue(
            self::asksFirst(
                '<form method="post" action="/x" data-confirm="Envoyer ?'
                . '{% if locked %} Le texte sera figé.{% endif %}">'
            ),
            'a conditional sentence INSIDE the message still leaves a dialog on every render'
        );
    }

    /**
     * A `<form>` tag that POSTs — in either quote style.
     *
     * `method='post'` was skipped, and so was `action='/…'`. Every form in
     * this repository uses double quotes today, so nothing was missed in
     * fact; what a reviewer pointed out is that the 200-form floor cannot
     * notice the omission either, since a form the reader skips is a form
     * the count never sees. The three readers below are shared so the rule,
     * the floor and the stale-exception check cannot drift apart — which
     * they had.
     */
    private static function isAPostForm(string $tag): bool
    {
        return preg_match('/method\s*=\s*([\'"])post\1/i', $tag) === 1;
    }

    /** Its action, in either quote style, or null when it has none. */
    private static function actionOf(string $tag): ?string
    {
        return preg_match('/action\s*=\s*([\'"])(.*?)\1/is', $tag, $found) === 1 ? $found[2] : null;
    }

    /**
     * Does this form ask before acting — **always**, not sometimes?
     *
     * The EXACT attribute, not a prefix: `str_contains($tag, 'data-confirm')`
     * also accepted `data-confirm-label`, which only labels the button of a
     * dialog somebody else opens. Every form carrying the label carries the
     * real attribute too today, so again nothing was wrong in fact — and
     * again a future destructive form with the label alone would have
     * passed.
     *
     * **And an attribute inside a `{% if %}` is not an attribute.** A
     * reviewer found this one by its consequence:
     * `modules/rental/views/management/_documents.html.twig` emitted its
     * `data-confirm` only `{% if not document.hasBeenSent and
     * document.type.isGenerated %}`, so **re-sending** a document mailed the
     * renter with no dialog at all — the exact case design.md §7.5 adds to
     * the rule — while this reader, which sees template SOURCE rather than
     * rendered markup, read the attribute as present and said nothing.
     * The conditional spans are stripped first, so what is tested is what
     * the tag emits on every render.
     */
    private static function asksFirst(string $tag): bool
    {
        return preg_match('/\sdata-confirm\s*=/i', self::alwaysEmitted($tag)) === 1;
    }

    /**
     * A form tag with its conditional spans removed — what it emits
     * whatever the page's data says.
     */
    private static function alwaysEmitted(string $tag): string
    {
        return (string) preg_replace('/\{%-?\s*if\b.*?\{%-?\s*endif\s*-?%\}/s', '', $tag);
    }

    /**
     * The POSTs whose address says a destructive verb and which must NOT
     * ask, one reason each — the shape design.md §7.5 gives for the
     * exceptions, and the list to re-read whenever a route is added.
     *
     * @var array<string, string> action URL => why it asks nothing
     */
    private const ASKS_NOTHING = [
        // Removing one's OWN temporary access. Nothing is lost, the panel
        // already says so in as many words, and it is offered from two
        // places (the member page and the site-wide banner).
        '/admin/members/temporary-access/remove' =>
            'gives up an access one granted oneself, changing nothing else',
        // « Réessayer la transmission de l'archive » — the word « archive »
        // is the NOUN here, a support bundle being uploaded again. Nothing
        // is archived and nothing is destroyed. The clearest example of
        // what this check is blind to: it reads addresses, not actions.
        '/config/support/ticket/archive' =>
            'retries sending a support archive; « archive » is the noun, not the verb',
        // Setting a household aside from the fee review. Undone by
        // `/admin/fees/tarifs/reprendre`, the form sits inside a panel the
        // reader has to open, and it REQUIRES a typed reason — three
        // deliberate steps already, and the household comes back on its own
        // if its composition changes.
        '/admin/fees/tarifs/ignorer' =>
            'reversible by « reprendre », and already behind an opened panel and a required reason',
        // « Demander une nouvelle copie » (#1966, D11): the form IS the
        // dialog its button opens — titled, saying what refusing does to
        // the booking, with a required reason and a « Refuser la copie et en
        // demander une nouvelle » button. A data-confirm on top would ask
        // twice. Its only form is _request_new_copy.html.twig.
        '/mes-locations/copie-refuser' =>
            'sits in its own confirmation dialog, which states the consequence and requires a reason',
    ];

    /**
     * A hidden `_csrf_token` field must be written by the `csrf_field()`
     * Twig function, never by interpolating a `csrf_token` *variable*.
     *
     * `csrf_token` is registered as a Twig *function* (TwigFactory), so
     * `{{ csrf_token }}` is not a call — it is a lookup for a variable of
     * that name. When the controller happens to put one in the render
     * context it works; when it forgets, `strict_variables` is off and the
     * field renders `value=""`. Nothing warns: the page looks perfect, and
     * every POST from it dies on the CSRF guard with « Votre session a
     * expiré. » The whole camps module shipped that way — twenty-four
     * fields, twelve templates, not one controller passing the variable,
     * so adding a camp was impossible.
     *
     * `{{ csrf_field() }}` is a real call that emits the entire input, so
     * it cannot depend on a context nothing enforces. The entries below
     * are the pre-existing variable-based fields; they work only because
     * their controller passes `csrf_token` today, which is exactly the
     * coupling this rule exists to stop spreading.
     *
     * @var array<string, int> template path => count of variable-based fields
     */
    private const CSRF_VARIABLE_ALLOWLIST = [
        'core/View/templates/auth/password_reset.html.twig' => 1,
        'core/View/templates/setup/index.html.twig' => 1,
        'core/View/templates/setup/token_gate.html.twig' => 1,
        'modules/gallery/views/album_form.html.twig' => 1,
        'modules/gallery/views/config.html.twig' => 1,
        'modules/news/views/detail.html.twig' => 1,
        'modules/news/views/editor.html.twig' => 1,
        'modules/news/views/response_edit.html.twig' => 1,
        'modules/registration/views/public.html.twig' => 2,
        'modules/retro/views/settings.html.twig' => 1,
    ];

    /**
     * design.md §7.5 — `alert()`, `confirm()` and `prompt()` are the one
     * surface of this site that is not this site. The native box renders
     * the origin above the sentence (« 127.0.0.1:8000 dit : »), labels its
     * buttons in the browser's language rather than the page's, and gives
     * « Supprimer définitivement cet album » exactly the same two grey
     * buttons as « Recréer les catégories par défaut ». On iOS it is a
     * system sheet that takes the whole screen.
     *
     * The site has one of each instead — `window.ScoutMagicToast.show()`,
     * `window.ScoutMagicConfirm.ask()` and `.prompt()`, all loaded on every
     * page by base.html.twig.
     *
     * There were 91 native calls when this rule landed. The list is now
     * EMPTY — not one alert(), confirm() or prompt() is left anywhere in
     * `public/assets/js/` or in a template — and it must stay so. The last
     * entries went as their templates' inline `<script>` blocks moved to
     * real files, which is also the only way they became testable at all.
     *
     * @var array<string, int> file path (repo-relative) => count
     */
    private const NATIVE_DIALOG_ALLOWLIST = [];

    /**
     * design.md §7.3 — the breadcrumb bar is the site's only back
     * affordance; « Retour » controls duplicate it (two stacked back
     * affordances on mobile) or, worse, exist only on pages whose
     * breadcrumb was never declared.
     *
     * Permanent exceptions, each with a reason:
     * - errors/403, errors/404, errors/constraint: error pages render
     *   outside any navigable hierarchy; « Retour à l'accueil » is the
     *   recovery action. (errors/constraint is the 409/400 a write the
     *   database refused produces — SECURITY.md § 35.)
     * - pwa/offline: the offline interstitial's Retour is history.back(),
     *   there is no server-side trail to stand in for it.
     * - document_viewer: the page the installed application gets INSTEAD
     *   of a file (issue #502) answers whatever route produced the file,
     *   a form's POST included; its only way back is the page the request
     *   came from, which no breadcrumb declared for that route can know.
     *
     * @var list<string> template paths allowed to keep a Retour control
     */
    private const BACK_BUTTON_EXCEPTIONS = [
        'core/View/templates/errors/403.html.twig',
        'core/View/templates/errors/404.html.twig',
        'core/View/templates/errors/constraint.html.twig',
        'core/View/templates/pwa/offline.html.twig',
        'core/View/templates/document_viewer.html.twig',
    ];

    /**
     * Violations that existed when the rule landed have all been migrated
     * into the breadcrumb trail (or reworded into a next-step label where
     * the link is forward-flow, e.g. « Se connecter » after a password
     * reset) — the list is empty and must stay so.
     *
     * @var array<string, int> template path => count
     */
    private const BACK_BUTTON_ALLOWLIST = [];

    /**
     * design.md §7.5 — FlashMessage's contract is success|error|warning.
     * 'danger' only renders by accident of the pass-through in
     * base.html.twig; any rendering evolution keyed on the documented
     * types (icons, ARIA roles) will silently miss these messages.
     *
     * @var array<string, int> PHP file => count of off-contract types
     */
    private const FLASH_TYPE_ALLOWLIST = [];

    /**
     * design.md §7.6 — every data `<table>` scrolls inside its own
     * wrapper; without one, the page body scrolls sideways on a phone
     * (the mass-mail list's « Destin… » column, cut at the viewport edge,
     * is the canonical screenshot). Email templates are exempt — mail
     * clients need plain tables.
     *
     * @var array<string, int> template path => unwrapped table count
     */
    private const UNWRAPPED_TABLE_ALLOWLIST = [];

    /**
     * design.md §7.6 — base.html.twig already renders
     * `<main class="container py-3">`; a view that opens another
     * `.container` doubles the gutters (≈24px lost on a 360px screen) and
     * gives its module a page width of its own.
     *
     * @var list<string> template paths still nesting a container
     */
    private const NESTED_CONTAINER_ALLOWLIST = [];

    /**
     * design.md §7.2 — touch sizing lives in app.css's `pointer: coarse`
     * block, never in an inline style: an inline `min-height:44px` beats
     * every stylesheet rule including the desktop restore, which is how
     * the site ended up with 44px buttons on desktop in exactly one
     * module. These patches exist because the coarse block misses `.btn`
     * (non-sm); they all go away when that is fixed.
     *
     * This list is a ratchet: it only ever shrinks. The five the old
     * selection component carried went with the file itself — its
     * replacements, select_bar and nav_rail, carry none, taking their
     * height from `.tap-target` in that same coarse block instead.
     *
     * @var array<string, int> template path => inline 44px patch count
     */
    private const INLINE_TOUCH_PATCH_ALLOWLIST = [
        'core/View/templates/base.html.twig' => 1,
        'core/View/templates/partials/nav.html.twig' => 3,
        'core/View/templates/partials/notification_dropdown.html.twig' => 1,
    ];

    /**
     * design.md §7.3 — module GET routes that render a page must declare
     * a breadcrumb; without one the bar collapses to a lone home icon,
     * which on mobile reads as a rendering defect. Endpoints that never
     * render a page (JSON, fragments, files, feeds, redirects) are listed
     * here permanently instead.
     *
     * @var list<string> route paths (module.json) that render no page
     */
    private const NON_PAGE_MODULE_ROUTES = [
        // JSON: the figures of the « Budget IA » card, which the page's
        // script redraws after saving the daily call cap (#1835).
        '/config/llm/budget',
        // JSON: the carpool organiser's event search (the core search
        // picker's endpoint) and the places of the events it retained.
        '/covoiturage/organiser/evenements',
        '/covoiturage/organiser/lieux',
        // JSON: the point of the address being typed (#642), and its camps
        // counterpart for the place forms (#1353), and the calendar event
        // dialog's map (#1894).
        '/covoiturage/organiser/adresse',
        '/chefs/camps/adresse',
        '/chefs/calendar/adresse',
        // JSON: the suggested departure times from the meeting point typed (#703).
        '/covoiturage/{id}/trajet',
        // Redirects: leaving for Meta's consent screen, and Meta's return,
        // which always lands back on « Réseaux sociaux ».
        '/config/reseaux-sociaux/{platform}/connecter',
        '/config/reseaux-sociaux/{platform}/retour',
        // The composed image Meta's servers fetch — a JPEG, never a page.
        '/partage/carte/{token}',
        // The same card at the durable address a Facebook link post
        // points at (issue #706, IT-04) — also a JPEG. Its PAGE,
        // `/partage/{token}`, declares a breadcrumb like any other.
        '/partage/{token}/carte.jpg',
        // The card a chief is about to publish, drawn for the composer's
        // <img> — by the communication once it exists, and by its source
        // before that, since « Partager » writes no row on opening.
        '/medias-sociaux/{id}/apercu',
        '/medias-sociaux/nouvelle/{kind}/{id}/apercu',
        // The card's BACKGROUND — the source's own photo, which the
        // browser draws the card from since issue #706, IT-02. The same
        // pairing as the two above, and bytes rather than a page for the
        // same reason.
        '/medias-sociaux/{id}/image',
        '/medias-sociaux/nouvelle/{kind}/{id}/image',
        // XLSX download of one Encadrement page's lists (#727), never a page.
        '/admin/leadership/{page}/export',
        // XLSX download of the fee-accuracy screen, never a page.
        '/admin/fees/tarifs/export',
        // XLSX download of one invoice's verification report, likewise.
        '/admin/fees/factures/{id}/export',
        // JSON: what the page of a mailing list redraws after a dialog
        // saved, and « Voir les destinataires ». Never a page — the list
        // page is the page.
        '/admin/listes-de-diffusion/lists/{id}/blocks',
        '/admin/listes-de-diffusion/lists/{id}/recipients',
        '/admin/locations/gestionnaire-recherche',
        '/admin/sos/transitions',
        '/calendar/feed/personal/{token}.ics',
        '/calendar/feed/unit/{token}.ics',
        '/calendar/feed/{token}.ics',
        // A shared document's stable address: a 302 to the current
        // version's /files/{id}, never a page.
        '/documents/{slug}',
        // JSON for the « Rattacher à » stay picker on the camps mail
        // screen — the twin of /finance/reconciliation/creances below,
        // never a page.
        '/chefs/camps/courrier/sejours',
        // JSON for the presences register's one search field — evenings
        // and animés at once, redrawn as somebody types, never a page.
        '/chefs/presences/recherche',
        // JSON for the families' « Absences » search (#1713) — meetings,
        // children and sections of the account, never a page.
        '/presences/absences/recherche',
        // XLSX download of a section's whole year of attendance — the
        // detail the screens summarise, never a page.
        '/chefs/presences/export',
        // JSON for « Rattacher à… » on the chief's courrier page — the
        // targets a module's own directory offers, never a page.
        '/courrier/cibles',
        // XLSX download of a campaign's lines — the file the filter
        // on screen selected, never a page.
        '/finance/campaigns/{id}/export',
        // The A4 sheet of payment labels to cut out, as a PDF — a
        // download like the export beside it, never a page.
        '/finance/campaigns/{id}/labels',
        // The PNG of one receivable's QR, fetched by a mail client.
        '/finance/qr/{id}/{token}',
        // JSON for the « Non imputés » receivable picker — the twin of
        // /finance/movements/search below, never a page.
        '/finance/reconciliation/creances',
        '/finance/movements/export',
        '/finance/movements/search',
        '/finance/movements/{id}/attachments',
        // JSON for « Créances liées » in a movement's details dialog —
        // the twin of the attachments call above, never a page.
        '/finance/movements/{id}/receivables',
        '/finance/receipts/search',
        '/finance/receipts/{id}/movements',
        '/gallery/media/{media_id}/download',
        '/gallery/media/{media_id}/{size}',
        '/gallery/{id}/download',
        // A rental asset's photo rendition (issue #1891) — an image, never a page.
        '/locations/{slug}/galerie/media/{media_id}/{size}',
        '/groups/{id}/feed',
        '/groups/{id}/media-status',
        '/groups/{id}/member-search',
        // The request list as a spreadsheet download — no page, no
        // breadcrumb, same shape as /news/{id}/form/responses/export.
        '/config/inscriptions/export',
        '/groups/{id}/mention-search',
        '/groups/{id}/posts/{postId}/reactions',
        '/groups/{id}/posts/{postId}/replies',
        '/groups/{id}/posts/{postId}/seen-by',
        '/groups/{id}/replies/{replyId}/reactions',
        '/locations/suivi/{id}/{token}/calendrier.ics',
        // The booking's old « Courrier » address (#1966, D8): a 301 to
        // « Messages », never a page.
        '/mes-locations/{slug}/reservations/{id}/courrier',
        // The contract signed by both parties, downloaded by the renter
        // from their tracking page (#708, IT-16) — a PDF, no page.
        '/locations/suivi/{id}/{token}/contrat-signe.pdf',
        '/locations/suivi/{id}/{token}/contrat.pdf',
        '/locations/{slug}/apercu',
        // The blank inventory checklist to print (#989, lot F) — a PDF
        // made on request, no page.
        '/mes-locations/{slug}/reservations/{id}/etat-des-lieux/liste.pdf',
        // A signed copy as it will be countersigned (#1532) — a redirect
        // to its review copy under /files/{id}, no page.
        '/mes-locations/{slug}/reservations/{id}/copie-signee/{documentId}',
        // The PDF flattening Web Worker's script, served with its own
        // Content-Security-Policy (#1955) — JavaScript, no page.
        '/mes-locations/aplatissement-pdf.js',
        // The contact group dialog's JSON contacts, and its two XLSX
        // downloads — the group's file and the empty template.
        '/admin/listes-de-diffusion/contact-groups/{id}/contacts',
        '/admin/listes-de-diffusion/contact-groups/{id}/export',
        '/admin/listes-de-diffusion/contact-groups/template',
        '/mass-mail/audiences/{id}',
        '/mass-mail/{id}/merge-preview',
        // How many people the send would reach, asked from the send
        // dialog just before the confirmation — JSON, no page.
        '/mass-mail/{id}/recipient-count',
        '/news/{id}/form/responses/export',
        // « Ajouter une réponse » (issue #2201): the dialog's HTML fragment and
        // the JSON of its account search.
        '/news/{id}/form/responses/manual/fields',
        '/news/{id}/form/responses/manual/accounts',
        '/news/{id}/poster',
        // The PNG of one ticket's QR, fetched by a mail client — the twin
        // of /finance/qr/{id}/{token} above, and the only public route
        // the ticketing feature has.
        '/news/qr/{reference}/{token}',
        // The door screen's three endpoints: JSON for the event search
        // and for what a scan resolves to, and the A4 list of expected
        // attendees as a PDF download. None of them renders a page.
        '/news/scan/events',
        '/news/scan/{form_id}/lookup',
        '/news/scan/{form_id}/liste',
        '/r/{token}/poll',
        '/r/{token}/qr',
        '/support-dashboard/export',
        // The probes of one ticket's installation as a text file, headers
        // and all — a download beside the diagnostic archive, never a
        // page (Modules\SupportDashboard\Service\MailProbeReport).
        // The composed dossier and the probes report are both
        // downloads, never pages.
        '/support-dashboard/tickets/{id}/dossier',
        '/support-dashboard/tickets/{id}/sondes',
        // Dialog-body fragment fetched on click (views/partials/
        // detail.html.twig does not extend base) — never a full page.
        '/support-dashboard/installations/{id}',
        // Throws, deliberately (Modules\TestTools\Controller\
        // TestToolsController::provokeUncaughtError) — the one route that
        // renders no page of its own by construction: what a visitor gets
        // is Core\Http\ErrorHandler's fixed 500 page, which carries no
        // breadcrumb because it carries no application chrome at all.
        '/test-tools/uncaught-error',
        // The printable trombinoscope as a PDF download — the directory
        // page and one page per section, produced from the page it hangs
        // off. A file, never a page (ARCHITECTURE.md §8.92).
        '/trombinoscope/pdf',
    ];

    /**
     * design.md §7.3 — a breadcrumb `parents` entry only renders as a
     * live control when it exactly matches a menu label; anything else is
     * inert grey text. Dynamic menu entries (MenuEntryProvider) are legal
     * targets too.
     *
     * @var list<string> parent labels accepted besides MenuBuilder's
     */
    private const EXTRA_ALLOWED_PARENT_LABELS = [];

    /** Menu labels a `parents` entry can point at (MenuBuilder::MENUS). */
    private const MENU_LABELS = [
        'Notre unité',
        'Espace membres',
        'Espace animateurs',
        "Espace chefs d'U",
        'Configuration',
    ];

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> repo-relative template paths */
    private static function templates(): array
    {
        $root = self::repoRoot();
        $paths = [];
        foreach (['core/View/templates', 'modules'] as $base) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->getExtension() !== 'twig') {
                    continue;
                }
                $rel = str_replace($root . '/', '', $file->getPathname());
                if ($base === 'modules' && !str_contains($rel, '/views/')) {
                    continue;
                }
                $paths[] = $rel;
            }
        }
        sort($paths);

        return $paths;
    }

    private static function templateSource(string $rel): string
    {
        $source = file_get_contents(self::repoRoot() . '/' . $rel);
        self::assertIsString($source, $rel);

        // Twig comments regularly *document* the anti-patterns these rules
        // hunt (base.html.twig explains the on*= trap at length) — never
        // count documentation as a violation.
        return (string) preg_replace('/\{#.*?#\}/s', '', $source);
    }

    private static function isEmailTemplate(string $rel): bool
    {
        return str_contains($rel, '/email/') || str_contains($rel, '/emails/');
    }

    /**
     * A template rendered into a PDF rather than into a page — the
     * `views/pdf/` (or `templates/pdf/`) convention, the printed sibling
     * of `/email/` above.
     *
     * The page conventions are about a browser: a viewport that can be
     * narrower than the content, a stylesheet that ships Bootstrap, a
     * visitor who scrolls. None of that reaches dompdf, which lays out a
     * fixed sheet of paper against a stylesheet the generating service
     * hands it. Wrapping a printed grid in `.table-responsive` would name
     * a class the document does not carry, to obtain an overflow
     * behaviour paper does not have.
     */
    private static function isPdfTemplate(string $rel): bool
    {
        return str_contains($rel, '/pdf/');
    }

    /**
     * Both-ways comparison: new violations fail, fixed-but-still-listed
     * entries fail too, so the allowlists only ever shrink.
     *
     * @param array<string, int> $found
     * @param array<string, int> $allowlist
     */
    private static function assertMatchesAllowlist(array $found, array $allowlist, string $rule): void
    {
        ksort($found);
        $messages = [];
        foreach ($found as $file => $count) {
            $allowed = $allowlist[$file] ?? 0;
            if ($count > $allowed) {
                $messages[] = "$file has $count (allowlist: $allowed)";
            }
        }
        foreach ($allowlist as $file => $allowed) {
            if (($found[$file] ?? 0) < $allowed) {
                $messages[] = "$file is listed for $allowed but now has " . ($found[$file] ?? 0)
                    . ' — shrink the allowlist to keep the ratchet honest';
            }
        }
        self::assertSame([], $messages, "$rule (see design.md §7):\n" . implode("\n", $messages));
    }

    /**
     * A horizontal form aligns the BOTTOMS of its columns, not its
     * controls — so anything rendered below one field pushes that field's
     * control up and leaves it out of line with the one beside it.
     *
     * Reported from « Rapprochement > Non imputés », where the Créance
     * input sat visibly higher than the Montant input: the first carried
     * a help text and the second did not. Two other pages had the same
     * defect in its milder form, a submit button sitting lower than the
     * input it belongs to.
     *
     * The fix is never CSS, and that is why this is a test rather than a
     * rule in a stylesheet: the explanation belongs under the FORM, where
     * it describes the whole gesture, and not under one of its fields.
     * Nothing below a control, and the alignment takes care of itself.
     */
    public function testAnInlineFormPutsNoHelpTextUnderOneOfItsFields(): void
    {
        $found = [];

        foreach (self::templates() as $rel) {
            $lines = preg_split('/\R/', self::templateSource($rel)) ?: [];
            foreach ($lines as $index => $line) {
                if (!str_contains($line, 'align-items-end')) {
                    continue;
                }

                // The `include` that follows a row opener, as far as its
                // own closing `%}` — long enough for the longest field
                // declaration in the corpus, short enough not to reach
                // the next form.
                $window = implode("\n", array_slice($lines, $index, 45));
                if (preg_match('/help:\s*[\'"]/', $window) === 1) {
                    $found[$rel] = ($found[$rel] ?? 0) + 1;
                }
            }
        }

        self::assertMatchesAllowlist(
            $found,
            [],
            'A `row align-items-end` aligns column bottoms, so a help text under one field '
                . 'lifts its control out of line with the next one — put the sentence under the form'
        );
    }

    public function testNoInlineEventHandlerAttributes(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = preg_match_all(
                '/\son(?:submit|click|change|load|input|keyup|keydown|focus|blur|mouseover)\s*=/i',
                self::templateSource($rel)
            );
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist($found, self::INLINE_HANDLER_ALLOWLIST, 'Inline on*= handlers are dead under the CSP — use data-confirm or a script file');
    }

    public function testDataConfirmOnlyOnForms(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = 0;
            preg_match_all('/<(\w+)([^>]*?)\bdata-confirm\s*=/', self::templateSource($rel), $m, PREG_SET_ORDER);
            foreach ($m as [, $tag, $attributes]) {
                // A submit button is read too, when its form has no
                // data-confirm of its own (confirm.js, design.md §7.5).
                $isSubmitButton = strtolower($tag) === 'button'
                    && preg_match('/\btype\s*=\s*"submit"/i', $attributes) === 1;
                if (strtolower($tag) !== 'form' && !$isSubmitButton) {
                    $count++;
                }
            }
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist($found, self::DATA_CONFIRM_ALLOWLIST, 'data-confirm is read on the <form> or its submit button only; anywhere else it is silently inert');
    }

    /**
     * Every destructive POST asks before it happens (design.md §7.5).
     *
     * **The rule existed and nothing enforced it.**
     * {@see testDataConfirmOnlyOnForms()} checks that a `data-confirm` is
     * in the one place the handler reads; it never asked whether a
     * destructive form carries one at all. So « Refuser » on a
     * registration request had no dialog while « Remettre en attente », on
     * the same row, had one — the harmless gesture guarded and the one
     * that costs a child their place not (#485).
     *
     * **It reads the form's own address**, which is what makes it
     * mechanical and also what bounds it: an action whose URL does not say
     * what it does escapes this, and `/config/support/ticket/archive` —
     * which sends an archive rather than archiving anything — shows the
     * other side of the same coin. {@see ASKS_NOTHING} carries that one as
     * an exception with its reason, and the list is to be re-read whenever
     * a route is added.
     *
     * A gesture driven from JavaScript is out of reach here, the attribute
     * being delegated from a `<form>`; those ask with
     * `window.ScoutMagicConfirm.ask()`, and `tests/js/` covers them.
     */
    /**
     * Undo-looking addresses that ask ANYWAY, and must.
     *
     * Found by the reader above on its first run, which is the argument for
     * having written it: « reprendre » carries two opposite meanings in
     * this repository. On `/admin/fees/tarifs/reprendre` it undoes an
     * « ignorer » and loses nothing. On an attestation batch it RETRACTS
     * the batch — the published documents are deleted, and the message the
     * dialog shows says so in as many words. The address is the same verb;
     * the action is its opposite.
     *
     * The same blindness `ASKS_NOTHING` carries, in the other direction,
     * and named for the same reason: an exception is a decision taken out
     * loud, not a verb quietly dropped from a pattern — dropping
     * « reprendre » would have left the harmless one unguarded too.
     */
    private const UNDO_THAT_STILL_ASKS = [
        // The maintainer explicitly requires a single consent confirmation
        // for restoring future mail across an address's uses (#1032/#1049, design.md §7.5).
        '/members/{{ member.memberYearId }}/emails/{{ row.id }}/restore-group-mail' =>
            'restores future group mail for the same address across members and contact groups',
        '/admin/listes-de-diffusion/adresses/reactivate' =>
            'the admin restores the address everywhere at its holder\'s explicit request',

        '/admin/attestations/{{ batch.id }}/reprendre' =>
            'takes a batch back, DELETING the published documents; « reprendre » is retract here, not undo',
    ];

    public function testNoUndoAsksForConfirmation(): void
    {
        $asking = [];
        $seen = 0;

        foreach (self::templates() as $rel) {
            preg_match_all('/<form\b[^>]*>/i', self::templateSource($rel), $forms);
            foreach ($forms[0] as $tag) {
                if (!self::isAPostForm($tag)) {
                    continue;
                }
                $url = self::actionOf($tag);
                if ($url === null || preg_match(self::UNDOES_SOMETHING, $url) !== 1) {
                    continue;
                }
                // An address can carry both halves — « unarchive » holds
                // « archive ». The destructive rule wins there, because
                // what such a form does is not decided by this reader.
                if (preg_match(self::DESTRUCTIVE_ACTION, $url) === 1
                    || preg_match(self::SENDS_AN_EMAIL, $url) === 1
                ) {
                    continue;
                }

                $seen++;
                if (self::asksFirst($tag) && !array_key_exists($url, self::UNDO_THAT_STILL_ASKS)) {
                    $asking[] = $rel . ' — ' . $url;
                }
            }
        }

        sort($asking);
        $this->assertSame(
            [],
            $asking,
            "An action that UNDOES another does not ask (design.md §7.5): nothing is lost, and a\n"
                . "dialog on it teaches the reader to dismiss the ones that matter.\n"
                . "Remove the `data-confirm`, or say in design.md why this one is different.\n\n"
                . implode("\n", $asking)
        );

        // The floor, for the same reason as its sibling's: an empty list
        // satisfies `assertSame([], …)` perfectly, and a reader that has
        // stopped recognising undo forms produces one.
        $this->assertGreaterThanOrEqual(
            4,
            $seen,
            'the scan finds almost no undo form, so the rule above was checked against nothing'
        );

        // And every exception must still BE one: an entry whose form has
        // since DROPPED its dialog is stale, and would then answer for a
        // rule that is being followed by accident.
        $stale = [];
        foreach (array_keys(self::UNDO_THAT_STILL_ASKS) as $url) {
            $found = false;
            foreach (self::templates() as $rel) {
                preg_match_all('/<form\\b[^>]*>/i', self::templateSource($rel), $forms);
                foreach ($forms[0] as $tag) {
                    if (self::actionOf($tag) === $url && self::asksFirst($tag)) {
                        $found = true;
                    }
                }
            }
            if (!$found) {
                $stale[] = $url;
            }
        }
        $this->assertSame(
            [],
            $stale,
            'these exceptions no longer name a form that asks, so they cover nothing: ' . implode(', ', $stale)
        );
    }

    /**
     * Both readers, on literal tags — because a sweep that reports an empty
     * list proves nothing about what it can recognise.
     */
    public function testTheUndoReaderRecognisesBothDirections(): void
    {
        $undo = '<form method="post" action="/config/inscriptions/demandes/7/revert">';
        $undoAsking = '<form method="post" action="/config/inscriptions/demandes/7/revert" data-confirm="Sûr ?">';
        $notUndo = '<form method="post" action="/config/inscriptions/demandes/7/refuse" data-confirm="Sûr ?">';

        $this->assertSame(1, preg_match(self::UNDOES_SOMETHING, self::actionOf($undo) ?? ''));
        $this->assertFalse(self::asksFirst($undo), 'the reader must see that this one asks nothing');
        $this->assertTrue(self::asksFirst($undoAsking), 'and that this one asks');
        $this->assertSame(
            0,
            preg_match(self::UNDOES_SOMETHING, self::actionOf($notUndo) ?? ''),
            'refusing is not undoing, so the destructive rule keeps it'
        );
        // The verb has to be its own segment here too — and the fixture
        // has to be one where that MATTERS.
        //
        // The first version of this assertion used
        // `/config/reinscription/relances-envoyees`, copied from the
        // `SENDS_AN_EMAIL` fixture two methods up, where it earns its
        // place because that address really does contain « relance ». It
        // contains none of the eleven undo verbs, so it scored 0 whether
        // the segment anchors were there or not: an assertion that could
        // not fail, in the file that hunts them.
        //
        // These three do contain a verb, and are rejected only BY the
        // anchors — which the second assertion of each pair proves, rather
        // than leaving the reader to trust the first.
        foreach (['/admin/members/reverted', '/admin/prereverted', '/admin/journal/restored-items'] as $url) {
            $this->assertSame(
                0,
                preg_match(self::UNDOES_SOMETHING, $url),
                "« {$url} » carries an undo verb that is not its own segment, so it is not an undo"
            );
            $this->assertSame(
                1,
                preg_match('/(revert|restore)/i', $url),
                "and the verb IS in « {$url} » — without that, the assertion above would pass for nothing"
            );
        }
    }

    public function testEveryDestructivePostFormAsksFirst(): void
    {
        $missing = [];

        foreach (self::templates() as $rel) {
            preg_match_all('/<form\b[^>]*>/i', self::templateSource($rel), $forms);
            foreach ($forms[0] as $tag) {
                if (!self::isAPostForm($tag)) {
                    continue;
                }
                $url = self::actionOf($tag);
                if ($url === null) {
                    continue;
                }

                $destructive = preg_match(self::DESTRUCTIVE_ACTION, $url) === 1
                    || preg_match(self::SENDS_AN_EMAIL, $url) === 1;
                if (!$destructive || self::asksFirst($tag)) {
                    continue;
                }
                if (array_key_exists($url, self::ASKS_NOTHING)) {
                    continue;
                }

                $missing[] = $rel . ' — ' . $url;
            }
        }

        sort($missing);
        $this->assertSame(
            [],
            $missing,
            "A POST that deletes, removes, refuses, revokes, archives, withdraws or sends an e-mail to\n"
                . "somebody else asks first, with `data-confirm` on the <form> (design.md §7.5).\n"
                . "If it genuinely must not ask, add its address to ASKS_NOTHING with the reason — the\n"
                . "exception is a decision to take out loud, not a silent omission.\n\n"
                . implode("\n", $missing)
        );

        // A floor under the scan, for the reason every allowlist in this
        // file carries one: `assertSame([], …)` is perfectly satisfied by a
        // reader that has stopped recognising forms.
        $seen = 0;
        foreach (self::templates() as $rel) {
            preg_match_all('/<form\b[^>]*>/i', self::templateSource($rel), $forms);
            foreach ($forms[0] as $tag) {
                if (self::isAPostForm($tag) && self::actionOf($tag) !== null) {
                    $seen++;
                }
            }
        }
        $this->assertGreaterThanOrEqual(
            200,
            $seen,
            'the scan finds far fewer POST forms than this repository holds, so the rule above was '
                . 'checked against almost nothing'
        );

        // And every exception must still BE one.
        //
        // **Matching the address was not enough**, which a reviewer had to
        // point out: a form that has since GROWN a dialog still carries its
        // address, so its exception stayed valid — and removing that dialog
        // later would then pass unnoticed, the exception answering for it.
        // An exception is stale the moment the form it names asks first,
        // exactly as much as when the form is gone.
        $stale = [];
        foreach (self::ASKS_NOTHING as $url => $reason) {
            $found = false;
            foreach (self::templates() as $rel) {
                preg_match_all('/<form\b[^>]*>/i', self::templateSource($rel), $forms);
                foreach ($forms[0] as $tag) {
                    if (
                        self::isAPostForm($tag)
                        && self::actionOf($tag) === $url
                        && !self::asksFirst($tag)
                    ) {
                        $found = true;

                        break 2;
                    }
                }
            }
            if (!$found) {
                $stale[] = $url;
            }
        }
        $this->assertSame([], $stale, 'an exception naming a form no template holds any more: ' . implode(', ', $stale));
    }

    public function testCsrfFieldsComeFromTheFunctionNotAVariable(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = preg_match_all(
                '/name="_csrf_token"[^>]*value="\{\{\s*csrf_token\s*\}\}"/',
                self::templateSource($rel)
            );
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist(
            $found,
            self::CSRF_VARIABLE_ALLOWLIST,
            'A _csrf_token field must come from csrf_field(); {{ csrf_token }} is a variable lookup that renders empty '
                . 'whenever the controller forgets it, and every POST then fails the CSRF guard'
        );
    }

    /**
     * One spelling of the call, everywhere: `{{ csrf_field()|raw }}`.
     *
     * The two forms are functionally identical — the function is
     * registered with `['is_safe' => ['html']]` (Core\View\TwigFactory), so
     * `|raw` is a no-op — and that is exactly why this is worth pinning
     * rather than leaving to taste: nothing breaks when the two drift
     * apart, so they drift. The filter is the documented form
     * (docs/module-development.md § CSRF token in a form) for a reason that
     * survives the no-op: someone auditing which templates emit raw HTML
     * greps for `|raw`, and a call site without it is one the grep misses.
     */
    public function testCsrfFieldIsAlwaysWrittenWithTheRawFilter(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = preg_match_all(
                '/csrf_field\(\)\s*(?!\|\s*raw)/',
                self::templateSource($rel)
            );
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist(
            $found,
            [],
            'csrf_field() is written {{ csrf_field()|raw }} — one form everywhere, so a |raw audit finds every '
                . 'template that emits raw HTML, including the ones that are safe by construction'
        );
    }

    public function testNoNativeBrowserDialogs(): void
    {
        $found = [];

        foreach (self::templates() as $rel) {
            $inline = '';
            preg_match_all('~<script[^>]*>(.*?)</script>~s', self::templateSource($rel), $blocks);
            foreach ($blocks[1] as $block) {
                $inline .= "\n" . $block;
            }
            $count = self::countNativeDialogCalls($inline);
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }

        foreach (glob(self::repoRoot() . '/public/assets/js/*.js') ?: [] as $path) {
            $count = self::countNativeDialogCalls((string) file_get_contents($path));
            if ($count > 0) {
                $found[str_replace(self::repoRoot() . '/', '', $path)] = $count;
            }
        }

        self::assertMatchesAllowlist(
            $found,
            self::NATIVE_DIALOG_ALLOWLIST,
            'Use ScoutMagicToast.show() / ScoutMagicConfirm.ask() / .prompt() — never the browser\'s own box'
        );
    }

    /**
     * design.md §7.5 — behaviour lives in `public/assets/js/`, never in a
     * template's own `<script>` block.
     *
     * A template is the one place JavaScript cannot be tested: Vitest
     * imports files, not Twig output, so an inline block is invisible to
     * the suite by construction — and every copy of a shared behaviour
     * this chantier found (the `data-confirm` handler, three PDF
     * thumbnail fallbacks, three « click a row to see its detail »
     * handlers) was living in one. Inline blocks also carry a CSP nonce
     * and interpolate server values into a script body, where a value
     * containing `</script` ends the block mid-statement.
     *
     * Two shapes stay legitimate and are NOT counted:
     * - `<script src=…>`, which is the point;
     * - `<script type="application/json">` data islands, read with
     *   `ScoutMagicApi.pageData()` — data to the parser, not code.
     *
     * There were 26 templates with real inline blocks when this rule
     * landed. The list below is what is left, each with a reason no file
     * could serve.
     *
     * @var array<string, int> template path => count of inline blocks
     */
    private const INLINE_SCRIPT_ALLOWLIST = [
        // The three blocks base.html.twig cannot move out:
        //  - the anti-FOUC theme bootstrap, which MUST run synchronously
        //    before the first paint (a deferred file paints light, then
        //    flips to dark in front of the visitor);
        //  - the service-worker registration, whose URL carries the Twig
        //    `app_version` and `pwa_icon_version` cache busters;
        //  - `offline-config-data` is a JSON island and is not counted.
        'core/View/templates/base.html.twig' => 2,
        // The one page that may not load a file: it renders WHILE the new
        // file tree is being copied over the live one, so `/assets/js/…`
        // can be missing or half-written at that exact moment. Its whole
        // behaviour is one `setTimeout(reload)`, replacing a
        // `<meta http-equiv="refresh">` that took the back button with it
        // and interrupted a screen reader every ten seconds
        // (Sonar Web:MetaRefreshCheck). A visitor without scripting has
        // the manual link beside it.
        'core/View/templates/maintenance/in_progress.html.twig' => 1,
    ];

    public function testBehaviourLivesInFilesNotInTemplates(): void
    {
        $found = [];

        foreach (self::templates() as $rel) {
            $count = 0;
            preg_match_all('~<script\b([^>]*)>(.*?)</script~s', self::templateSource($rel), $blocks, PREG_SET_ORDER);
            foreach ($blocks as $block) {
                // A data block is no behaviour: a JSON island, or the
                // schema.org JSON-LD of a page (Core\Seo\StructuredData, #2191).
                if (str_contains($block[1], 'src=') || str_contains($block[1], 'application/json')
                    || str_contains($block[1], 'application/ld+json')
                ) {
                    continue;
                }
                if (trim($block[2]) === '') {
                    continue;
                }
                $count++;
            }
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }

        self::assertMatchesAllowlist(
            $found,
            self::INLINE_SCRIPT_ALLOWLIST,
            'Behaviour belongs in public/assets/js/ (a spec can import a file, never a Twig block);'
            . ' server data belongs in a <script type="application/json"> island'
        );
    }

    /**
     * Counts real `alert(...)`/`confirm(...)`/`prompt(...)` CALLS in a
     * chunk of JavaScript.
     *
     * Comments are stripped first: half the files that use the shared
     * dialogs explain in prose which native box they replaced, and
     * counting that documentation as a violation would punish exactly the
     * files that fixed the problem. The `//` strip skips `://` so a URL in
     * a string does not swallow the rest of its line. A `function
     * prompt(...)` DECLARATION is not a call — confirm.js defines one.
     */
    private static function countNativeDialogCalls(string $js): int
    {
        $js = (string) preg_replace('~/\*.*?\*/~s', '', $js);
        $js = (string) preg_replace('~(?<!:)//[^\n]*~', '', $js);

        return preg_match_all(
            '~(?<![\w.$])(?<!function\s)(?:window\.)?(?:alert|confirm|prompt)\s*\(~',
            $js
        );
    }

    public function testBreadcrumbIsTheOnlyBackAffordance(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            if (in_array($rel, self::BACK_BUTTON_EXCEPTIONS, true)) {
                continue;
            }
            $count = preg_match_all(
                '/<(?:a|button)\b[^>]*>\s*(?:<i\b[^>]*><\/i>\s*|&laquo;\s*|«\s*)*Retour\b/u',
                self::templateSource($rel)
            );
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist($found, self::BACK_BUTTON_ALLOWLIST, 'No « Retour » controls — the destination belongs in the breadcrumb (or reword a forward-flow link as its next step)');
    }

    public function testFlashTypesStayOnContract(): void
    {
        $root = self::repoRoot();
        $found = [];
        foreach (['core', 'modules', 'public'] as $base) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all("/FlashMessage::set\\(\\s*'(\\w+)'/", $source, $m);
                $count = 0;
                foreach ($m[1] as $type) {
                    if (!in_array($type, ['success', 'error', 'warning'], true)) {
                        $count++;
                    }
                }
                if ($count > 0) {
                    $found[str_replace($root . '/', '', $file->getPathname())] = $count;
                }
            }
        }
        self::assertMatchesAllowlist($found, self::FLASH_TYPE_ALLOWLIST, "FlashMessage types are success|error|warning — 'danger' only renders by accident");
    }

    public function testTablesAreWrappedAgainstHorizontalOverflow(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            if (self::isEmailTemplate($rel) || self::isPdfTemplate($rel)) {
                continue;
            }
            $source = self::templateSource($rel);
            $count = 0;
            foreach (self::pregOffsets('/<table\b/', $source) as $offset) {
                $before = substr($source, max(0, $offset - 300), min(300, $offset));
                if (
                    !str_contains($before, 'table-responsive')
                    && !str_contains($before, 'overflow-x')
                    && !str_contains($before, 'grid-wrapper')
                ) {
                    $count++;
                }
            }
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist($found, self::UNWRAPPED_TABLE_ALLOWLIST, 'Every <table> scrolls inside its own wrapper (.table-responsive)');
    }

    public function testViewsDoNotNestAContainer(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $source = self::templateSource($rel);
            if (!preg_match('/\{%\s*extends\s+[\'"](?:@\w+\/)?base\.html\.twig[\'"]/', $source)) {
                continue;
            }
            if (preg_match('/class="[^"]*(?<![-\w])container(?![-\w])/', $source)) {
                $found[$rel] = 1;
            }
        }
        $allow = array_fill_keys(self::NESTED_CONTAINER_ALLOWLIST, 1);
        self::assertMatchesAllowlist($found, $allow, 'base.html.twig already renders <main class="container"> — use a page width class, never a nested container');
    }

    /**
     * **Two page widths, medium and wide, and nothing narrower** (design.md
     * §7.6, issue #471). A 560px column made form pages look different
     * from every page beside them for no reason a visitor could see, and
     * the unit asked for none — so a width class is one of the two the
     * stylesheet defines, and the retired one cannot come back by copying
     * an old view.
     */
    public function testNoPageUsesTheRetiredNarrowWidth(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = preg_match_all('/class="[^"]*(?<![-\w])page-narrow(?![-\w])/', self::templateSource($rel));
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertSame([], $found, 'A page width is page-medium or page-wide (design.md §7.6, issue #471)');

        $css = (string) file_get_contents(self::repoRoot() . '/public/assets/css/app.css');
        self::assertStringNotContainsString('page-narrow', $css, 'The narrow page tier is retired (issue #471)');
        self::assertStringContainsString('.page-medium', $css);
        self::assertStringContainsString('.page-wide', $css);
    }

    /**
     * **A page's title sits in its page's column** (issue #471). A view
     * that includes `page_header` before opening its `page-medium` or
     * `page-wide` column puts the <h1> at the container's left edge and
     * everything under it 230px further in — the misalignment the ticket
     * reported. The header goes inside the column, or in a column of the
     * same width of its own when the column is the form itself.
     */
    public function testThePageHeaderSitsInsideThePageWidthColumn(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $source = self::templateSource($rel);
            $header = strpos($source, 'partials/page_header.html.twig');
            if ($header === false
                || !preg_match('/class="[^"]*(?<![-\w])page-(?:medium|wide)(?![-\w])/', $source, $match, PREG_OFFSET_CAPTURE)
            ) {
                continue;
            }
            if ($header < $match[0][1]) {
                $found[$rel] = 1;
            }
        }
        self::assertSame([], $found, 'Open the page-medium/page-wide column before the page_header include (issue #471)');
    }

    /**
     * The 44px comfort goal lives inside `app.css`'s
     * `@media (pointer: coarse)` block, and nowhere else in that file.
     *
     * AGENTS.md § Touch targets calls it « a comfort goal for small
     * controls … handled centrally in `app.css`'s `pointer: coarse`
     * block — never a universal minimum ». A 44px declaration at file
     * scope is exactly that universal minimum: it inflates the control
     * for a mouse too, where WCAG 2.2 AA asks 24×24 and Bootstrap's own
     * 38px already passes, and the `pointer: fine` restore under the
     * block cannot undo a rule it does not know about.
     *
     * The sibling test below bans the same patch in templates. Nothing
     * banned it in the stylesheet, and `.contributed-action-icon` was
     * appended to the end of the file with an unconditional 44px pair —
     * caught in review on the pull request for issue #706, IT-01.
     *
     * The block is located by counting braces, not by what surrounds it
     * in the text, so moving it or adding another `@media` beside it
     * cannot quietly switch this off.
     */
    public function testThe44pxGoalStaysInsideThePointerCoarseBlock(): void
    {
        $css = (string) file_get_contents(self::repoRoot() . '/public/assets/css/app.css');
        // The comments discuss 44px constantly to explain it; only
        // declarations matter here.
        $code = (string) preg_replace('#/\*.*?\*/#s', '', $css);

        $start = strpos($code, '@media (pointer: coarse)');
        self::assertNotFalse($start, 'app.css no longer has a pointer:coarse block');
        $open = strpos($code, '{', (int) $start);
        self::assertNotFalse($open);

        $depth = 0;
        $end = null;
        for ($i = (int) $open, $len = strlen($code); $i < $len; $i++) {
            if ($code[$i] === '{') {
                $depth++;
            } elseif ($code[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        self::assertNotNull($end, 'the pointer:coarse block is never closed');

        $outside = [];
        if (preg_match_all('/min-(?:width|height):\s*44px/', $code, $hits, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($hits[0] as $hit) {
                if ($hit[1] < (int) $open || $hit[1] > (int) $end) {
                    $outside[] = $hit[0];
                }
            }
        }

        self::assertSame(
            [],
            $outside,
            'A 44px touch target belongs inside app.css\'s @media (pointer: coarse) block.'
            . ' At file scope it is a universal minimum, which AGENTS.md § Touch targets'
            . ' forbids, and the pointer:fine restore cannot undo it.'
        );
    }

    /**
     * `data-submit-lock` belongs to a form that POSTS AND NAVIGATES, and
     * to no other kind. It says « Envoi en cours… », locks the button
     * and never unlocks on a timer, because the page it sits on is about
     * to be replaced — success and refusal both end in a new page, and
     * `pageshow` covers the one way back.
     *
     * A form the page intercepts and sends with `fetch` breaks every one
     * of those assumptions. The lock's listener is bound to the form and
     * fires at the target; an interceptor bound to an ancestor fires
     * later, in the bubble phase, and calls `preventDefault()` before
     * starting its request. All the lock can read afterwards is
     * `defaultPrevented`, which says « somebody stopped the browser from
     * sending this » and cannot tell a refusal apart from a request
     * already in flight. Releasing the button there re-opens the double
     * submit the file exists to close; holding it would strand a button
     * on a page that never goes away.
     *
     * One rental form is posted by the browser alone, with no script on
     * its page: the public request, which takes the lock (issue #2217).
     *
     * So: every form under `[data-rental-booking]` is sent by
     * `rental-booking.js`, and none of them may carry the attribute.
     * `api.withDisabled` already holds the submit button for the life of
     * the request. Caught in review on the pull request for issue #756,
     * where the one form below had opted in.
     */
    public function testNoAsyncFormOptsIntoTheSubmitLock(): void
    {
        // Every template whose forms a script sends or rewrites before
        // the browser posts them. Widened past `rental/` in issue #706,
        // IT-02, when the social composer joined them: the rule was never
        // about the rental module, only discovered there.
        $intercepted = [
            'modules/rental/views/',
            'modules/social/views/communications/edit.html.twig',
        ];

        $postedByTheBrowser = ['modules/rental/views/public/request.html.twig'];

        $offenders = [];
        foreach (self::templates() as $rel) {
            $covered = false;
            foreach ($intercepted as $prefix) {
                $covered = $covered || str_starts_with($rel, $prefix);
            }
            if (!$covered || in_array($rel, $postedByTheBrowser, true)) {
                continue;
            }
            $source = self::templateSource($rel);
            // Attribute uses only — a `{# … #}` comment saying why a form
            // does NOT take it is the point of this rule, not a breach.
            foreach (preg_split('/\R/', $source) ?: [] as $number => $line) {
                if (preg_match('/\{#/', $line) === 1) {
                    continue;
                }
                if (preg_match('/\bdata-submit-lock\b/', $line) === 1) {
                    $offenders[] = $rel . ':' . ($number + 1);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'A form a script sends or rewrites must not carry data-submit-lock: the lock cannot'
            . ' tell a refusal from a request in flight, and its deferred unlock reads'
            . ' `defaultPrevented` — so it GIVES THE BUTTON BACK to a script that prevented the'
            . ' default on purpose. The rental forms are guarded by api.withDisabled; the social'
            . ' composer holds its publish button itself (social-composer.js), because there a'
            . ' second tap is a second public post.'
        );
    }

    /**
     * A checkbox and the first line of its label line up, centrally
     * (issue #706, IT-02).
     *
     * The chantier's words: « Aujourd'hui le texte est plus bas que la
     * case ». The cause is structural — Bootstrap FLOATS
     * `.form-check-input` to the top of the block, while the label's line
     * box is made taller than its text by the Bootstrap Icons glyph
     * inside it, so the text sits lower and the two drift apart.
     *
     * Pinned here for the same reason as the rule below: the fix belongs
     * in `app.css`, where `pointer: coarse` and the rest of the shared
     * behaviour lives, and a margin sprinkled on a template would drift
     * again the day a label has no icon.
     */
    public function testTheCheckboxAlignmentLivesInTheStylesheet(): void
    {
        $css = (string) file_get_contents(self::repoRoot() . '/public/assets/css/app.css');

        self::assertStringContainsString(
            '.form-check--line-aligned {',
            $css,
            'the shared alignment is gone from app.css — a template patching it inline will drift.'
        );
        // A float is exactly what misaligned it; the rule has to undo it,
        // not add a margin on top of it.
        self::assertMatchesRegularExpression(
            '/\.form-check--line-aligned > \.form-check-input \{[^}]*float: none;/s',
            $css,
            'the rule no longer cancels the float, which is what pushed the text below the box.'
        );

        $destinations = self::templateSource('modules/social/views/share/_destinations.html.twig');
        self::assertSame(
            3,
            substr_count($destinations, 'form-check--line-aligned'),
            'the destination rows, the « Groupe de discussion » row and the group dialog all take it'
            . ' — the chantier names the last two, and the first has the same icon-beside-text shape.'
        );
    }

    public function testNoInlineTouchTargetPatches(): void
    {
        $found = [];
        foreach (self::templates() as $rel) {
            $count = preg_match_all('/min-height:\s*44px/', self::templateSource($rel));
            if ($count > 0) {
                $found[$rel] = $count;
            }
        }
        self::assertMatchesAllowlist($found, self::INLINE_TOUCH_PATCH_ALLOWLIST, "Touch sizing lives in app.css's pointer:coarse block, never inline");
    }

    /**
     * Every Bootstrap Icons class the site names must exist in the
     * VENDORED stylesheet. An icon class that does not exist renders
     * nothing at all — no box, no fallback, no console error — so the
     * menu entry simply has no icon and nobody notices until a user says
     * so. That is exactly how the Camps module shipped with `bi-tent`,
     * an icon added upstream after the version vendored here.
     *
     * Scans both the manifests' `menu_icon` and every `bi-…` class written
     * in a template, so an icon picked from the current bootstrap-icons
     * website while the site ships an older release fails here rather
     * than in production. Upgrading the vendored library (AGENTS.md
     * § CSS / frontend) is what widens the set.
     */
    public function testEveryIconClassExistsInTheVendoredStylesheet(): void
    {
        $root = self::repoRoot();
        $css = (string) file_get_contents($root . '/public/assets/vendor/bootstrap-icons/bootstrap-icons.min.css');
        preg_match_all('/\.(bi-[a-z0-9-]+)/', $css, $cssMatches);
        $available = array_flip($cssMatches[1]);

        /** @var array<string, string> $used icon class => where it was found */
        $used = [];
        foreach (glob($root . '/modules/*/module.json') ?: [] as $manifest) {
            $data = json_decode((string) file_get_contents($manifest), true);
            self::assertIsArray($data, $manifest);
            foreach ($data['routes'] ?? [] as $route) {
                if (($route['menu_icon'] ?? '') !== '') {
                    $used[$route['menu_icon']] = basename(dirname($manifest)) . '/module.json';
                }
            }
        }
        foreach (self::templates() as $rel) {
            preg_match_all('/\b(bi-[a-z0-9-]+)/', self::templateSource($rel), $matches);
            foreach ($matches[1] as $icon) {
                $used[$icon] = $used[$icon] ?? $rel;
            }
        }

        $missing = [];
        foreach ($used as $icon => $where) {
            // `bi` alone is the font's own base class, never an icon.
            if ($icon === 'bi-' || isset($available[$icon])) {
                continue;
            }
            $missing[$where . ': ' . $icon] = 1;
        }

        self::assertMatchesAllowlist($missing, [], 'This icon does not exist in the vendored Bootstrap Icons release — it renders as nothing at all');
    }

    public function testModulePageRoutesDeclareABreadcrumb(): void
    {
        $root = self::repoRoot();
        $missing = [];
        $declaredParents = [];
        foreach (glob($root . '/modules/*/module.json') ?: [] as $manifest) {
            $data = json_decode((string) file_get_contents($manifest), true);
            self::assertIsArray($data, $manifest);
            foreach ($data['routes'] ?? [] as $route) {
                if (($route['method'] ?? '') !== 'GET') {
                    continue;
                }
                $path = $route['path'] ?? '';
                if (isset($route['breadcrumb'])) {
                    foreach ($route['breadcrumb']['parents'] ?? [] as $parent) {
                        $declaredParents[$parent][] = $path;
                    }
                    continue;
                }
                if (!in_array($path, self::NON_PAGE_MODULE_ROUTES, true)) {
                    $missing[$path] = 1;
                }
            }
        }

        self::assertMatchesAllowlist($missing, [], 'A GET route that renders a page declares a breadcrumb (or is listed as a non-page endpoint)');

        $allowedParents = array_merge(self::MENU_LABELS, self::EXTRA_ALLOWED_PARENT_LABELS);
        foreach ($declaredParents as $parent => $paths) {
            self::assertContains(
                $parent,
                $allowedParents,
                "Breadcrumb parent \"$parent\" (" . implode(', ', $paths) . ') matches no menu label — it will render as inert grey text. '
                . 'Use an exact MenuBuilder label, or a breadcrumb_trail for real ancestor pages.'
            );
        }
    }

    /**
     * A Twig comment must not contain a bare `<html>`, `<head>` or
     * `<body>` in its prose.
     *
     * Static analysers read a .html.twig file as HTML, and none of them
     * knows `{# … #}`. A comment in base.html.twig explaining that
     * Bootstrap themes off `data-bs-theme` on `<html>` therefore reads as
     * a SECOND <html> element, opened inside <head> — one with no `lang`
     * and no <title>. SonarQube reported exactly that: two bugs on the
     * comment line, plus a third blaming the real <head> for the title it
     * does have, because the stray tag had broken the tree. Three
     * reliability bugs, a failed quality gate, and nothing wrong with the
     * page.
     *
     * The fix is free — write "the root element", or `html` without the
     * angle brackets — so this keeps it from coming back. Only the three
     * document-level tags are checked: they are the ones that make a
     * parser think a new page started.
     */
    public function testNoTwigCommentContainsABarePageTag(): void
    {
        $found = [];

        foreach (self::templates() as $rel) {
            // The RAW source: templateSource() strips comments, which is
            // exactly what this one needs to read.
            $source = (string) file_get_contents(self::repoRoot() . '/' . $rel);
            preg_match_all('/\{#.*?#\}/s', $source, $comments);
            foreach ($comments[0] as $comment) {
                if (preg_match('~</?(html|head|body)\b[^>]*>~i', $comment, $tag) === 1) {
                    $line = substr_count(substr($source, 0, (int) strpos($source, $comment)), "\n") + 1;
                    $found[$rel . ':' . $line] = $tag[0];
                }
            }
        }

        self::assertSame(
            [],
            $found,
            "An HTML analyser reads this file as HTML and does not know {# … #}: a bare page tag\n"
            . "in prose reads as a real element and breaks the parse. Write it without the angle\n"
            . "brackets.\n  " . implode("\n  ", array_map(
                static fn (string $k, string $v): string => "{$k} — {$v}",
                array_keys($found),
                $found
            ))
        );
    }

    /** @return list<int> byte offsets of every match */
    private static function pregOffsets(string $pattern, string $subject): array
    {
        preg_match_all($pattern, $subject, $m, PREG_OFFSET_CAPTURE);
        $offsets = [];
        foreach ($m[0] as [, $offset]) {
            $offsets[] = (int) $offset;
        }

        return $offsets;
    }
}
