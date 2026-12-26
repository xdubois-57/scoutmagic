<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

/** A connection that lists the statements it was asked for, and passes them on. */
final class CountingPdo extends \PDO
{
    /** @var list<string> */
    public array $statements = [];
    /** Called before each statement is prepared: what another request does meanwhile. */
    public ?\Closure $meanwhile = null;

    public function __construct(private \PDO $inner)
    {
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->statements[] = $query;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)($query, $this->inner);
        }

        return $this->inner->prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->statements[] = $query;

        return $this->inner->query($query);
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;

        return $this->inner->exec($statement);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->inner->getAttribute($attribute);
    }
}
