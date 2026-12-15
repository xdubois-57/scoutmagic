<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Journal\JournalService;
use Core\Security\UserAccountRepository;

/**
 * What the « Acheminement » screen shows and writes about the per-recipient
 * exceptions (issue #1831, D6–D8).
 *
 * **One table, read in the resolver's own order** (D7): exact domains, then
 * families, then the seed boxes' proposals, then « Tous les autres » — the
 * order `DomainPreferences` applies them in, which is the whole reason the
 * page can say « la première ligne qui correspond s'applique ».
 *
 * **Every cell shows the complete order**, never a single relay: an
 * exception only promotes one relay to the front, and the reader has to
 * see what follows it. A relay the exception names that is no longer on in
 * that lane leaves the cell on the usual order, with a warning (D6): the
 * exception is kept, ignored at send time, and works again when the relay
 * comes back.
 *
 * **The domain is never written to the journal**: a line says which rule
 * changed by its number and « domaine exact », as `RoutingDecision` does.
 */
final class RoutingExceptions
{
    public const EVENT_CREATED = 'mail_routing_rule_created';
    public const EVENT_UPDATED = 'mail_routing_rule_updated';
    public const EVENT_DELETED = 'mail_routing_rule_deleted';

    /** The relay a cell names that is gone altogether. */
    public const DELETED_RELAY = 'relais supprimé';

    public function __construct(
        private readonly MailRoutingRuleRepository $rules,
        private readonly LaneChainRepository $chains,
        private readonly MailProviderDirectory $directory,
        private readonly JournalService $journal,
        private readonly ?UserAccountRepository $accounts = null,
        private readonly ?\Closure $clock = null
    ) {
    }

    /**
     * Everything the page renders.
     *
     * @return array{
     *     lanes: list<array{key: string, label: string, detail: string}>,
     *     groups: list<array{label: string, rows: list<array<string, mixed>>}>,
     *     default: array<string, array{order: list<string>, changed: bool, warning: ?string}>,
     *     inapplicable: int,
     *     manual_count: int,
     *     manual_maximum: int,
     *     families: list<array{key: string, label: string, brands: string, taken: bool}>,
     *     lane_options: array<string, list<array{id: int, name: string}>>,
     *     usual: array<string, string>
     * }
     */
    public function overview(): array
    {
        // One read of each per page, not one per row: every row is judged
        // against the same relays and lanes.
        $providers = $this->directory->all();
        $chains = $this->chains->all();
        $usual = $this->usualOrders($providers, $chains);
        $rules = $this->rules->all();

        $manualTargets = [];
        foreach ($rules as $rule) {
            if ($rule->isManual()) {
                $manualTargets[self::targetIdentity($rule->target)] = true;
            }
        }

        $names = $this->authorNames($rules);
        $groups = ['domain' => [], 'family' => [], 'seed' => []];
        $inapplicable = 0;
        $takenFamilies = [];

        foreach ($rules as $rule) {
            // A proposal under a person's exception never applies (the
            // seeds abstain) and a row for it would show a choice nothing
            // follows. Saving an exception removes it anyway; this covers
            // the minute in which the daily task wrote it first.
            if (!$rule->isManual() && isset($manualTargets[self::targetIdentity($rule->target)])) {
                continue;
            }

            $row = $this->row($rule, $usual, $names, $providers, $chains);
            if ($row['inapplicable']) {
                $inapplicable++;
            }

            if ($rule->isManual() && $rule->target->family !== null) {
                $takenFamilies[$rule->target->family->value] = true;
            }

            $group = match (true) {
                !$rule->isManual() => 'seed',
                $rule->target->isFamily() => 'family',
                default => 'domain',
            };
            // Within the boxes' proposals, an exact domain's comes before a
            // family's: the resolver takes the domain's first, and the page
            // promises that the first matching row from the top applies.
            $groups[$group][] = ['tier' => $rule->target->isFamily() ? 1 : 0, 'row' => $row];
        }

        $labels = [
            'domain' => 'Domaines exacts',
            'family' => 'Familles',
            'seed' => 'Proposé par les boîtes témoins',
        ];
        $rendered = [];
        foreach ($groups as $key => $rows) {
            if ($rows === []) {
                continue;
            }

            usort(
                $rows,
                static fn(array $a, array $b): int => $a['tier'] <=> $b['tier']
                    ?: strcoll((string) $a['row']['label'], (string) $b['row']['label']),
            );
            $rendered[] = ['label' => $labels[$key], 'rows' => array_column($rows, 'row')];
        }

        $default = [];
        $laneOptions = [];
        $usualNames = [];
        foreach (MailLane::ordered() as $lane) {
            $order = array_values($usual[$lane->value]);
            $default[$lane->value] = ['order' => $order, 'changed' => false, 'warning' => null];
            $usualNames[$lane->value] = implode(', ', $order);
            $laneOptions[$lane->value] = [];
            foreach ($usual[$lane->value] as $id => $name) {
                $laneOptions[$lane->value][] = ['id' => $id, 'name' => $name];
            }
        }

        $families = [];
        foreach (MailFamily::cases() as $family) {
            $families[] = [
                'key' => $family->value,
                'label' => $family->label(),
                'brands' => $family->brands(),
                'taken' => isset($takenFamilies[$family->value]),
            ];
        }

        return [
            'lanes' => array_map(
                static fn(MailLane $lane): array => [
                    'key' => $lane->value,
                    'label' => $lane->label(),
                    'detail' => $lane->detail(),
                ],
                MailLane::ordered()
            ),
            'groups' => $rendered,
            'default' => $default,
            'inapplicable' => $inapplicable,
            'manual_count' => $this->rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL),
            'manual_maximum' => MailRoutingRuleRepository::MANUAL_MAXIMUM,
            'families' => $families,
            'lane_options' => $laneOptions,
            'usual' => $usualNames,
        ];
    }

    /**
     * How many rows name a relay their lane no longer has switched on (D6).
     * Zero when the rules cannot be read: the warning is a nudge, and a
     * page that cannot read them says so on its own.
     */
    public function inapplicableCount(): int
    {
        try {
            return $this->overview()['inapplicable'];
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * A new manual exception, from the form's raw fields.
     *
     * @param array<string, mixed> $lanes lane value => '' or a relay id
     * @throws MailRoutingRuleException with the sentence the page shows
     */
    public function create(string $kind, string $family, string $domain, array $lanes, ?int $actorId): int
    {
        $target = $this->target($kind, $family, $domain);
        $providers = $this->providers($lanes);

        // The rule, the proposal it replaces and its journal line are one
        // transaction: a change the journal could not record is not made.
        // createManual() opens it inside the ceiling's lock (#1844), so the
        // lock outlasts the commit rather than the insert alone.
        return $this->rules->createManual(
            $target,
            $providers,
            $actorId,
            $this->now(),
            function (int $id) use ($target, $providers, $actorId): void {
                // **A person's choice replaces the boxes' proposal**, as the
                // dialog says: the proposal would otherwise wait underneath
                // and come back the day the exception is deleted, which is not
                // what « Enregistrer remplace leur proposition » promised.
                $this->rules->deleteSeed($target);

                $this->log(self::EVENT_CREATED, 'Exception d’acheminement ajoutée', $id, $target, $providers, $actorId);
            }
        );
    }

    /**
     * @param array<string, mixed> $lanes
     * @return bool false when there is no such manual exception
     */
    public function update(int $id, array $lanes, ?int $actorId): bool
    {
        $rule = $this->rules->find($id);
        if ($rule === null || !$rule->isManual()) {
            return false;
        }

        $providers = $this->providers($lanes);

        return $this->rules->transactionally(function () use ($id, $rule, $providers, $actorId): bool {
            if (!$this->rules->updateManual($id, $providers, $actorId, $this->now())) {
                return false;
            }

            $this->rules->deleteSeed($rule->target);
            $this->log(
                self::EVENT_UPDATED,
                'Exception d’acheminement modifiée',
                $id,
                $rule->target,
                $providers,
                $actorId
            );

            return true;
        });
    }

    public function delete(int $id, ?int $actorId): bool
    {
        $rule = $this->rules->find($id);
        if ($rule === null || !$rule->isManual()) {
            return false;
        }

        return $this->rules->transactionally(function () use ($id, $rule, $actorId): bool {
            if (!$this->rules->deleteManual($id)) {
                return false;
            }

            $this->log(self::EVENT_DELETED, 'Exception d’acheminement supprimée', $id, $rule->target, [], $actorId);

            return true;
        });
    }

    /**
     * The target the form names. Its messages are the ones the page shows.
     */
    private function target(string $kind, string $family, string $domain): MailRoutingTarget
    {
        if ($kind === MailRoutingTarget::KIND_FAMILY) {
            $found = MailFamily::tryFrom($family);
            if ($found === null) {
                throw MailRoutingRuleException::refused('Choisissez une famille de messagerie.');
            }

            return MailRoutingTarget::family($found);
        }

        if ($kind !== MailRoutingTarget::KIND_DOMAIN) {
            throw MailRoutingRuleException::refused('Choisissez une famille ou un domaine exact.');
        }

        $normalized = MailDomainName::normalize($domain);
        if (str_contains($domain, '@') || !MailDomainName::isPlausible($normalized)) {
            throw MailRoutingRuleException::refused(
                'Saisissez un domaine, par exemple ecole-exemple.be (sans « @ »). '
                . 'Un domaine accentué s’écrit sous sa forme xn--….'
            );
        }

        return MailRoutingTarget::domain($normalized);
    }

    /**
     * The relays the form chose, each checked against its own lane.
     *
     * A relay in the lane's chain is accepted switched off as well as on:
     * that is the state an exception keeps when its relay is disabled, and
     * re-saving it must not lose the choice (D6). Anything else is refused
     * rather than stored, because the form only offers that lane's relays.
     *
     * @param array<string, mixed> $lanes
     * @return array<string, ?int>
     */
    private function providers(array $lanes): array
    {
        $chains = $this->chains->all();
        $providers = [];
        foreach (MailLane::ordered() as $lane) {
            $raw = $lanes[$lane->value] ?? '';
            $raw = is_scalar($raw) ? trim((string) $raw) : '';
            if ($raw === '') {
                $providers[$lane->value] = null;
                continue;
            }

            $id = ctype_digit($raw) ? (int) $raw : -1;
            $inLane = false;
            foreach ($chains[$lane->value] ?? [] as $entry) {
                if ($entry->providerId === $id) {
                    $inLane = true;
                    break;
                }
            }

            if (!$inLane || $this->directory->find($id) === null) {
                throw MailRoutingRuleException::refused(sprintf(
                    'Ce relais ne fait pas partie de la voie « %s » : rechargez la page.',
                    $lane->label()
                ));
            }

            $providers[$lane->value] = $id;
        }

        return $providers;
    }

    /**
     * Which target a rule is on, kind included: a family's key is its
     * representative domain (`gmail.com`), which an exact-domain rule can
     * name too, and the two are different targets (the repository's own key
     * is kind-prefixed for the same reason).
     */
    private static function targetIdentity(MailRoutingTarget $target): string
    {
        return $target->kind . ':' . $target->seedKey();
    }

    /**
     * The relays switched on in each lane, in order: the « ordre habituel ».
     *
     * @param array<int, MailProvider> $providers
     * @param array<string, array<int, LaneEntry>> $chains
     * @return array<string, array<int, string>> lane value => id => name
     */
    private function usualOrders(array $providers, array $chains): array
    {

        $usual = [];
        foreach (MailLane::ordered() as $lane) {
            $usual[$lane->value] = [];
            foreach ($chains[$lane->value] ?? [] as $entry) {
                // Usable as the send path reads it (MailTransportChain's
                // candidates()): a relay with no SMTP server is skipped
                // there, so it is not part of the order a message follows.
                if (
                    $entry->enabled
                    && isset($providers[$entry->providerId])
                    && $providers[$entry->providerId]->isUsable()
                ) {
                    $usual[$lane->value][$entry->providerId] = $providers[$entry->providerId]->name;
                }
            }
        }

        return $usual;
    }

    /**
     * @param array<string, array<int, string>> $usual
     * @param array<int, string> $names
     * @param array<int, MailProvider> $providers
     * @param array<string, array<int, LaneEntry>> $chains
     * @return array<string, mixed>
     */
    private function row(MailRoutingRule $rule, array $usual, array $names, array $providers, array $chains): array
    {
        $cells = [];
        $values = [];
        $stale = [];
        $inapplicable = false;

        foreach (MailLane::ordered() as $lane) {
            $chosen = $rule->isManual()
                ? $rule->providerFor($lane)
                : ($lane === MailLane::Bulk ? $rule->providerFor(MailLane::Bulk) : null);
            $values[$lane->value] = $chosen;
            $order = $usual[$lane->value];

            if ($chosen === null) {
                $cells[$lane->value] = ['order' => array_values($order), 'changed' => false, 'warning' => null];
                continue;
            }

            if (!isset($order[$chosen])) {
                $provider = $providers[$chosen] ?? null;
                $name = $provider !== null ? $provider->name : self::DELETED_RELAY;
                $reason = match (true) {
                    $provider === null => 'supprimé',
                    !$provider->isUsable() => 'sans serveur SMTP',
                    default => 'désactivé dans cette voie',
                };
                $inapplicable = true;
                // Offered back in the dialog only while the lane still has
                // the relay — the one case providers() accepts on a re-save,
                // so the choice survives until it is usable again (D6). A
                // relay deleted or taken out of the lane cannot come back
                // there: its select shows « Ordre habituel », and saving the
                // dialog clears a choice nothing can follow any more.
                $inChain = false;
                foreach ($chains[$lane->value] ?? [] as $entry) {
                    $inChain = $inChain || $entry->providerId === $chosen;
                }
                if ($provider !== null && $inChain) {
                    $stale[$lane->value] = ['id' => $chosen, 'name' => $name, 'reason' => $reason];
                } else {
                    $values[$lane->value] = null;
                }
                $cells[$lane->value] = [
                    'order' => array_values($order),
                    'changed' => false,
                    'warning' => match (true) {
                        $provider === null => 'Le relais choisi a été supprimé : ordre habituel',
                        !$provider->isUsable() => sprintf("%s n'a pas de serveur SMTP : ordre habituel", $name),
                        default => sprintf('%s est désactivé dans cette voie : ordre habituel', $name),
                    },
                ];
                continue;
            }

            $promoted = [$chosen => $order[$chosen]] + $order;
            $cells[$lane->value] = ['order' => array_values($promoted), 'changed' => true, 'warning' => null];
        }

        $target = $rule->target;
        $proposed = $rule->isManual() ? null : $rule->providerFor(MailLane::Bulk);

        return [
            'id' => $rule->id,
            'manual' => $rule->isManual(),
            'kind' => $target->kind,
            'family' => $target->family?->value,
            'domain' => $target->domain,
            'label' => $target->family?->label() ?? (string) $target->domain,
            'brands' => $target->family?->brands(),
            'cells' => $cells,
            'values' => $values,
            'stale' => $stale,
            'inapplicable' => $inapplicable,
            // What the seed boxes propose, by name: shown in the dialog
            // whether or not the relay is still on in the lane.
            'proposal' => $proposed === null ? null : ($providers[$proposed]->name ?? self::DELETED_RELAY),
            'author' => $rule->updatedBy !== null ? ($names[$rule->updatedBy] ?? null) : null,
            'updated_at' => $rule->updatedAt,
        ];
    }

    /**
     * @param list<MailRoutingRule> $rules
     * @return array<int, string>
     */
    private function authorNames(array $rules): array
    {
        if ($this->accounts === null) {
            return [];
        }

        $ids = [];
        foreach ($rules as $rule) {
            if ($rule->updatedBy !== null) {
                $ids[] = $rule->updatedBy;
            }
        }

        try {
            $found = $this->accounts->findNamesByIds($ids);
        } catch (\Throwable) {
            return [];
        }

        $names = [];
        foreach ($found as $id => $name) {
            $full = trim(($name['first_name'] ?? '') . ' ' . ($name['last_name'] ?? ''));
            if ($full !== '') {
                $names[$id] = $full;
            }
        }

        return $names;
    }

    /**
     * @param array<string, ?int> $providers
     */
    private function log(
        string $event,
        string $description,
        int $id,
        MailRoutingTarget $target,
        array $providers,
        ?int $actorId
    ): void {
        $relays = [];
        foreach ($providers as $lane => $providerId) {
            $relays[$lane] = $providerId === null
                ? null
                : ($this->directory->find($providerId)->name ?? self::DELETED_RELAY);
        }

        $this->journal->log(
            'core',
            $event,
            'security',
            $description,
            // The rule by its number and « famille X » / « domaine exact »:
            // never the domain, which can name a family (SECURITY.md §5).
            ['rule_id' => $id, 'target' => $target->publicLabel()] + ($relays === [] ? [] : ['relays' => $relays]),
            $actorId
        );
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();
    }
}
