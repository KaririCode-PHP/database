<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Resilience;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\LockTimeoutException;

/**
 * Decides which database failures are worth another attempt and how long
 * to wait: connection failures and losses, deadlocks (6035) and lock
 * timeouts (6036). Configuration errors (bad credentials, unknown
 * database) never retry.
 *
 * Preconditions: $maxAttempts counts the first attempt (3 means two
 * retries); negative delays act as 0. A lost session (6011) needs a new
 * connection before the next attempt. When it was lost during a commit,
 * the server may have stored the transaction: check that before you repeat
 * a write.
 *
 * Thread-safety: immutable; safe to share.
 *
 * Side effects: delayMilliseconds() draws from random_int() (CSPRNG).
 *
 * The delay uses "full jitter": uniform between 0 and the exponential
 * ceiling, which spreads the retries of many clients.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
 * use KaririCode\Database\Exception\CredentialsRejectedException;
 * use KaririCode\Database\Exception\DeadlockException;
 *
 * $policy = new TransientFailureRetryPolicy(maxAttempts: 3, baseDelayMilliseconds: 100);
 * $deadlock = DeadlockException::brokenByServer();
 *
 * assert($policy->shouldRetry($deadlock, attempt: 1));
 * assert(!$policy->shouldRetry($deadlock, attempt: 3));
 * assert(!$policy->shouldRetry(CredentialsRejectedException::byServer(), attempt: 1));
 * assert($policy->delayMilliseconds($deadlock, attempt: 2) <= 200);   // random, up to 100 * 2
 * ```
 *
 * References: Spec V4.3.3 §31 (Contract\Resilience\RetryPolicy, contract
 * 2.10.0); Brooker (2015) on backoff and jitter.
 *
 * @see https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/
 * @since 4.3.0
 *
 * @api
 */
final readonly class TransientFailureRetryPolicy implements RetryPolicy
{
    public function __construct(
        private int $maxAttempts = 3,
        private int $baseDelayMilliseconds = 100,
        private int $maxDelayMilliseconds = 2_000,
    ) {}

    #[\Override]
    public function shouldRetry(\Throwable $error, int $attempt): bool
    {
        return $attempt < $this->maxAttempts && $this->isTransient($error);
    }

    #[\Override]
    public function delayMilliseconds(\Throwable $error, int $attempt): int
    {
        $exponential = $this->baseDelayMilliseconds * (1 << min(max($attempt - 1, 0), 20));
        $ceiling = max(0, min($this->maxDelayMilliseconds, $exponential));

        return random_int(0, $ceiling);
    }

    private function isTransient(\Throwable $error): bool
    {
        return $error instanceof ConnectionException || $error instanceof DeadlockException || $error instanceof LockTimeoutException;
    }
}
