<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Exception\QueryException;

/**
 * A session without a server: it keeps a transaction, records the
 * statements it gets and does what the test wrote for one of them. As with
 * mysqlnd, the handle learns that the transaction is over from the next
 * answer without an error.
 */
final class ScriptedSession implements DriverConnection
{
    /** @var list<string> */
    public array $received = [];

    public bool $open = false;

    public bool $openOnTheHandle = false;

    /** @param array<string, \Closure(self): void> $script what happens on a statement, by its SQL; COMMIT, ROLLBACK and LAST ID too */
    public function __construct(private readonly array $script = []) {}

    #[\Override]
    public function prepare(string $sql): Statement
    {
        throw QueryException::prepareFailed();
    }

    #[\Override]
    public function exec(string $sql): int
    {
        $this->received[] = $sql;
        $this->play($sql);
        $this->openOnTheHandle = $this->open;

        return 1;
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string
    {
        $this->received[] = 'LAST ID';
        $this->play('LAST ID');

        return '0';
    }

    #[\Override]
    public function beginTransaction(): void
    {
        $this->received[] = 'BEGIN';
        $this->open = $this->openOnTheHandle = true;
    }

    #[\Override]
    public function commit(): void
    {
        $this->received[] = 'COMMIT';
        $this->play('COMMIT');
        $this->open = $this->openOnTheHandle = false;
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->received[] = 'ROLLBACK';
        $this->play('ROLLBACK');
        $this->open = $this->openOnTheHandle = false;
    }

    #[\Override]
    public function nativeConnection(): \PDO
    {
        return new class ($this) extends \PDO {
            public function __construct(private readonly ScriptedSession $session) {}

            #[\Override]
            public function inTransaction(): bool
            {
                return $this->session->openOnTheHandle;
            }
        };
    }

    private function play(string $sql): void
    {
        if (isset($this->script[$sql])) {
            ($this->script[$sql])($this);
        }
    }
}
