<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

/**
 * What went with an article when ArticleService::delete() removed it
 * (issue #1505): the counts the journal line records, never names or
 * titles (SECURITY.md §11).
 */
final readonly class ArticleDeletion
{
    public function __construct(
        public int $responsesDeleted,
        public int $receivablesDeleted,
        public int $filesDeleted
    ) {
    }
}
