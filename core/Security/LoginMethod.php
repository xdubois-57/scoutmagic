<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * The three ways a person signs in (ARCHITECTURE.md §5), as the journal
 * names them in the `method` context of `login_success` and
 * `login_refused_no_active_member` (issue #1458).
 *
 * The values are journal vocabulary, read by whoever filters the journal
 * on a method; they are not the `last_login_method` cookie's values
 * (Core\Security\LastLoginMethodCookie, `magic-link`), which predate this
 * and are read back by the login page.
 */
enum LoginMethod: string
{
    case MagicLink = 'magic_link';
    case Password = 'password';
    case Passkey = 'passkey';

    /** How the journal line of a successful login reads. */
    public function successDescription(): string
    {
        return match ($this) {
            self::MagicLink => 'Connexion par lien magique',
            self::Password => 'Connexion par mot de passe',
            self::Passkey => 'Connexion par passkey',
        };
    }

    /** How the journal line of a login refused at the active-member gate reads. */
    public function refusalDescription(): string
    {
        return match ($this) {
            self::MagicLink => 'Connexion par lien magique refusée : aucun membre actif associé au compte',
            self::Password => 'Connexion par mot de passe refusée : aucun membre actif associé au compte',
            self::Passkey => 'Connexion par passkey refusée : aucun membre actif associé au compte',
        };
    }
}
