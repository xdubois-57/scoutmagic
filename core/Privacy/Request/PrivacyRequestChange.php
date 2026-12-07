<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * What a save of a data-subject request did (chantier RGPD, IT-10), in the
 * words the journal may hold: the request's id, its type and status, and
 * the KEYS of the fields that changed — never a value, which may name
 * somebody.
 */
final class PrivacyRequestChange
{
    /**
     * @param list<string> $fields keys of the fields that changed, `status` excluded
     */
    public function __construct(
        public readonly int $requestId,
        public readonly ?PrivacyRequestType $type,
        public readonly ?PrivacyRequestStatus $status,
        public readonly array $fields = [],
        public readonly bool $statusChanged = false,
        public readonly bool $created = false
    ) {
    }

    /** Nothing was written: the form said what the request already said. */
    public function isEmpty(): bool
    {
        return !$this->created && !$this->statusChanged && $this->fields === [];
    }

    /**
     * The journal's context: `request_id`, `type`, `status` — the roadmap's
     * three keys —, plus `fields` when asked.
     *
     * @return array<string, int|string|list<string>|null>
     */
    public function journalContext(bool $withFields = false): array
    {
        $context = [
            'request_id' => $this->requestId,
            'type' => $this->type?->value,
            'status' => $this->status?->value,
        ];
        if ($withFields) {
            $context['fields'] = $this->fields;
        }

        return $context;
    }
}
