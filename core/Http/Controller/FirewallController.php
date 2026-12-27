<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\SettingService;
use Core\Database\AbandonedMigration;
use Core\Database\MigrationRunner;
use Core\Exception\UserFacingMessage;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\Firewall\AddressRange;
use Core\Security\Firewall\FirewallAllowlist;
use Core\Security\Firewall\FirewallAllowlistException;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallModeSwitch;
use Core\Security\Firewall\FirewallOverview;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\SecondOpinion\SecondOpinionPanel;
use Core\Security\Firewall\SourceLedger;
use Twig\Environment;

/**
 * Configuration › Maintenance › Pare-feu (#2108): the mode, the figures of
 * the week, the sources held back, and the addresses that never are. Each
 * change and its journal line are one transaction: neither stands alone. The
 * « Second avis » card's buttons are FirewallSecondOpinionController's.
 */
final class FirewallController extends AbstractController
{
    public const PAGE = '/config/maintenance/pare-feu';

    public function __construct(
        Environment $twig,
        private readonly SettingService $settingService,
        private readonly FirewallSettings $firewallSettings,
        private readonly FirewallModeSwitch $modeSwitch,
        private readonly FirewallOverview $overview,
        private readonly FirewallAllowlist $allowlist,
        private readonly SourceLedger $ledger,
        private readonly JournalService $journal,
        private readonly SecondOpinionPanel $secondOpinion
    ) {
        parent::__construct($twig);
    }

    /**
     * GET /config/maintenance/pare-feu
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $now = new \DateTimeImmutable();
        $isOn = $this->overview->mode() !== FirewallMode::Off;
        $serverAddress = (string) $request->getServer('SERVER_ADDR', '');

        return $this->render('config/maintenance/pare_feu.html.twig', [
            'firewall_mode' => $this->overview->mode()->value,
            'week' => $isOn ? $this->overview->week($now) : null,
            'days' => $isOn ? $this->overview->days($now) : [],
            'first_day' => FirewallOverview::firstDay($now)->format('Y-m-d'),
            'held_back' => $isOn ? $this->overview->heldBack($now) : [],
            'held_back_count' => $isOn ? $this->overview->countHeldBack($now) : 0,
            // Null when it cannot be read: the card says so.
            'second_opinion' => $isOn ? $this->secondOpinion->state($now) : null,
            'server_address' => filter_var($serverAddress, FILTER_VALIDATE_IP) !== false ? $serverAddress : null,
            'allowlist' => array_map(
                static fn(array $entry): array => ['range' => $entry['range']->toString(), 'note' => $entry['note']],
                $this->firewallSettings->allowlist()
            ),
            'note_max' => FirewallAllowlist::NOTE_MAX,
            // The banner every Maintenance page carries (_layout.html.twig).
            'abandoned_migration' => AbandonedMigration::fromJson(
                (string) $this->settingService->get(MigrationRunner::ABANDONED_SETTING, null, '')
            ),
        ]);
    }

    /**
     * POST /config/maintenance/pare-feu/mode
     *
     * @param array<string, string> $params
     */
    public function changeMode(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }

        $mode = FirewallMode::tryFrom(self::text($request, 'mode'));
        if ($mode === null) {
            FlashMessage::set('error', 'Choisissez un des trois modes.');

            return $this->redirect(self::PAGE);
        }
        $previous = $this->overview->mode();
        if ($mode !== $previous) {
            $message = 'Pare-feu : mode changé (' . self::modeLabel($mode) . ')';
            $values = ['mode' => $mode->value, 'previous' => $previous->value];
            $this->modeSwitch->to($mode, fn() => $this->log(FirewallOverview::MODE_CHANGED, $message, $values));
        }
        $done = match ($mode) {
            FirewallMode::Off => 'Le pare-feu est désactivé.',
            FirewallMode::Observe => 'Le pare-feu est en observation : il compte, sans rien bloquer.',
            FirewallMode::Active => 'Le pare-feu est actif.',
        };
        FlashMessage::set('success', $done);

        return $this->redirect(self::PAGE);
    }

    /**
     * POST /config/maintenance/pare-feu/lever
     *
     * @param array<string, string> $params
     */
    public function lift(Request $request, array $params): Response
    {
        $back = self::PAGE . '#firewall-held-back';
        if (($guard = $this->guardCsrf($request, $back)) !== null) {
            return $guard;
        }

        $isLifted = $this->settingService->transactionally(function () use ($request): bool {
            $isLifted = $this->ledger->lift(self::text($request, 'source'), new \DateTimeImmutable());
            if ($isLifted) {
                // Not whose: the page is where an address is read.
                $this->log('firewall_source_lifted', 'Pare-feu : blocage levé à la main');
            }

            return $isLifted;
        });
        if ($isLifted) {
            FlashMessage::set('success', 'Le blocage est levé et ses récidives sont effacées.');
        } else {
            FlashMessage::set('warning', "Cette source n'était déjà plus freinée.");
        }

        return $this->redirect($back);
    }

    /**
     * POST /config/maintenance/pare-feu/adresses/ajouter
     *
     * @param array<string, string> $params
     */
    public function allow(Request $request, array $params): Response
    {
        $back = self::PAGE . '#firewall-allowlist';
        if (($guard = $this->guardCsrf($request, $back)) !== null) {
            return $guard;
        }

        try {
            $range = $this->settingService->transactionally(function () use ($request): AddressRange {
                $range = $this->allowlist->add(
                    self::text($request, 'range'),
                    self::text($request, 'note'),
                    new \DateTimeImmutable()
                );
                $this->log(
                    'firewall_allowlist_added',
                    'Pare-feu : adresse ou bloc ajouté à « Jamais freinées »',
                    ['prefix' => $range->prefix, 'family' => $range->isIpv6() ? 'ipv6' : 'ipv4']
                );

                return $range;
            });
        } catch (FirewallAllowlistException $e) {
            FlashMessage::set('error', UserFacingMessage::from($e, "Cette adresse n'a pas pu être ajoutée."));

            return $this->redirect($back);
        }
        FlashMessage::set('success', $range->toString() . ' ne sera plus jamais freinée.');

        return $this->redirect($back);
    }

    /**
     * POST /config/maintenance/pare-feu/adresses/retirer
     *
     * @param array<string, string> $params
     */
    public function disallow(Request $request, array $params): Response
    {
        $back = self::PAGE . '#firewall-allowlist';
        if (($guard = $this->guardCsrf($request, $back)) !== null) {
            return $guard;
        }

        $isRemoved = $this->settingService->transactionally(function () use ($request): bool {
            $isRemoved = $this->allowlist->remove(self::text($request, 'range'));
            if ($isRemoved) {
                $this->log('firewall_allowlist_removed', 'Pare-feu : adresse ou bloc retiré de « Jamais freinées »');
            }

            return $isRemoved;
        });
        if ($isRemoved) {
            FlashMessage::set('success', "L'entrée est retirée : le pare-feu l'examine de nouveau.");
        } else {
            FlashMessage::set('warning', "Cette entrée n'était déjà plus dans la liste.");
        }

        return $this->redirect($back);
    }

    /** @param array<string, mixed> $context */
    private function log(string $type, string $description, array $context = []): void
    {
        $this->journal->log('core', $type, 'security', $description, $context, AuthSession::getUserAccountId());
    }

    private static function text(Request $request, string $field): string
    {
        $value = $request->getBody($field, '');

        return is_string($value) ? $value : '';
    }

    private static function modeLabel(FirewallMode $mode): string
    {
        return match ($mode) {
            FirewallMode::Off => 'désactivé',
            FirewallMode::Observe => 'observation',
            FirewallMode::Active => 'actif',
        };
    }
}
