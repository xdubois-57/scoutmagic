<?php

declare(strict_types=1);

namespace Tests\Modules\News;

class NewsTestHelper
{
    /**
     * Puts an article online, as « Publier » would a minute ago — an
     * article is created as a draft (issue #845), and most tests are about
     * one readers can already see.
     */
    public static function publish(\PDO $pdo, int $articleId): int
    {
        $statement = $pdo->prepare(
            "UPDATE news_articles SET status = 'published', published_at = ? WHERE id = ?"
        );
        $statement->execute([(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $articleId]);

        return $articleId;
    }

    public static function createTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE news_articles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            summary TEXT NULL,
            image_file_id INTEGER NULL,
            visibility TEXT NOT NULL DEFAULT "public",
            has_form INTEGER NOT NULL DEFAULT 0,
            is_indexed INTEGER NOT NULL DEFAULT 0,
            seo_keywords TEXT NULL,
            seo_stop_date TEXT NULL,
            short_url_code TEXT NULL,
            status TEXT NOT NULL DEFAULT "published",
            published_at TEXT NULL DEFAULT CURRENT_TIMESTAMP,
            publication_notice_pending INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            imported_at TEXT NULL,
            import_source TEXT NULL,
            FOREIGN KEY (created_by) REFERENCES user_accounts(id)
        )');

        $pdo->exec('CREATE TABLE news_forms (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            news_article_id INTEGER NOT NULL UNIQUE,
            access TEXT NOT NULL DEFAULT "identified",
            response_limit TEXT NOT NULL DEFAULT "unlimited",
            opens_at TEXT NULL,
            closes_at TEXT NULL,
            is_force_closed INTEGER NOT NULL DEFAULT 0,
            response_role_min TEXT NOT NULL DEFAULT "chief",
            digest_email TEXT NULL,
            issues_ticket INTEGER NOT NULL DEFAULT 0,
            event_date TEXT NULL,
            event_location TEXT NULL,
            last_digest_sent_at TEXT NULL,
            finance_account_id INTEGER NULL,
            finance_category_id INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (news_article_id) REFERENCES news_articles(id)
        )');

        $pdo->exec('CREATE TABLE news_form_fields (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_id INTEGER NOT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            field_type TEXT NOT NULL,
            label TEXT NULL,
            is_required INTEGER NOT NULL DEFAULT 0,
            options_source TEXT NULL,
            options_manual TEXT NULL,
            capacity_max INTEGER NULL,
            capacity_used REAL NOT NULL DEFAULT 0,
            capacity_peak INTEGER NULL,
            price_per_unit REAL NULL,
            confirmation_text TEXT NULL,
            FOREIGN KEY (form_id) REFERENCES news_forms(id)
        )');

        $pdo->exec('CREATE TABLE news_form_responses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_id INTEGER NOT NULL,
            user_account_id INTEGER NULL,
            member_year_id INTEGER NULL,
            contact_email BLOB NOT NULL,
            contact_email_blind_index TEXT NOT NULL,
            structured_communication TEXT NULL,
            receivable_id INTEGER NULL,
            ticket_reference TEXT NULL UNIQUE,
            ticket_used_at TEXT NULL,
            invalid_quantity_flagged_at TEXT NULL,
            manual_token TEXT NULL UNIQUE,
            confirmation_amount_cents INTEGER NULL,
            confirmation_sent_at TEXT NULL,
            submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NULL,
            FOREIGN KEY (form_id) REFERENCES news_forms(id)
        )');

        $pdo->exec('CREATE TABLE news_form_response_values (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            response_id INTEGER NOT NULL,
            field_id INTEGER NOT NULL,
            value BLOB NULL,
            FOREIGN KEY (response_id) REFERENCES news_form_responses(id),
            FOREIGN KEY (field_id) REFERENCES news_form_fields(id)
        )');
    }
}
