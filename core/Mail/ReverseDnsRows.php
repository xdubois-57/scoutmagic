<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use Core\Service\DateInput;

/**
 * A remembered {@see ReverseDnsReading} as the two rows « Vérifier les
 * enregistrements » lists after SPF, DKIM and DMARC.
 *
 * The reading comes back from a setting: anything it does not hold reads as
 * « Non vérifié », never as a success.
 */
final class ReverseDnsRows
{
    private const BADGES = [
        ReverseDnsReading::OK => ['success', 'En place'],
        ReverseDnsReading::MISSING => ['warning', 'Manquant'],
        ReverseDnsReading::MISMATCH => ['warning', 'Ne correspond pas'],
        ReverseDnsReading::UNVERIFIED => ['secondary', 'Non vérifié'],
        ReverseDnsReading::NOT_APPLICABLE => ['secondary', 'Non applicable'],
    ];

    /** Why, when the two rows say it the same way. */
    private const REASONS = [
        ReverseDnsReading::UNKNOWN_ADDRESS => 'Le site ne sait pas encore de quelle adresse partent ses envois '
            . 'locaux. Il l’apprend quand un message envoyé localement revient dans une boîte relevée avec un '
            . 'SPF valide (module « Courrier entrant », voir « Les retours arrivent-ils ? »).',
        ReverseDnsReading::UNKNOWN_LANES => 'La liste des files d’envoi n’a pas pu être lue.',
        ReverseDnsReading::NO_ANSWER => 'Le résolveur n’a pas répondu à temps. Relancez la vérification.',
        ReverseDnsReading::NO_NAME => 'Sans nom obtenu par le DNS inverse, cette vérification ne peut pas être '
            . 'faite.',
        ReverseDnsReading::UNSUPPORTED_NAME => 'Le nom obtenu n’est pas un nom d’hôte valide (« _ » n’y est pas '
            . 'admis). Demandez à l’hébergeur du serveur de le corriger.',
        ReverseDnsReading::TOO_MANY_NAMES => 'Cette adresse porte plus de noms que le site n’en essaie, et aucun '
            . 'de ceux essayés ne renvoie vers elle.',
    ];

    private const NOT_APPLICABLE = 'Aucune file d’envoi n’utilise l’envoi local : le DNS inverse des relais est '
        . 'l’affaire de leur fournisseur.';

    /**
     * @param array<string, mixed>|null $reading what {@see DnsCheckMemory} kept
     * @return list<array{key: string, label: string, tone: string, status: string, explanation: string,
     *     lines: list<array{label: string, value: string}>}>
     */
    public static function from(?array $reading): array
    {
        if ($reading === null) {
            return [];
        }

        $address = self::text($reading['address'] ?? null);
        $at = DateInput::fromStorage(self::text($reading['at'] ?? null));
        $checked = [];
        if ($address !== '') {
            // Dated on its own: the daily pass refreshes the records above
            // and keeps this reading as the last button press left it.
            $checked[] = [
                'label' => 'Adresse d’envoi',
                'value' => $address . ($at === null ? '' : ' (vérifiée le ' . $at->format('d/m/Y à H:i') . ')'),
            ];
        }

        $ptr = is_array($reading['ptr'] ?? null) ? $reading['ptr'] : [];
        $names = array_values(array_filter(array_map(self::text(...), (array) ($ptr['names'] ?? []))));
        $forward = is_array($reading['forward'] ?? null) ? $reading['forward'] : [];
        $name = self::text($forward['name'] ?? null);
        $answers = array_values(array_filter(array_map(self::text(...), (array) ($forward['addresses'] ?? []))));

        $ptrLines = $checked;
        if ($names !== []) {
            $ptrLines[] = ['label' => 'Nom obtenu', 'value' => implode(', ', $names)];
        }
        $forwardLines = $checked;
        if ($name !== '') {
            $forwardLines[] = ['label' => 'Nom interrogé', 'value' => $name];
            $forwardLines[] = [
                'label' => 'Adresses obtenues',
                'value' => $answers === [] ? 'aucune' : implode(', ', $answers),
            ];
        }

        return [
            self::row('ptr', 'DNS inverse (PTR)', $ptr, $ptrLines, [
                ReverseDnsReading::OK => 'Cette adresse renvoie à un nom, ce que les destinataires attendent. '
                    . 'Cela ne garantit pas la délivrabilité.',
                ReverseDnsReading::MISSING => 'Aucun nom n’est associé à cette adresse, et des destinataires '
                    . 'peuvent classer ces messages en indésirables. Le DNS inverse ne se règle pas dans votre '
                    . 'zone DNS : demandez-le à l’hébergeur du serveur. Les envois continuent.',
            ]),
            self::row('forward', 'DNS direct (A/AAAA)', $forward, $forwardLines, [
                ReverseDnsReading::OK => 'Le nom obtenu renvoie bien vers l’adresse d’envoi.',
                ReverseDnsReading::MISMATCH => 'Le nom obtenu ne renvoie pas vers l’adresse d’envoi. Demandez à '
                    . 'l’hébergeur du serveur de faire correspondre les deux sens. Les envois continuent.',
            ]),
        ];
    }

    /**
     * @param array<mixed> $check
     * @param list<array{label: string, value: string}> $lines
     * @param array<string, string> $explanations by state
     * @return array{key: string, label: string, tone: string, status: string, explanation: string,
     *     lines: list<array{label: string, value: string}>}
     */
    private static function row(string $key, string $label, array $check, array $lines, array $explanations): array
    {
        $state = self::text($check['state'] ?? null);
        if (!isset(self::BADGES[$state])) {
            $state = ReverseDnsReading::UNVERIFIED;
        }
        [$tone, $status] = self::BADGES[$state];

        $explanation = match ($state) {
            ReverseDnsReading::UNVERIFIED => self::REASONS[self::text($check['reason'] ?? null)] ?? '',
            ReverseDnsReading::NOT_APPLICABLE => self::NOT_APPLICABLE,
            default => $explanations[$state] ?? '',
        };

        return [
            'key' => $key,
            'label' => $label,
            'tone' => $tone,
            'status' => $status,
            'explanation' => $explanation,
            'lines' => $lines,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
