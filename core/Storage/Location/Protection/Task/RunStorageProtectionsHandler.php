<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location\Protection\Task;

use Aws\Exception\AwsException;
use Core\Exception\UserFacingMessage;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Storage\Location\Backend\Drive\DriveAccessException;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\Backend\WebDav\WebDavAccessException;
use Core\Storage\Location\Protection\ProtectedCopier;
use Core\Storage\Location\Protection\ProtectionPass;
use Core\Storage\Location\Protection\ProtectionPassTotals;
use Core\Storage\Location\Protection\StorageInventoryStore;
use Core\Storage\Location\Protection\StorageProtection;
use Core\Storage\Location\Protection\StorageProtectionRepository;
use Core\Storage\Location\StorageLocationRepository;

/**
 * The nightly pass over every declared protection.
 *
 * **One task for all of them, not one per relation.** A unit has two or
 * three protections at most, and a chain per relation would be three
 * chains to arm, three to re-arm, and three ways for one to stop ticking
 * without anybody noticing. The cadence stays per relation —
 * {@see StorageProtection::isDue()} is what decides — and this handler
 * only decides how often to come and ask.
 *
 * **It re-arms with a delay of zero whenever work is left**, which is the
 * shape {@see \Core\Notification\Task\SendNotificationsHandler} uses: a
 * pass that stopped on its time budget must be picked up on the next tick
 * rather than tomorrow night, or a large gallery would advance by twenty
 * seconds a day and never finish its first copy.
 */
class RunStorageProtectionsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'run_storage_protections';
    public const REFERENCE = 'auto';

    /**
     * Twenty seconds, the same figure the notification fan-out and the
     * off-site send work to. Not invented here: a second number for the
     * same constraint would be a second number to keep right.
     */
    public const TIME_BUDGET_SECONDS = 20;

    /**
     * How long to wait before asking again when nothing was due.
     *
     * An hour, not a day: the cadence is per relation and can be shorter
     * than a day, and a chain that only woke once a day could not honour
     * one that asks for six hours.
     */
    public const IDLE_INTERVAL_SECONDS = 3600;

    public function __construct(
        private readonly ?ProtectionPass $pass = null,
        private readonly ?\Closure $now = null
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $protections = new StorageProtectionRepository($pdo);
        $locations = new StorageLocationRepository($pdo, $context->encryption);
        $backends = new StorageBackendFactory($locations, $context->storagePath);
        $pass = $this->pass ?? new ProtectionPass(new StorageInventoryStore(), new ProtectedCopier());

        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $hasTimeLeft = static fn(): bool => microtime(true) < $deadline;
        $now = $this->now();

        $workLeft = false;

        foreach ($protections->findAll() as $protection) {
            if (!$protection->isDue($now)) {
                continue;
            }
            if (!$hasTimeLeft()) {
                // Due, but this run is out of time before it even
                // started: come straight back rather than waiting out the
                // idle interval with work pending.
                $workLeft = true;
                break;
            }

            $workLeft = $this->runOne($protection, $protections, $locations, $backends, $pass, $hasTimeLeft, $context)
                || $workLeft;
        }

        $this->scheduleNext($context, $payload, $workLeft);
    }

    /**
     * @return bool whether this protection has work left for the next run
     */
    private function runOne(
        StorageProtection $protection,
        StorageProtectionRepository $protections,
        StorageLocationRepository $locations,
        StorageBackendFactory $backends,
        ProtectionPass $pass,
        callable $hasTimeLeft,
        TaskContext $context
    ): bool {
        $source = $locations->findById($protection->sourceLocationId);
        $destination = $locations->findById($protection->destinationLocationId);
        if ($source === null || $destination === null) {
            // The relation outlived one of its ends. Nothing to do and
            // nothing to repair here: the row goes when the location does,
            // and a source deleted between two runs is exactly that.
            return false;
        }

        try {
            $result = $pass->run(
                $protection,
                $backends->create($source),
                $backends->create($destination),
                $source->label,
                $hasTimeLeft
            );
        } catch (\Throwable $e) {
            // **The working state is cleared by recordPassFailed(), which
            // is what D15 needs**: a pass that died mid-listing holds a
            // cursor into a listing it can no longer trust, and resuming
            // from it would carry that blindness into the next run.
            // **The message is gated at the WRITE site**, because this is
            // the pattern AGENTS.md names explicitly: a value written now
            // and rendered much later by a template (« last_error » on the
            // Stockage screen) has no display site left to gate it at. The
            // exceptions that actually reach here — a backend's
            // \RuntimeException naming a raw storage key, an AwsException
            // naming a bucket and a host — are not UserFacingException and
            // must not be quoted to an administrator.
            $reason = UserFacingMessage::from(
                $e,
                "La copie de secours n'a pas pu être poursuivie. Vérifiez que les deux emplacements "
                    . 'répondent, puis relancez un test depuis la page Stockage.'
            );
            $protections->recordPassFailed($protection->id, $reason, $protection->destinationLocationId);
            $this->journalFailure($context, $protection, $source->label, $destination->label, $e);

            return false;
        }

        // **Summed here, slice by slice**: the counters of one run start at
        // zero, and a pass over a large source is many runs (issue #1457).
        // What the previous slices did comes back out of the working state.
        $totals = ProtectionPassTotals::fromJson($protection->passTotals)->plus($result);

        if (!$result->finished) {
            $protections->recordPassProgress(
                $protection->id,
                $result->phase,
                $result->cursor,
                $result->pageLastKey,
                $result->seenCount,
                // The stamp the RUN used on its entries, not one computed
                // at persist time — see recordPassProgress()'s docblock.
                $result->passStartedAt,
                $totals,
                // Only while the relation still points where this pass
                // worked: the destination may have been changed meanwhile.
                $protection->destinationLocationId
            );

            return true;
        }

        $protections->recordPassCompleted($protection->id, $totals->failed, $protection->destinationLocationId);
        $this->journalCompletion($context, $source->label, $destination->label, $totals);

        return false;
    }

    private function journalCompletion(
        TaskContext $context,
        string $sourceLabel,
        string $destinationLabel,
        ProtectionPassTotals $totals
    ): void {
        // **Counts, never keys.** A journal entry is carried by a support
        // package that leaves the installation, and an object key is a
        // path — which on a local location is a path somebody chose and
        // may well carry a person's name. What an administrator needs
        // from this line is how much moved, not which file: a failure is
        // counted under the CODE of its reason, never quoted.
        //
        // **The totals of the WHOLE pass**, summed over the slices it took
        // (issue #1457), and a warning as soon as one file could not be
        // copied: « 3 fichier(s) copié(s) » at `info` was what a pass that
        // had refused a file said, and nobody reads an `info` line.
        //
        // **The figures are always the pass's own**, refusal or not: the
        // flag is sticky over the slices (a refusal in one slice stays a
        // refusal of the pass), and a later slice may well have marked or
        // deleted — a line that dropped the counts would contradict the
        // context attached to it.
        $level = ($totals->failed > 0 || $totals->refusedMassDisappearance) ? 'warning' : 'info';
        $message = sprintf(
            'Copie de secours « %s » vers « %s » : %d fichier(s) copié(s), %d marqué(s) absent(s), '
            . '%d supprimé(s) de la copie',
            $sourceLabel,
            $destinationLabel,
            $totals->copied,
            $totals->markedAbsent,
            $totals->deleted
        );
        if ($totals->failed === 1) {
            $message .= ', et 1 fichier n\'a pas pu être copié (la cause est comptée dans le contexte de '
                . 'cette ligne ; il sera retenté à la prochaine passe)';
        } elseif ($totals->failed > 1) {
            $message .= sprintf(
                ', et %d fichiers n\'ont pas pu être copiés (la cause est comptée dans le contexte de '
                . 'cette ligne ; ils seront retentés à la prochaine passe)',
                $totals->failed
            );
        }
        $message .= '.';
        if ($totals->refusedMassDisappearance) {
            $message .= ' Au cours de cette passe, trop de fichiers ont disparu de la source d\'un seul '
                . 'coup : le balayage a refusé de les marquer comme absents. Vérifiez que la source '
                . 'répond correctement.';
        }

        $context->journal->log('core', 'storage_protection_pass', $level, $message, $totals->toArray());
    }

    private function journalFailure(
        TaskContext $context,
        StorageProtection $protection,
        string $sourceLabel,
        string $destinationLabel,
        \Throwable $cause
    ): void {
        // **The cause goes to the journal, which is where the page sends
        // the reader** — the location's page only ever shows the generic
        // sentence of UserFacingMessage. It is the exception's class and
        // the part of its message before the first colon: our backends
        // write « what failed: <key> », and the key is a path that may
        // carry a person's name, so it is cut off rather than quoted.
        $context->journal->log(
            'core',
            'storage_protection_failed',
            'warning',
            sprintf(
                'La copie de secours « %s » vers « %s » n\'a pas abouti. La cause technique est dans le '
                . 'contexte de cette ligne ; rien n\'a été supprimé de la copie.',
                $sourceLabel,
                $destinationLabel
            ),
            [
                'protection_id' => $protection->id,
                'error_class' => $cause::class,
                'error' => self::technicalCause($cause),
            ]
        );
    }

    /**
     * What an exception says WITHOUT the object key our backends append
     * after a colon, bounded — and what it WRAPS.
     *
     * **The provider's own words travel as `$previous`**: the Drive and
     * WebDAV exceptions carry a French sentence for the screen and keep
     * the diagnostic (« Google responded 401 », a cURL error) in the
     * previous exception, « reach the journal only ». Reading the top
     * message alone would log the sentence the page already shows, so the
     * chain is walked, each message cut the same way.
     */
    public static function technicalCause(\Throwable $cause): string
    {
        $parts = [];
        for ($link = $cause; $link !== null && count($parts) < 3; $link = $link->getPrevious()) {
            $message = $link instanceof AwsException ? self::describeAwsFailure($link) : $link->getMessage();
            // The two exceptions that CARRY a French sentence by contract
            // (every message a literal, no object key — see their class
            // docs) are kept whole: a colon in them is punctuation, and
            // cutting it would drop the very detail that names the fault.
            // Anything else is cut at its first colon, where our backends
            // append the object key.
            $keepWhole = $link instanceof WebDavAccessException || $link instanceof DriveAccessException;
            $colon = strpos($message, ':');
            if ($colon !== false && !$keepWhole) {
                $message = substr($message, 0, $colon);
            }
            $message = trim($message);
            if ($message !== '') {
                $parts[] = $message;
            }
        }

        return JournalService::fit(implode(' — ', $parts), 250);
    }

    /**
     * What an S3 refusal says, WITHOUT the SDK's own sentence: that one reads
     * `Error executing "PutObject" on "https://host/bucket/<object key>"; …`,
     * so it names the file, and its first colon sits inside `https:` — cutting
     * there would leave nothing useful. The operation, the provider's error
     * code and the HTTP status are the stable, key-free part; a request that
     * never got an answer (DNS, TLS) says so, its transport cause being the
     * previous exception.
     */
    private static function describeAwsFailure(AwsException $e): string
    {
        $operation = $e->getCommand()->getName();
        $code = (string) $e->getAwsErrorCode();
        $status = $e->getStatusCode();

        return sprintf(
            'S3 %s — %s%s',
            $operation,
            $code !== '' ? $code : 'no error code',
            $status !== null ? ' (HTTP ' . $status . ')' : ' (no response)'
        );
    }

    /**
     * **`rearmAfter()`, never `scheduleAfter()`.** The guarded twin is
     * what keeps one chain rather than one per run: an unguarded schedule
     * under a fixed reference leaves a second row behind every time, and
     * a recurring task then multiplies quietly until it is running
     * dozens of times a night.
     *
     * @param array<string, mixed> $payload
     */
    private function scheduleNext(TaskContext $context, array $payload, bool $workLeft): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));
        $scheduler->rearmAfter(
            'core',
            self::TASK_KEY,
            self::REFERENCE,
            $workLeft ? 0 : self::IDLE_INTERVAL_SECONDS,
            $payload
        );
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->now !== null ? ($this->now)() : new \DateTimeImmutable();

        return $now instanceof \DateTimeImmutable ? $now : new \DateTimeImmutable();
    }
}
