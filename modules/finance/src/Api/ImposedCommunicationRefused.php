<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * A receivable was not raised because of what the person entered — the
 * communication, or the movements ticked, no longer what the check showed
 * (issue #2201). The sentence is for them, unlike another FinanceException
 * raised on the way, which is about the account's settings.
 */
class ImposedCommunicationRefused extends FinanceException
{
}
