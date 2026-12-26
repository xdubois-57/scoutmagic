<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Client;

/**
 * What the pages showing « Taille maximale d'un message relevé » say when
 * the value is more than the server's memory can honour (issue #2102).
 */
final class MessageSizeAdvice
{
    /** @param string|null $memoryLimit null reads this server's own */
    public static function warningFor(string $megabytes, ?string $memoryLimit = null): ?string
    {
        $memoryLimit ??= (string) ini_get('memory_limit');
        $advised = MessageShapeGuard::advisedMegabytes($memoryLimit);
        if ($advised === null || (int) $megabytes <= $advised) {
            return null;
        }

        return 'La taille maximale d\'un message relevé est réglée sur ' . (int) $megabytes . ' Mo, plus que ce que '
            . 'la mémoire de ce serveur permet de lire à coup sûr (' . $advised . ' Mo). Un message entre les deux '
            . 'peut rester « Non lu : trop volumineux ».';
    }
}
