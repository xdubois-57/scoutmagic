<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;

class TaskContext
{
    public function __construct(
        public readonly Connection $connection,
        public readonly EncryptionService $encryption,
        public readonly MailService $mailService,
        public readonly JournalService $journal,
        public readonly SettingService $settings,
        public readonly UserAccountRepository $userAccounts,
        public readonly string $storagePath,
        public readonly ?NotificationService $notifications = null,
        private readonly ?TaskCapabilities $capabilities = null,
        /**
         * How fast the mailing lane may go right now
         * (Core\Mail\Transport\BulkCadence, ARCHITECTURE.md §8.106).
         *
         * Nullable for the same reason `$notifications` is: a test
         * double builds a context without one, and a handler must
         * degrade rather than fatal. It carries numbers and a provider's
         * name — never a credential; a relay's password is read in one
         * place, `TransportConfigurator`, and is on no object that
         * reaches a handler.
         *
         * On the context rather than rebuilt by each handler because a
         * handler is auto-resolved with `new $class()` and receives only
         * this object — the same reason `MailService` is here.
         */
        public readonly ?\Core\Mail\Transport\BulkCadence $bulkCadence = null,
        /**
         * Where the modules declare their RGPD providers (chantier #1672,
         * IT-02): the module manager, handed over by
         * `public/scheduler-bootstrap.php` — the one place both composition
         * roots build this context — so the providers are the same under
         * cron as on a page, by construction. Null in a test double or a
         * fallback context; {@see privacy()} then answers for the core
         * alone and SAYS so in every report, rather than skipping the
         * modules in silence.
         */
        ?\Core\Privacy\ModulePrivacySource $privacySource = null
    ) {
        $this->passEnd = new PassEndRequest();
        // Built here so it can be readonly like everything else on the
        // context; it costs two objects — the registry reads no manifest
        // and builds no provider until it is first asked.
        $this->privacy = new \Core\Privacy\PrivacyOrchestrator(
            new \Core\Privacy\PrivacyProviderRegistry($privacySource, $this),
            $settings,
            \Core\Privacy\Erasure\ErasureServices::fromContext($this)
        );
    }

    private readonly \Core\Privacy\PrivacyOrchestrator $privacy;

    /** What the task running now asked of the rest of its pass (issue #1440). */
    private readonly PassEndRequest $passEnd;

    /**
     * Ask the pass running this task to stop once the task returns —
     * because the task is replacing the code or the database the pass
     * stands on ({@see PassEnd}). Called BEFORE the replacement starts, so
     * that a task which throws half-way still ends the pass: a half
     * replaced tree or database is no better ground for the next task.
     *
     * Asked twice, the stronger request wins ({@see PassEnd::strongest()}).
     */
    public function endPass(PassEnd $remaining): void
    {
        $this->passEnd->ask($remaining);
    }

    /**
     * The request made by the task that just ran, cleared as it is read so
     * that it never outlives that task. For {@see SchedulerRunner} alone.
     */
    public function takePassEnd(): ?PassEnd
    {
        return $this->passEnd->take();
    }

    /**
     * The RGPD orchestrator (Core\Privacy): what the site processes, what
     * it holds on a person, what erasing them would do — every provider
     * instantiated from this context, on first use.
     */
    public function privacy(): \Core\Privacy\PrivacyOrchestrator
    {
        return $this->privacy;
    }

    /**
     * Another module's capability, published under its `Api\` namespace
     * and registered by the scheduler bootstrap — or null when it was
     * never registered, its providing module is disabled right now, or
     * this context carries no capabilities at all (a test double). A
     * handler treats null exactly like a nullable constructor dependency
     * on the HTTP path: the feature is simply unavailable
     * (ARCHITECTURE.md §7.5, applied to the scheduled path).
     *
     * Explicit and typed — `getOptional(LlmConnectorInterface::class)` —
     * never a free string, and never a generic container (see
     * TaskCapabilities' own docblock).
     *
     * @template T of object
     * @param class-string<T> $interface
     * @return T|null
     */
    public function getOptional(string $interface): ?object
    {
        return $this->capabilities?->resolve($interface);
    }

    /**
     * $moduleId's answer to a core hook several modules implement, each
     * for what it sent itself (`TaskCapabilities::registerPerModule()`,
     * issue #2188) — null when that module registered none, is not
     * enabled right now, or this context carries no capabilities.
     *
     * @template T of object
     * @param class-string<T> $interface
     * @return T|null
     */
    public function getOptionalFor(string $interface, string $moduleId): ?object
    {
        return $this->capabilities?->resolveForModule($interface, $moduleId);
    }

    /**
     * Another module's capability for ERASING what that module still holds
     * about a business object of the caller's — available whether or not
     * the module is enabled (null when it was never registered, when its
     * module was never installed on this site, or when this context
     * carries no capabilities).
     *
     * A disabled module keeps its data and its schema, so a retention
     * purge that stops at « the module is off » leaves the rows and the
     * files behind with no deadline (#1682). Never a way to make a
     * disabled module do anything else: use {@see getOptional()}.
     *
     * @template T of object
     * @param class-string<T> $interface
     * @return T|null
     */
    public function getForErasure(string $interface): ?object
    {
        return $this->capabilities?->resolveForErasure($interface);
    }

    /**
     * Whether a module is enabled right now — re-read on every call, since
     * the enabled set can change mid-request on the Modules page. False
     * when this context carries no capabilities (a test double): a handler
     * must degrade on "don't know" exactly as it degrades on "disabled".
     *
     * The supported replacement for the raw
     * `SELECT enabled FROM module_registry` workaround a handler once had
     * to invent (Modules\Calendar\Task\AutoCreateRetroHandler).
     */
    public function isModuleEnabled(string $moduleId): bool
    {
        return $this->capabilities !== null && $this->capabilities->isModuleEnabled($moduleId);
    }
}
