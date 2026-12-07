<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * A follow-up posted from a page shown before the request changed
 * (chantier RGPD, IT-10): refused, so that it cannot overwrite what
 * somebody else recorded. Apart from the other refusals because the page
 * answers it differently — the request as it now stands, and what was
 * typed beside it to be copied, rather than the form reopened on a state
 * that is no longer the request's.
 *
 * Its one message is written in {@see PrivacyRequestService::update()},
 * French, naming nothing typed.
 */
final class PrivacyRequestStaleException extends PrivacyRequestInputException
{
}
