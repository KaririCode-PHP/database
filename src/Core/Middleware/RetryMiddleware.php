<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Middleware;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Database\Contract\Driver;
use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Middleware;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * Retries a connect that failed for a transient reason (refused, lost or
 * full server) with backoff from a RetryPolicy. Only the connect is
 * retried: no statement has run yet, so a retry cannot repeat a write.
 *
 * Preconditions: wrap TenancyMiddleware (ADR-002), so each attempt runs
 * the tenant switch again. Wrong credentials and an unknown database are
 * ConfigurationException and are not retried.
 *
 * Thread-safety: stateless; safe to share.
 *
 * Side effects: sleeps between attempts (usleep()).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\Driver;
 * use KaririCode\Database\Contract\DriverConnection;
 * use KaririCode\Database\Core\Driver\PdoSqliteDriver;
 * use KaririCode\Database\Core\Middleware\RetryMiddleware;
 * use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
 * use KaririCode\Database\Exception\ConnectionFailedException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $flaky = new class implements Driver {
 *     public int $attempts = 0;
 *
 *     public function connect(ConnectionParams $params): DriverConnection
 *     {
 *         if (++$this->attempts === 1) {
 *             throw ConnectionFailedException::toServer();
 *         }
 *
 *         return (new PdoSqliteDriver())->connect($params);
 *     }
 * };
 * $policy = new TransientFailureRetryPolicy(maxAttempts: 5, baseDelayMilliseconds: 1);
 *
 * (new RetryMiddleware($policy))->wrap($flaky)->connect(new ConnectionParams(driver: 'pdo_sqlite'));
 *
 * assert($flaky->attempts === 2);
 * ```
 *
 * References: ADR-002; Spec V4.3.3 §31 (Contract\Resilience\RetryPolicy).
 *
 * @see https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/
 *
 * @api
 */
final class RetryMiddleware implements Middleware
{
    public function __construct(
        private readonly RetryPolicy $policy = new TransientFailureRetryPolicy(),
    ) {}

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->policy) implements Driver {
            public function __construct(
                private readonly Driver $inner,
                private readonly RetryPolicy $policy,
            ) {}

            /**
             * Retries the connect only: no transaction is open yet, so a retry
             * cannot repeat a write.
             */
            #[\Override]
            public function connect(ConnectionParams $params): DriverConnection
            {
                for ($attempt = 1; ; ++$attempt) {
                    try {
                        return $this->inner->connect($params);
                    } catch (ConnectionException $e) {
                        if (!$this->policy->shouldRetry($e, $attempt)) {
                            throw $e;
                        }

                        usleep($this->policy->delayMilliseconds($e, $attempt) * 1000);
                    }
                }
            }
        };
    }
}
