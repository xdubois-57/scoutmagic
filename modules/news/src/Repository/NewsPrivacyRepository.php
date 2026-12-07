<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the news module holds on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « news »): the form responses they sent or
 * that were sent for them, the articles they wrote, and the digest address
 * of a form when it is theirs.
 *
 * A response is the person's when it was sent from their account, for one
 * of their member years, or from one of their addresses (`contact_email`,
 * indexed under `news_contact_email`). The three lookups are unioned by
 * id, so a response found twice is counted once.
 */
class NewsPrivacyRepository
{
    /** The blind-index purpose of `news_form_responses.contact_email` (FormResponseRepository). */
    public const CONTACT_EMAIL_PURPOSE = 'news_contact_email';

    private PrivacyRows $rows;

    public function __construct(private readonly \PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     * @param list<string> $contactIndexes
     * @return list<int>
     */
    public function responseIdsOf(array $memberIds, array $accountIds, array $contactIndexes): array
    {
        $ids = [
            ...$this->rows->ids(
                'SELECT r.id FROM news_form_responses r JOIN member_years my ON my.id = r.member_year_id
                 WHERE my.member_id IN ({in})',
                $memberIds
            ),
            ...$this->rows->ids('SELECT id FROM news_form_responses WHERE user_account_id IN ({in})', $accountIds),
            // Found by the contact address alone, a response is the address
            // holder's only when it is for no member: one sent for a member
            // of the family is that member's ({@see addressOnlyResponseIdsOf()}).
            ...$this->rows->ids(
                'SELECT id FROM news_form_responses'
                    . ' WHERE member_year_id IS NULL AND contact_email_blind_index IN ({in})',
                $contactIndexes
            ),
        ];
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * The responses found by the contact address alone that were sent for
     * ANOTHER member — a brother's, on a family address. Never erased
     * automatically: the preview lists them to be checked by hand
     * (maintainer decision of 5 December 2026).
     *
     * @param list<int> $ownResponseIds what {@see responseIdsOf()} found
     * @param list<string> $contactIndexes
     * @return list<int>
     */
    public function addressOnlyResponseIdsOf(array $ownResponseIds, array $contactIndexes): array
    {
        $ids = array_values(array_diff(
            $this->rows->ids(
                'SELECT id FROM news_form_responses'
                    . ' WHERE member_year_id IS NOT NULL AND contact_email_blind_index IN ({in})',
                $contactIndexes
            ),
            $ownResponseIds
        ));
        sort($ids);

        return $ids;
    }

    /**
     * The responses, with their form's article and every answer, decrypted.
     *
     * @param list<int> $responseIds
     * @return list<array{article: string, submitted_at: string, contact_email: ?string, ticket: ?string,
     *     answers: string}>
     */
    public function responses(array $responseIds): array
    {
        $answers = [];
        foreach ($this->rows->fetchAll(
            'SELECT v.response_id, v.value, f.label FROM news_form_response_values v
             JOIN news_form_fields f ON f.id = v.field_id
             WHERE v.response_id IN ({in}) ORDER BY f.sort_order, f.id',
            $responseIds
        ) as $row) {
            $value = $this->rows->decrypt($row['value'], 'news_form_response_values.value');
            if ($value === null) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? '')) !== '' ? (string) $row['label'] : 'Réponse';
            $answers[(int) $row['response_id']][] = $label . ' : ' . $value;
        }

        return array_map(fn(array $row): array => [
            'article' => (string) $row['title'],
            'submitted_at' => (string) $row['submitted_at'],
            'contact_email' => $this->rows->decrypt($row['contact_email'], 'news_form_responses.contact_email'),
            'ticket' => $row['ticket_reference'] !== null ? (string) $row['ticket_reference'] : null,
            'answers' => implode(' ; ', $answers[(int) $row['id']] ?? []),
        ], $this->rows->fetchAll(
            'SELECT r.id, r.submitted_at, r.contact_email, r.ticket_reference, a.title
             FROM news_form_responses r JOIN news_forms fo ON fo.id = r.form_id
             JOIN news_articles a ON a.id = fo.news_article_id
             WHERE r.id IN ({in}) ORDER BY r.submitted_at, r.id',
            $responseIds
        ));
    }

    /**
     * The capped fields the responses answered: their running total must be
     * recounted once the responses are gone.
     *
     * @param list<int> $responseIds
     * @return list<int>
     */
    public function cappedFieldIdsOf(array $responseIds): array
    {
        return $this->rows->ids(
            'SELECT DISTINCT f.id FROM news_form_fields f JOIN news_form_responses r ON r.form_id = f.form_id
             WHERE f.capacity_max IS NOT NULL AND r.id IN ({in})',
            $responseIds
        );
    }

    /**
     * The answers go by their own cascade; deleted here first all the same,
     * so the count does not depend on the engine.
     *
     * @param list<int> $responseIds
     */
    public function deleteResponses(array $responseIds): int
    {
        $this->rows->execute('DELETE FROM news_form_response_values WHERE response_id IN ({in})', $responseIds);

        return $this->rows->execute('DELETE FROM news_form_responses WHERE id IN ({in})', $responseIds);
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{title: string, created_at: string}>
     */
    public function articlesOf(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'title' => (string) $row['title'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows->fetchAll(
            'SELECT title, created_at FROM news_articles WHERE created_by IN ({in}) ORDER BY created_at, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countArticlesOf(array $accountIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM news_articles WHERE created_by IN ({in})', $accountIds);
    }

    /** @param list<int> $accountIds */
    public function unlinkArticlesOf(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE news_articles SET created_by = NULL WHERE created_by IN ({in})',
            $accountIds
        );
    }

    /**
     * The forms whose daily summary goes to one of $addresses. The column
     * is a plain address (an often functional one, `news_forms.digest_email`),
     * compared normalised.
     *
     * @param list<string> $addresses normalised
     * @return list<int>
     */
    public function digestFormIdsOf(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }
        $wanted = array_fill_keys($addresses, true);
        $ids = [];
        $statement = $this->pdo->query(
            "SELECT id, digest_email FROM news_forms WHERE digest_email IS NOT NULL AND digest_email <> ''"
        );
        foreach ($statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (isset($wanted[EncryptionService::normalizeEmailForIndex((string) $row['digest_email'])])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * The title of each form's article.
     *
     * @param list<int> $formIds
     * @return list<string>
     */
    public function formArticleTitles(array $formIds): array
    {
        return array_map(static fn(array $row): string => (string) $row['title'], $this->rows->fetchAll(
            'SELECT a.title FROM news_forms f JOIN news_articles a ON a.id = f.news_article_id
             WHERE f.id IN ({in}) ORDER BY a.id',
            $formIds
        ));
    }

    /** @param list<int> $formIds */
    public function clearDigestAddresses(array $formIds): int
    {
        return $this->rows->execute('UPDATE news_forms SET digest_email = NULL WHERE id IN ({in})', $formIds);
    }
}
