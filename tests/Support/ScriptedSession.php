<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Support;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Exception\PreparationFailedException;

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

    /** Whether PDO reads every row of a result with the answer; without it, the rows stay on the server until they are read. */
    public bool $buffered = true;

    /**
     * @param array<string, \Closure(self): void> $script what happens on a statement, by its SQL; COMMIT, ROLLBACK and LAST ID too
     * @param ?Result $result what each prepared statement returns; without one, none can be prepared
     */
    public function __construct(
        private readonly array $script = [],
        private readonly ?Result $result = null,
    ) {}

    #[\Override]
    public function prepare(string $sql): Statement
    {
        return new class ($this, $sql, $this->result ?? throw PreparationFailedException::inDriver()) implements Statement {
            public function __construct(
                private readonly ScriptedSession $session,
                private readonly string $sql,
                private readonly Result $result,
            ) {}

            #[\Override]
            public function bindValue(int|string $param, mixed $value, int $type = 2): void {}

            #[\Override]
            public function execute(?array $params = null): Result
            {
                $this->session->exec($this->sql);

                return $this->result;
            }
        };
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

            #[\Override]
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_DRIVER_NAME ? 'mysql' : $this->session->buffered;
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
