<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Ticket;

/**
 * The French reading of a support ticket, or of its archive, that did not
 * leave (issue #1493).
 *
 * One sentence per reason, and each says what to DO about it. « Vérifiez la
 * catégorie » for every refusal and « injoignable » for every non-2xx sent
 * administrators to retry something that could not work, or to change the
 * one field that was fine. A sentence is a pure function of the result, so
 * it is tested without a controller.
 */
final class SupportFailureMessage
{
    private const KEPT_INPUT = ' Votre saisie est conservée ci-dessous.';

    /**
     * @return string the message shown above the form, which is re-rendered
     *         with what was typed
     */
    public static function forTicket(SupportTicketResult $result): string
    {
        $reason = (string) $result->failureReason;
        $status = $result->httpStatus !== null ? sprintf(' (HTTP %d)', $result->httpStatus) : '';

        return match ($reason) {
            TicketIdentityService::GUARD_NO_DESTINATION =>
                "Aucune destination de support n'est configurée sur cette installation.",
            TicketIdentityService::GUARD_INSECURE_DESTINATION =>
                "La destination du support n'est pas en HTTPS : rien n'est envoyé, le secret d'installation "
                    . "voyagerait en clair.",
            TicketIdentityService::GUARD_NON_PUBLIC_DESTINATION =>
                "La destination du support n'est pas un nom public : rien n'est envoyé.",
            SupportTicketSender::FAILURE_NO_IDENTITY =>
                "L'identité de cette installation n'a pas pu être créée (fichier de secrets indisponible)."
                    . self::KEPT_INPUT,
            SupportTicketSender::FAILURE_INVALID_CONTACT =>
                "L'adresse e-mail de contact n'est pas valide : corrigez-la, puis réessayez." . self::KEPT_INPUT,
            SupportTicketSender::FAILURE_REFUSED => self::refusedTicket($result->receiverReason) . self::KEPT_INPUT,
            SupportTicketSender::FAILURE_MALFORMED_ANSWER =>
                "Le serveur de support a répondu quelque chose d'inattendu. Réessayez plus tard." . self::KEPT_INPUT,
            ReceiverFailure::ACCESS_DENIED =>
                "Le serveur de support ne reconnaît pas cette installation{$status} : réessayer ne changera rien. "
                    . "Signalez-le au mainteneur par un autre moyen." . self::KEPT_INPUT,
            ReceiverFailure::NOT_FOUND =>
                "Le serveur de support ne répond pas à l'adresse configurée{$status} : le module qui reçoit les "
                    . "tickets n'y est pas actif. Vérifiez la destination du support." . self::KEPT_INPUT,
            ReceiverFailure::SERVER_ERROR =>
                "Le serveur de support a répondu par une erreur{$status}. Réessayez plus tard." . self::KEPT_INPUT,
            default =>
                "Le serveur de support est injoignable pour le moment. Aucun ticket n'a été créé ; vous pouvez "
                    . "réessayer." . self::KEPT_INPUT,
        };
    }

    /**
     * « Le ticket est intact » is in every one of them on purpose: the
     * separate call exists so a failed upload costs nothing, and an
     * administrator reading an error has to know that before deciding
     * whether to start over.
     */
    public static function forArchive(SupportTicketResult $result): string
    {
        $reason = (string) $result->failureReason;
        $status = $result->httpStatus !== null ? sprintf(' (HTTP %d)', $result->httpStatus) : '';
        $intact = ' Le ticket est intact.';

        return match ($reason) {
            SupportArchiveSender::FAILURE_NOT_ACKNOWLEDGED =>
                "Cochez la case de transmission pour envoyer l'archive." . $intact,
            SupportArchiveSender::FAILURE_NO_ARCHIVE =>
                "Aucune archive de diagnostic n'est disponible : générez-en une d'abord." . $intact,
            SupportArchiveSender::FAILURE_UNREADABLE_ARCHIVE =>
                "L'archive conservée est illisible : générez-en une nouvelle." . $intact,
            SupportArchiveSender::FAILURE_UNMASKED_ARCHIVE =>
                "L'archive conservée a été produite avant le masquage des jetons dans les journaux du serveur "
                    . "(liens de connexion, flux d'agenda, partages) : elle n'est pas transmise telle quelle. "
                    . "Générez-en une nouvelle, puis réessayez." . $intact,
            SupportArchiveSender::FAILURE_REFUSED =>
                self::refusedArchive($result->receiverReason) . $intact,
            SupportArchiveSender::FAILURE_MALFORMED_ANSWER =>
                "Le serveur de support a répondu quelque chose d'inattendu. Réessayez plus tard." . $intact,
            ReceiverFailure::ACCESS_DENIED =>
                "Le serveur de support ne reconnaît pas cette installation{$status} : réessayer ne changera rien. "
                    . "Signalez-le au mainteneur par un autre moyen." . $intact,
            ReceiverFailure::NOT_FOUND =>
                "Le serveur de support ne répond pas à l'adresse configurée{$status} : le module qui reçoit les "
                    . "archives n'y est pas actif." . $intact,
            ReceiverFailure::SERVER_ERROR =>
                "Le serveur de support a répondu par une erreur{$status}. Réessayez plus tard." . $intact,
            default =>
                "L'archive n'a pas pu être transmise (serveur injoignable ou envoi trop long)." . $intact
                    . " Vous pouvez réessayer.",
        };
    }

    private static function refusedTicket(?string $receiverReason): string
    {
        return match ($receiverReason) {
            'malformed_payload' =>
                "Le serveur de support n'a pas pu lire le ticket : la description ou l'adresse de contact est "
                    . "incomplète. Complétez-les, puis réessayez.",
            'unknown_category' =>
                "Le serveur de support ne connaît pas cette catégorie : choisissez-en une autre dans la liste, "
                    . "qui vient d'être mise à jour, puis réessayez.",
            'rate_limited' =>
                "Trop de tickets ont été envoyés récemment depuis cette installation : réessayez dans une heure.",
            'payload_too_large' =>
                "Le ticket est trop volumineux pour le serveur de support : raccourcissez la description, puis "
                    . "réessayez.",
            'insecure_transport' =>
                "Le serveur de support n'accepte les tickets qu'en HTTPS : vérifiez la destination du support.",
            'unauthenticated' =>
                "Le serveur de support ne reconnaît pas cette installation : réessayer ne changera rien. "
                    . "Signalez-le au mainteneur par un autre moyen.",
            default =>
                "Le serveur de support a refusé le ticket sans en donner un motif connu de cette version. "
                    . "Réessayez plus tard.",
        };
    }

    private static function refusedArchive(?string $receiverReason): string
    {
        return match ($receiverReason) {
            'unknown_ticket' =>
                "Le serveur de support ne retrouve pas ce ticket : l'archive ne peut pas y être rattachée.",
            'archive_too_large' =>
                "L'archive est trop volumineuse pour le serveur de support : générez-en une plus légère.",
            'archive_empty' =>
                "L'archive est vide : générez-en une nouvelle.",
            'archive_already_received' =>
                "Le serveur de support a déjà reçu une archive pour ce ticket.",
            'archive_storage_full' =>
                "Le serveur de support n'a plus de place pour recevoir l'archive pour le moment : réessayez plus "
                    . "tard.",
            'rate_limited' =>
                "Trop d'envois ont eu lieu récemment depuis cette installation : réessayez dans une heure.",
            'unauthenticated' =>
                "Le serveur de support ne reconnaît pas cette installation : réessayer ne changera rien.",
            default =>
                "Le serveur de support a refusé l'archive sans en donner un motif connu de cette version.",
        };
    }
}
