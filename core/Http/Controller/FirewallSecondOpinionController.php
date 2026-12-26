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
use Core\Security\Firewall\SecondOpinion\CrowdSecAccess;
use Core\Security\Firewall\SecondOpinion\DownloadOutcome;
use Core\Security\Firewall\SecondOpinion\OpinionSettings;
use Core\Security\Firewall\SecondOpinion\ReputationProblem;
use Core\Security\Firewall\SecondOpinion\ReputationReply;
use Core\Security\Firewall\SecondOpinion\ReputationService;
use Core\Security\Firewall\SecondOpinion\SecondOpinionAdministration;
use Twig\Environment;

/**
 * The buttons of the « Second avis » card, on the Pare-feu page (#2108).
 *
 * A credential comes in here and goes to SecondOpinionAdministration. No
 * message quotes one, nor what a service answered.
 */
final class FirewallSecondOpinionController extends AbstractController
{
    private const BACK = FirewallController::PAGE . '#firewall-second-opinion';
    private const ANOTHER_SERVICE = "Le service choisi a changé depuis l'affichage de cette page : rien n'a été fait. "
        . 'Vérifiez-le, puis recommencez.';

    public function __construct(
        Environment $twig,
        private readonly SecondOpinionAdministration $administration
    ) {
        parent::__construct($twig);
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/crowdsec
     *
     * @param array<string, string> $params
     */
    public function saveCrowdSec(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        $access = CrowdSecAccess::of(
            self::text($request, 'url'),
            self::text($request, 'username'),
            self::text($request, 'password')
        );
        if ($access === null) {
            return $this->back(
                'error',
                "Copiez les trois valeurs de l'intégration. Son adresse commence par "
                    . 'https://admin.api.crowdsec.net/v1/integrations/ et se termine par /content.'
            );
        }

        return match ($this->administration->saveCrowdSec($access, new \DateTimeImmutable())) {
            DownloadOutcome::Updated => $this->back(
                'success',
                "L'accès à CrowdSec est enregistré, et la liste est en place."
            ),
            // The refusal for coming too soon says nothing of the password.
            DownloadOutcome::AlreadyToday => $this->back(
                'warning',
                "L'accès est enregistré, sans avoir pu être "
                    . 'vérifié : CrowdSec a répondu que la liste a déjà été téléchargée depuis moins de 24 heures. La '
                    . 'prochaine mise à jour la prendra.'
            ),
            DownloadOutcome::Refused => $this->back(
                'error',
                "CrowdSec a refusé cet accès : il n'est pas enregistré. "
                    . "Vérifiez l'identifiant et le mot de passe."
            ),
            DownloadOutcome::EmptyList => $this->back(
                'warning',
                "L'accès est enregistré, mais l'intégration n'a donné "
                    . 'aucune adresse. Abonnez-la à une liste sur la console CrowdSec.'
            ),
            DownloadOutcome::Unavailable => $this->back(
                'warning',
                "L'accès est enregistré, sans avoir pu être "
                    . "vérifié : CrowdSec n'a pas répondu. La prochaine mise à jour réessaiera."
            ),
        };
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/crowdsec/tester
     *
     * @param array<string, string> $params
     */
    public function testCrowdSec(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        return match ($this->administration->refreshBlocklist(new \DateTimeImmutable())) {
            null => $this->back(
                'warning',
                "Aucun accès utilisable n'est enregistré. Retirez-le, puis enregistrez-le de nouveau."
            ),
            DownloadOutcome::Updated => $this->back(
                'success',
                "L'accès fonctionne : la liste vient d'être mise à jour."
            ),
            DownloadOutcome::AlreadyToday => $this->back(
                'success',
                'CrowdSec répond, et indique que la liste a déjà '
                    . "été téléchargée depuis moins de 24 heures. Ce n'est pas une panne : un compte gratuit n'a droit "
                    . "qu'à un téléchargement par jour."
            ),
            DownloadOutcome::Refused => $this->back(
                'error',
                "CrowdSec refuse l'accès enregistré. Retirez-le, puis enregistrez de nouveaux identifiants."
            ),
            DownloadOutcome::EmptyList => $this->back(
                'warning',
                "CrowdSec répond, mais l'intégration n'a donné aucune "
                    . 'adresse. Abonnez-la à une liste sur la console CrowdSec.'
            ),
            DownloadOutcome::Unavailable => $this->back(
                'warning',
                "CrowdSec n'a pas répondu. La prochaine mise à jour réessaiera."
            ),
        };
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/crowdsec/retirer
     *
     * @param array<string, string> $params
     */
    public function removeCrowdSec(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        return $this->administration->removeCrowdSec()
            ? $this->back('success', "L'accès à CrowdSec et sa liste sont retirés.")
            : $this->back(
                'warning',
                "L'accès à CrowdSec est retiré et sa liste n'est plus consultée, mais le fichier "
                    . "de la liste n'a pas pu être supprimé du serveur."
            );
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/service
     *
     * @param array<string, string> $params
     */
    public function chooseService(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        $id = self::text($request, 'service');
        $service = $this->service($id);
        if ($service === null && $id !== OpinionSettings::NONE) {
            return $this->back('error', 'Choisissez un des services proposés.');
        }
        $this->administration->chooseService($service);

        return $this->back(
            'success',
            $service === null
                ? "Aucun service de réputation n'est interrogé."
                : 'Service de réputation choisi : ' . $service->label() . '.'
        );
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/cle
     *
     * @param array<string, string> $params
     */
    public function saveKey(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        $service = $this->service(self::text($request, 'service'));
        if ($service === null) {
            return $this->back('error', 'Choisissez un des services proposés.');
        }
        $key = trim(self::text($request, 'key'));
        if ($key === '') {
            return $this->back('error', 'Copiez la clé API de ' . $service->label() . '.');
        }
        $reply = $this->administration->saveKey($service, $key, new \DateTimeImmutable());

        return match ($reply->problem) {
            null => $this->back('success', 'La clé ' . $service->label() . ' fonctionne : elle est enregistrée.'),
            ReputationProblem::KeyRefused => $this->back(
                'error',
                $service->label() . " a refusé cette clé : elle n'est pas enregistrée."
            ),
            ReputationProblem::RateLimited, ReputationProblem::Unavailable => $this->back(
                'warning',
                'La clé ' . $service->label() . ' est enregistrée, sans avoir pu être vérifiée. '
                    . self::why($service, $reply)
            ),
        };
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/cle/tester
     *
     * @param array<string, string> $params
     */
    public function testKey(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        $service = $this->serviceShown($request);
        if ($service === null) {
            return $this->back('error', self::ANOTHER_SERVICE);
        }
        $reply = $this->administration->testKey($service, new \DateTimeImmutable());
        if ($reply === null) {
            return $this->back(
                'warning',
                "Aucune clé utilisable n'est enregistrée. Retirez-la, puis enregistrez-la de nouveau."
            );
        }

        return match ($reply->problem) {
            null => $this->back('success', 'La clé ' . $service->label() . ' fonctionne.'),
            ReputationProblem::KeyRefused => $this->back(
                'error',
                $service->label() . ' refuse la clé enregistrée. Retirez-la, puis enregistrez-en une autre.'
            ),
            ReputationProblem::RateLimited, ReputationProblem::Unavailable => $this->back(
                'warning',
                "La clé n'a pas pu être vérifiée. " . self::why($service, $reply)
            ),
        };
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/cle/retirer
     *
     * @param array<string, string> $params
     */
    public function removeKey(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }
        $service = $this->serviceShown($request);
        if ($service === null) {
            return $this->back('error', self::ANOTHER_SERVICE);
        }
        $this->administration->removeKey($service);

        return $this->back(
            'success',
            'La clé ' . $service->label() . " est retirée : le service n'est plus interrogé."
        );
    }

    /**
     * POST /config/maintenance/pare-feu/second-avis/seuil
     *
     * @param array<string, string> $params
     */
    public function changeThreshold(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::BACK)) !== null) {
            return $guard;
        }

        $threshold = filter_var(self::text($request, 'threshold'), FILTER_VALIDATE_INT);
        if ($threshold === false || !$this->administration->setThreshold($threshold)) {
            return $this->back(
                'error',
                'Le score doit être un nombre entier de ' . OpinionSettings::LOWEST_THRESHOLD
                    . ' à ' . OpinionSettings::HIGHEST_THRESHOLD . '.'
            );
        }

        return $this->back('success', "Une adresse suspecte est bloquée d'emblée à partir d'un score de $threshold.");
    }

    private function back(string $type, string $message): Response
    {
        FlashMessage::set($type, $message);

        return $this->redirect(self::BACK);
    }

    private function service(string $id): ?ReputationService
    {
        foreach ($this->administration->reputationServices() as $service) {
            if ($service->id() === $id) {
                return $service;
            }
        }

        return null;
    }

    /** The service the button named, if it is still the one chosen: another superadmin may have changed it. */
    private function serviceShown(Request $request): ?ReputationService
    {
        $chosen = $this->administration->reputationStatus(new \DateTimeImmutable())->service;

        return $chosen?->id() === self::text($request, 'service') ? $chosen : null;
    }

    private static function why(ReputationService $service, ReputationReply $reply): string
    {
        return $service->label() . ($reply->problem === ReputationProblem::RateLimited
            ? " n'accepte plus de consultation pour l'instant."
            : " n'a pas répondu.");
    }

    private static function text(Request $request, string $field): string
    {
        $value = $request->getBody($field, '');

        return is_string($value) ? $value : '';
    }
}
