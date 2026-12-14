<?php

declare(strict_types=1);

namespace Modules\InboundMail\Service;

/**
 * Another pass is writing this message's attachments right now (issue
 * #1466): the scheduled relève and « Relever le courrier maintenant »
 * reading the same box at once.
 *
 * Thrown by `MailboxSyncService::store()` and caught by `readFolder()`,
 * which stops the folder at that message with the cursor short of it:
 * the next pass reads it again, and finds it finished or its claim
 * abandoned. Never a failure of the box, and never journalled — two
 * passes meeting is routine.
 *
 * @internal
 */
final class AttachmentsBeingWrittenElsewhere extends \RuntimeException
{
}
