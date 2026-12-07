<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What the core tells every provider about the erasure under way, besides
 * whom it is about.
 *
 * - `origin` and `now` — so a provider computes the deadline of what it
 *   keeps from one clock, the engine's;
 * - **the business references other modules delete** (D4). The orchestrator
 *   asks every provider once with none, collects the references their
 *   previews say they delete, and asks again with the union until nothing
 *   new appears ({@see PrivacyOrchestrator::erasurePreview()}). A module
 *   whose rows hang off another module's record (inbound mail's messages
 *   filed under a booking) deletes them when it finds that record here;
 * - `requestId` — the data-subject request an erasure answers (IT-11), so
 *   the engine's journal lines name it. Null for the retention purge.
 *
 * Immutable: {@see withDeletedReferences()} returns a new context.
 */
final class ErasureContext
{
    /** @var array<string, BusinessReference> */
    private array $deletedReferences = [];

    /**
     * @param array<BusinessReference> $deletedReferences
     */
    public function __construct(
        public readonly ErasureOrigin $origin,
        public readonly \DateTimeImmutable $now,
        array $deletedReferences = [],
        public readonly ?int $requestId = null
    ) {
        foreach ($deletedReferences as $reference) {
            $this->deletedReferences[$reference->key()] = $reference;
        }
    }

    /** @return list<BusinessReference> */
    public function deletedReferences(): array
    {
        return array_values($this->deletedReferences);
    }

    /**
     * The references $consumerId's records are deleted under — what a
     * module whose rows hang off that consumer's records looks for.
     *
     * @return list<string>
     */
    public function deletedReferencesOf(string $consumerId): array
    {
        $references = [];
        foreach ($this->deletedReferences as $reference) {
            if ($reference->consumerId === $consumerId) {
                $references[] = $reference->reference;
            }
        }

        return $references;
    }

    public function isDeleted(string $consumerId, string $reference): bool
    {
        return isset($this->deletedReferences[(new BusinessReference($consumerId, $reference))->key()]);
    }

    /**
     * This context, with $references added to those already known.
     *
     * @param array<BusinessReference> $references
     */
    public function withDeletedReferences(array $references): self
    {
        return new self(
            $this->origin,
            $this->now,
            [...array_values($this->deletedReferences), ...$references],
            $this->requestId
        );
    }
}
