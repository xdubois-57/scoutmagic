<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use Core\Config\SettingService;

/**
 * The addresses this site sends under, and which of the four jobs each
 * one does (roadmap IT-03, ARCHITECTURE.md §8.106).
 *
 * **Four roles, usually one address.** A message leaving the site names an
 * address four times over, and they are four different questions:
 *
 * - the **expéditeur affiché** (`From:`) — what a reader sees;
 * - the **adresse de réponse** (`Reply-To:`) — where « Répondre » goes;
 * - le **retour des rebonds** (the envelope `Return-Path`) — where the
 *   receiving server writes back when it refuses the message;
 * - les **rapports DMARC** (the `rua=` tag of the DNS record) — where
 *   other operators post their weekly summary.
 *
 * One address answering all four is the ordinary case and a perfectly
 * good configuration. It is also exactly why the distinction has to be
 * spelled out somewhere: a volunteer looking at a single address in a
 * single field has no way to work out that SPF is evaluated against the
 * third of those and not the first, and the one moment the question
 * matters is the moment they are reading this screen.
 *
 * **This class is the single authority on which address plays which
 * role.** Before it, the answer was spread over `MailService`'s send
 * loop, a line of `setup.js` that split the From address on `@`, and
 * nothing at all for the reply address. Deriving the SPF domain from the
 * wrong one of the four is the mistake the roadmap names, and the way to
 * make it unavailable is to stop letting callers pick.
 */
final class MailIdentity
{
    /** `From:` — the address a reader sees. */
    public const ROLE_FROM = 'from';

    /** `Reply-To:` — where a bare « Répondre » lands. */
    public const ROLE_REPLY = 'reply';

    /** The envelope sender: bounces, and the domain SPF is evaluated on. */
    public const ROLE_BOUNCE = 'bounce';

    /** The `rua=` tag: where other operators post their DMARC summary. */
    public const ROLE_DMARC = 'dmarc';

    public const SETTING_FROM_ADDRESS = 'mail_from_address';
    public const SETTING_FROM_NAME = 'mail_from_name';
    public const SETTING_REPLY_ADDRESS = 'mail_reply_address';
    public const SETTING_DMARC_REPORT = 'dmarc_report_email';

    public function __construct(
        public readonly string $fromAddress,
        public readonly string $fromName = '',
        /**
         * Empty means « replies come back to the From address », which is
         * what happens when a message carries no `Reply-To:` at all. It
         * is stored as an absence rather than as a copy of the From
         * address so that changing the From address keeps the two in
         * step instead of leaving a stale duplicate behind.
         */
        private readonly string $configuredReplyAddress = '',
        /** Empty means the same thing, for the `rua=` tag. */
        private readonly string $configuredDmarcReportAddress = ''
    ) {
    }

    public static function fromSettings(SettingService $settings): self
    {
        return new self(
            trim((string) ($settings->get(self::SETTING_FROM_ADDRESS) ?? '')),
            trim((string) ($settings->get(self::SETTING_FROM_NAME) ?? '')),
            trim((string) ($settings->get(self::SETTING_REPLY_ADDRESS) ?? '')),
            trim((string) ($settings->get(self::SETTING_DMARC_REPORT) ?? ''))
        );
    }

    /** What the operator actually typed — empty when they left it alone. */
    public function configuredReplyAddress(): string
    {
        return $this->configuredReplyAddress;
    }

    /** What the operator actually typed — empty when they left it alone. */
    public function configuredDmarcReportAddress(): string
    {
        return $this->configuredDmarcReportAddress;
    }

    /** Where « Répondre » goes, once the fallback is applied. */
    public function replyAddress(): string
    {
        return $this->configuredReplyAddress !== '' ? $this->configuredReplyAddress : $this->fromAddress;
    }

    /**
     * Where the `rua=` tag would point — the expédition address when
     * nothing is configured.
     *
     * **The fallback answers « if reports were asked for, where would
     * they go », never « reports are being collected ».** The site
     * proposes no `_dmarc` record at all while
     * {@see self::configuredDmarcReportAddress()} is empty, so nothing is
     * requested and nothing arrives; the four-roles table therefore shows
     * that row empty rather than showing this address next to a sentence
     * saying no report is requested.
     */
    public function dmarcReportAddress(): string
    {
        return $this->configuredDmarcReportAddress !== ''
            ? $this->configuredDmarcReportAddress
            : $this->fromAddress;
    }

    /**
     * The envelope sender the site **asks for** — the `MAIL FROM` of the
     * SMTP conversation, and therefore the `Return-Path` the receiving
     * server writes when nothing in between rewrites it.
     *
     * **Always the From address, and not by accident.** `MailService`
     * assigns `$mail->Sender = $this->fromAddress` unconditionally, a
     * mailing's own sender section included: an override replaces the
     * visible `From:` and never the envelope, so bounces keep coming back
     * to the site rather than to whichever section sent the campaign.
     * `Tests\Core\Mail\MailIdentityTest` pins that against the real
     * `MailService`, because the day the two disagree is the day
     * {@see self::spfDomain()} starts answering about the wrong domain
     * and nothing anywhere says so.
     *
     * **Asked for, not guaranteed** (issue #1765). Through an
     * authenticated SMTP relay this IS the envelope. Through the local
     * send — PHP's `mail()`, `MailProvider::local()` — the message is
     * handed to the host's own sendmail, and a shared host's wrapper
     * (sSMTP, msmtp…) may impose its account instead: a message sent as
     * `info@unite.be` then arrives with `Return-Path: <mail_php@unite.be>`.
     * DMARC may still pass on the shared domain, but bounces go to the
     * host's address and a filter notes the mismatch. Nothing on this side
     * can see that rewrite, so {@see self::roles()} says so instead of
     * stating an address it cannot vouch for.
     */
    public function envelopeSender(): string
    {
        return $this->fromAddress;
    }

    /** Same address, named for the role the screen shows it under. */
    public function bounceAddress(): string
    {
        return $this->envelopeSender();
    }

    /**
     * The domain SPF is evaluated on — the trap the roadmap names.
     *
     * SPF authorises a *sending host* for the domain of the **envelope
     * sender**, never for the domain of the `From:` header (RFC 7208
     * §2.4). Checking the `From:` domain gives the right answer only for
     * as long as the two addresses agree, and checking the reply or the
     * DMARC-report domain — both of which an operator may legitimately
     * point at another provider entirely — gives a confident wrong
     * answer: a red « SPF manquant » on a domain that never sends
     * anything, or a green one on a domain that does.
     */
    public function spfDomain(): string
    {
        return self::domainOf($this->envelopeSender());
    }

    /**
     * The domain the DKIM signature is made for — the `d=` tag.
     *
     * `MailService` signs with the site's own configured address, so this
     * is the From domain. DMARC then passes on the DKIM side only when
     * `d=` aligns with the `From:` domain, which is why the signature
     * follows the From address rather than the envelope.
     *
     * **Equal to {@see self::spfDomain()} by construction, today.** The
     * envelope sender IS the From address (see there), so the two domains
     * cannot diverge as long as a `MailIdentity` is built from the site's
     * own settings. There was an « alignment » check here and a warning
     * on the screen fed by it; both were unreachable, and an alarm that
     * cannot ring is worse than no alarm — it reads as a check somebody
     * is doing.
     *
     * The one case that DOES diverge is a mailing sent under a section's
     * own address, and it is no longer deferred: {@see self::canAlignFrom()}
     * below is the check that case was waiting for, and issue #418 is where
     * it was decided what to do when the answer is no.
     */
    public function dkimDomain(): string
    {
        return self::domainOf($this->fromAddress);
    }

    /**
     * Could this site make DMARC pass for a message whose `From:` is that
     * address? (issue #418)
     *
     * **The question is not « is the address valid » but « can we sign for
     * it ».** A mailing sent under a section's own address keeps the site's
     * envelope and the site's DKIM key, so neither SPF nor DKIM aligns with
     * the `From:` unless that address is on the domain this site signs for.
     * When it is not, the message fails DMARC outright and its fate is
     * decided by the section's own provider: measured on 2026-09-24,
     * telenet.be and yahoo.* publish `p=reject` — refused everywhere DMARC
     * is applied — while skynet.be, proximus.be, voo.be, icloud.com and
     * proton.me publish `p=quarantine`. And the site would never learn it:
     * an aggregate report goes to the `rua=` of the FROM domain, so a
     * message sent as `baladins@telenet.be` is reported to Telenet, never
     * here.
     *
     * **A subdomain passes, and the parent domain does not.** DMARC's own
     * relaxed alignment compares organizational domains, which needs the
     * Public Suffix List; issue #418 decided against carrying that list, so
     * the rule here is the narrow half of it — the address is on the DKIM
     * domain or under it. The asymmetry is deliberate and it errs toward the
     * warning: a site sending from `noreply@mail.unite.be` reads a section's
     * `baladins@unite.be` as not alignable, where a real receiver doing
     * relaxed alignment would have accepted it. Wrong in that direction
     * costs a warning nobody needed and a `Reply-To` that still works;
     * wrong in the other lets a mailing be refused with every screen green.
     *
     * **`str_ends_with` on a dot-prefixed suffix, and the dot is the whole
     * point.** `unite.be.evil.com` and `autre-unite.be` both contain the
     * site's domain as a substring and neither is under it; requiring the
     * separator is what tells a subdomain from a look-alike somebody
     * registered on purpose.
     */
    public function canAlignFrom(string $address): bool
    {
        $own = $this->dkimDomain();
        $domain = self::domainOf($address);

        // Both are already lower-cased by `domainOf()`. An empty one on
        // either side is « we cannot say », which is « cannot align »: a
        // site with no sending address configured signs for nothing, and an
        // address with no domain is not one.
        if ($own === '' || $domain === '') {
            return false;
        }

        return $domain === $own || str_ends_with($domain, '.' . $own);
    }

    /**
     * Is a DMARC report about this domain a report about this site's mail?
     * (issue #1920)
     *
     * The sending domain, or a domain above it: a receiver that finds no
     * policy on `mail.unite.be` applies the one of `unite.be` and names that
     * one in its report (RFC 7489 §6.6.3). No Public Suffix List here, for
     * the reason {@see self::canAlignFrom()} gives, so a parent only has to
     * hold a dot: `be` is nobody's policy.
     */
    public function isReportedDomain(string $domain): bool
    {
        $own = self::asciiDomain($this->dkimDomain());
        $domain = self::asciiDomain(strtolower(trim($domain)));
        if ($own === '' || $domain === '') {
            return false;
        }

        return $domain === $own || (str_contains($domain, '.') && str_ends_with($own, '.' . $domain));
    }

    /**
     * « Baladins (Unité X) » — the name a recipient reads when the address
     * had to be substituted (issue #418).
     *
     * **Here rather than in the mailing** because three places now have to
     * say the same name: the send that sets the header, and the two
     * configuration screens that warn an operator what their mailing will
     * look like. A screen that composed that name itself would be a second
     * answer to a question the send already answers, and the two would drift
     * the first time either was reworded.
     *
     * The unit's part is dropped rather than rendered empty: a site that
     * never filled its sending name would otherwise show « Baladins () »,
     * which reads as a bug to the one person it was meant to reassure. A
     * section with no name at all leaves the site's own, which is what
     * `MailService` would have used anyway.
     */
    public function substitutedFromName(?string $sectionName): ?string
    {
        $sectionName = trim((string) $sectionName);
        // Trimmed here rather than trusted from the property: this object is
        // also built straight from `MailService::getDefaultSender()`, which
        // hands back what is stored without tidying it, where
        // `fromSettings()` trims. One of the two callers would otherwise
        // produce « Baladins ( Unité X ) ».
        $siteName = trim($this->fromName);

        if ($sectionName === '') {
            return $siteName === '' ? null : $siteName;
        }

        return $siteName === '' ? $sectionName : $sectionName . ' (' . $siteName . ')';
    }

    /**
     * The four-roles table, in the order the screen reads them.
     *
     * $sendsLocally: whether some of the site's mail still leaves by the
     * local send, where the envelope is the host's to rewrite — the bounce
     * row then says the address is asked for rather than promised
     * ({@see self::envelopeSender()}). Null when the configuration could
     * not be read: the row then claims neither, only what is certain — the
     * site asks for this address.
     *
     * @return list<array{role: string, label: string, address: string, source: string, explanation: string}>
     */
    public function roles(?bool $sendsLocally = false): array
    {
        $inherited = 'Reprend l\'adresse d\'expédition';
        $own = 'Adresse renseignée';
        $none = 'Aucun rapport demandé';

        return [
            [
                'role' => self::ROLE_FROM,
                'label' => 'Expéditeur affiché',
                'address' => $this->fromAddress,
                'source' => $own,
                'explanation' => 'Ce que la personne voit dans sa boîte, à côté du nom d\'expédition.',
            ],
            [
                'role' => self::ROLE_REPLY,
                'label' => 'Réponses',
                'address' => $this->replyAddress(),
                'source' => $this->configuredReplyAddress !== '' ? $own : $inherited,
                'explanation' => 'Où arrive une réponse quand la personne clique simplement sur « Répondre ».',
            ],
            [
                'role' => self::ROLE_BOUNCE,
                'label' => 'Retour des rebonds',
                'address' => $this->bounceAddress(),
                'source' => match ($sendsLocally) {
                    true => 'Demandée par le site — l\'hébergeur peut imposer la sienne en envoi local',
                    false => 'Toujours l\'adresse d\'expédition',
                    null => 'Demandée par le site',
                },
                'explanation' => 'Où le serveur du destinataire écrit quand il refuse le message. C\'est aussi le '
                    . 'domaine sur lequel le SPF est vérifié — pas celui de l\'expéditeur affiché, même quand les '
                    . 'deux se ressemblent.'
                    . ($sendsLocally === true
                        ? ' En envoi local, le message passe par le programme d\'envoi de l\'hébergement, qui peut '
                            . 'remplacer cette adresse par son propre compte : les rebonds partent alors chez lui. '
                            . 'Seul un relais SMTP authentifié avec l\'adresse d\'expédition garantit cette ligne.'
                        : ''),
            ],
            [
                'role' => self::ROLE_DMARC,
                'label' => 'Rapports DMARC',
                // Empty when nothing is configured, and NOT the expédition
                // address: this row says where the site asks for reports,
                // and without an address it asks for none at all — no
                // `rua=` is proposed, so no report is ever sent. Showing
                // the expédition address here would put an address in a
                // row whose own sentence says nothing is collected, and a
                // reader would have to choose which half to believe.
                'address' => $this->configuredDmarcReportAddress,
                'source' => $this->configuredDmarcReportAddress !== '' ? $own : $none,
                'explanation' => 'Où les autres opérateurs envoient leur résumé périodique des messages reçus en '
                    . 'votre nom. Facultatif : sans adresse, aucun rapport n\'est demandé.',
            ],
        ];
    }

    /** `exämple.be` as DNS and a report's author write it; unchanged when it cannot be encoded. */
    private static function asciiDomain(string $domain): string
    {
        if (preg_match('/[^\x00-\x7F]/', $domain) !== 1 || !function_exists('idn_to_ascii')) {
            return $domain;
        }

        return (string) (idn_to_ascii($domain) ?: $domain);
    }

    /**
     * The domain part of an address, lowercased — empty when there is no
     * address, or nothing after the `@`.
     */
    public static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            return '';
        }

        return strtolower(trim(substr($address, $at + 1)));
    }
}
