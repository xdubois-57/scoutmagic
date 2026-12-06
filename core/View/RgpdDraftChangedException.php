<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\View;

/**
 * The AI draft named by a token is no longer the stored one — consumed by
 * another save, discarded, or replaced by a newer run — so publishing it is
 * refused (RgpdGenerationRunner::consumeDraft()). Its own type, so that the
 * page catches this refusal and nothing else: a PDOException or a
 * SettingException is a RuntimeException too, and an infrastructure failure
 * must not be told to the superadmin as « le brouillon a changé ».
 */
final class RgpdDraftChangedException extends \RuntimeException
{
}
