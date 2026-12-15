<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Journal\JournalService;
use Core\Service\DateInput;

/**
 * « Tester une adresse » on Acheminement (issue #1831, analysis §3.5): for
 * an address or a bare domain, which rule each lane would apply, how the
 * domain's family was recognised, and the order the relays would be tried
 * in **right now** — without sending anything.
 *
 * **The very resolver of the send path, not a copy of it.** The rule comes
 * from `DomainPreferences::decideForDomain()`, the order from
 * `MailTransportChain::availability()` — the same screening `deliver()`
 * applies (enabled, configured, quota and reserve, breaker with its
 * last-candidate rule) — and the promotion from
 * `DomainPreferences::promote()`. A diagnostic that reasoned on its own
 * would be right until the day the two drifted, which is the day somebody
 * relies on it.
 *
 * **Nothing is written, nothing is resolved, nothing is journalled about
 * the address** (SECURITY.md §11). The domain is not noted in the MX cache
 * (`route()` would; this class never calls it), no DNS query is made, and
 * the only journal line it can write — rules that could not be read — names
 * the exception class and nothing typed.
 */
final class RoutingDiagnostic
{
    /** The longest input looked at: an address is at most 254 characters. */
    public const MAX_INPUT = 320;

    public const INVALID_INPUT = 'Saisissez une adresse e-mail ou un domaine.';

    public function __construct(
        private DomainPreferences $preferences,
        private MailTransportChain $chain,
        private MailProviderDirectory $directory,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * The domain this input designates — the right-hand side of an address,
     * or the input itself — normalised as the send path normalises it
     * (IDN included), or null when it cannot be a recipient domain.
     */
    public static function domainOf(string $input): ?string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > self::MAX_INPUT || preg_match('/[\x00-\x1F\x7F\s]/u', $input) === 1) {
            return null;
        }

        $domain = str_contains($input, '@')
            ? MailDomainName::ofAddress($input)
            : MailDomainName::normalize($input);

        return MailDomainName::isPlausible($domain) ? $domain : null;
    }

    /**
     * The diagnosis, in the words the page shows.
     *
     * @return array{domain: string, family: ?string, origin: string,
     *     lanes: list<array{key: string, label: string, rule: string, order: list<string>, note: ?string}>}
     */
    public function diagnose(string $domain): array
    {
        [$family] = $this->preferences->familyOf($domain);

        $rulesUnreadable = false;
        $lanes = [];
        foreach (MailLane::ordered() as $lane) {
            try {
                $decision = $this->preferences->decideForDomain($lane, $domain);
            } catch (\Throwable $e) {
                if (!$rulesUnreadable) {
                    $this->journalUnreadable($e);
                }
                $rulesUnreadable = true;
                $decision = null;
            }

            $lanes[] = $this->lane($lane, $decision);
        }

        return [
            'domain' => $domain,
            'family' => $family?->label(),
            'origin' => $this->origin($domain),
            'lanes' => $lanes,
        ];
    }

    /**
     * How the domain's family was recognised, or why it has none — in the
     * order `DomainPreferences::familyOf()` asks: the public aliases, then
     * the MX cache.
     */
    private function origin(string $domain): string
    {
        if (MailFamily::ofAlias($domain) !== null) {
            return 'domaine public connu';
        }

        $reading = $this->preferences->mxReading($domain);
        if ($reading === null || $reading['resolved_at'] === null) {
            return 'pas encore identifié — vérification prévue';
        }

        if (MailFamily::fromProviderKey($reading['provider']) === null) {
            return 'fournisseur non reconnu';
        }

        $checked = DateInput::fromStorage($reading['resolved_at']);

        return 'reconnu par ses serveurs de messagerie (MX'
            . ($checked === null ? '' : ', vérifié le ' . $checked->format('d/m')) . ')';
    }

    /**
     * One lane: the rule, the order right now, and why the designated relay
     * is not first when it is not.
     *
     * @return array{key: string, label: string, rule: string, order: list<string>, note: ?string}
     */
    private function lane(MailLane $lane, ?RoutingDecision $decision): array
    {
        $line = [
            'key' => $lane->value,
            'label' => $lane->label(),
            'rule' => $decision === null
                ? 'Exceptions illisibles — ordre habituel (la cause est dans le journal)'
                : self::ruleOf($decision),
            'order' => [],
            'note' => null,
        ];

        $availability = $this->chain->availability($lane);
        if ($availability === null) {
            $line['note'] = 'Ordre de la voie illisible : le message partirait par le réglage d’envoi de base.';

            return $line;
        }

        if ($availability['candidates'] === []) {
            $line['note'] = 'Aucun relais disponible maintenant dans cette voie.';

            return $line;
        }

        $wanted = $decision?->providerId;
        $order = DomainPreferences::promote($availability['candidates'], $wanted);
        $line['order'] = array_map(static fn(MailProvider $provider): string => $provider->name, $order);

        $designatedIsAvailable = false;
        foreach ($availability['candidates'] as $candidate) {
            $designatedIsAvailable = $designatedIsAvailable || $candidate->id === $wanted;
        }

        if ($wanted !== null && !$designatedIsAvailable) {
            $line['note'] = $this->unavailableNote($wanted, $availability['excluded'][$wanted] ?? null);
        }

        return $line;
    }

    /** « Exception manuelle : famille Microsoft », « Aucune exception »… */
    private static function ruleOf(RoutingDecision $decision): string
    {
        $rule = $decision->rule;
        if ($rule === null) {
            return 'Aucune exception';
        }

        $target = $rule->target->publicLabel();
        if (!$rule->isManual()) {
            return 'Boîtes témoins : ' . $target;
        }

        return 'Exception manuelle : ' . $target . ($decision->providerId === null ? ' — ordre habituel' : '');
    }

    /** Why the relay a rule designates is not tried first right now. */
    private function unavailableNote(int $providerId, ?string $reason): string
    {
        try {
            $provider = $this->directory->find($providerId);
        } catch (\Throwable) {
            $provider = null;
        }

        if ($provider === null) {
            return 'Relais supprimé : ordre habituel.';
        }

        $why = match ($reason) {
            MailTransportChain::EXCLUDED_QUOTA => 'quota du jour épuisé',
            MailTransportChain::EXCLUDED_CIRCUIT => 'mis à l’écart après des échecs',
            MailTransportChain::EXCLUDED_UNCONFIGURED => 'sans serveur SMTP',
            default => 'désactivé dans cette voie',
        };

        return $provider->name . ' indisponible (' . $why . ') : ordre habituel.';
    }

    /**
     * Rules that could not be read, written down the way the page's other
     * unreadable states are (issue #600) — the exception class only: the
     * message of a failed query can quote what it was given.
     */
    private function journalUnreadable(\Throwable $e): void
    {
        try {
            $this->journal?->log(
                'core',
                'outbound_mail_state_unreadable',
                'warning',
                'Courrier sortant : un état affiché « indisponible », sa lecture a échoué',
                ['state' => 'routing_rules', 'exception' => $e::class]
            );
        } catch (\Throwable) {
            // The diagnosis already says so.
        }
    }
}
