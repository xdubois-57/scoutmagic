<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Fixtures;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * Two modules for the erasure engine's tests (RGPD IT-04), loaded with
 * require_once: one that really deletes a row of the person's — so a
 * rollback has something to put back — and one, erased after it, that
 * fails while erasing.
 */
final class ScribeDataProvider implements PersonalDataProvider
{
    private int $moduleIdCalls = 0;

    public function __construct(private readonly TaskContext $context)
    {
    }

    /**
     * Answers once — when the registry checks it — and throws after: the
     * engine erases under the registry's key and never asks again.
     */
    public function moduleId(): string
    {
        if (++$this->moduleIdCalls > 1) {
            throw new \LogicException('The engine asked a provider its module id again.');
        }

        return 'a_scribe';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return new ErasurePreview([
            new ErasurePreviewLine('notes', 'Notes', ErasureAction::Delete, $this->count($subject)),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (!$plan->covers('notes') || $subject->memberIds() === []) {
            return ErasureResult::nothing();
        }
        $placeholders = implode(',', array_fill(0, count($subject->memberIds()), '?'));
        $statement = $this->context->connection->getPdo()->prepare(
            "DELETE FROM member_notes WHERE member_id IN ({$placeholders})"
        );
        $statement->execute($subject->memberIds());

        return new ErasureResult($statement->rowCount(), 0);
    }

    private function count(PrivacySubject $subject): int
    {
        if ($subject->memberIds() === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($subject->memberIds()), '?'));
        $statement = $this->context->connection->getPdo()->prepare(
            "SELECT COUNT(*) FROM member_notes WHERE member_id IN ({$placeholders})"
        );
        $statement->execute($subject->memberIds());

        return (int) $statement->fetchColumn();
    }
}

final class FailingEraserDataProvider implements PersonalDataProvider
{
    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'z_failing';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return new ErasurePreview([new ErasurePreviewLine('things', 'Choses', ErasureAction::Delete, 1)]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        throw new \RuntimeException('Léa Dupont, 12 rue des Lilas');
    }
}

/**
 * Runs {@see $whileErasing} from inside its `erase()` — after the engine
 * asked the preview again, before the core deletes anything: the instant
 * another connection's write would slip between the two.
 */
final class InterleavingDataProvider implements PersonalDataProvider
{
    public static ?\Closure $whileErasing = null;

    public function __construct(TaskContext $context)
    {
    }

    public function moduleId(): string
    {
        return 'm_interleaving';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return new ErasurePreview([new ErasurePreviewLine('probe', 'Sonde', ErasureAction::Delete, 1)]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (self::$whileErasing !== null) {
            (self::$whileErasing)();
        }

        return ErasureResult::nothing();
    }
}
