<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Modules\News\Repository\Article;

/** What Service\ArticleDuplicator made (issue #1775). */
final class ArticleDuplication
{
    public function __construct(
        public readonly Article $copy,
        // The source named a Finances account or category the picker no
        // longer offers: the copy has none, and the person chooses again.
        public readonly bool $financeLeftOut
    ) {
    }
}
