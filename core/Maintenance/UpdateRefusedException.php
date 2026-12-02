<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

/**
 * An update that was refused BEFORE a single file of the live site was
 * replaced (the archive is not the release that was announced, issue #1261).
 *
 * It is told apart from any other UpdateException on purpose: a failure
 * after files were replaced is undone by restoring the safety backup, which
 * puts the database back to its state from before the refusal was
 * journaled — the security line would vanish with it. Nothing was changed
 * here, so there is nothing to restore: the row simply ends failed.
 */
final class UpdateRefusedException extends UpdateException
{
}
