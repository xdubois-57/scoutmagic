<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * The structured communication of a new receivable already belongs to one —
 * today's, or one deleted since (issue #2201). A communication names at most
 * one receivable for the whole life of the installation.
 *
 * Apart from its parent so that {@see StructuredCommunicationInterface::issue()} retries on this
 * refusal, and on this one only.
 */
class CommunicationAlreadyIssued extends FinanceException
{
}
