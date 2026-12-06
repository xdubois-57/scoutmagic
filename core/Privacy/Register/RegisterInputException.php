<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

/**
 * A register entry the superadmin typed that cannot be kept as it is — a
 * required field left empty, a text too long, a processing the site does
 * not declare (chantier RGPD, IT-08).
 *
 * Marked user-facing because every message is a French sentence written
 * at its `throw` site in {@see PrivacyRegisterService}, naming a field of
 * the form and never what was typed in it: the text may name a person,
 * and a flash message is no place for it either.
 */
final class RegisterInputException extends \InvalidArgumentException implements \Core\Exception\UserFacingException
{
}
