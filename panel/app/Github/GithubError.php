<?php

namespace App\Github;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Every failure of a call to GitHub. It carries nothing from the request or
 * the answer, not even a previous exception: those can hold a token, a key or
 * a manifest code, and report() logs what an exception holds.
 */
final class GithubError extends RuntimeException
{
    public function __construct(
        public readonly GithubErrorKind $kind,
        public readonly ?CarbonImmutable $retryAt = null,
    ) {
        parent::__construct("GitHub request failed: {$kind->value}");
    }

    /** True when waiting can help; false when GitHub refused. retryAt is set when GitHub named a time, and for every rate limit. */
    public function mayRetry(): bool
    {
        return in_array($this->kind, [GithubErrorKind::Unreachable, GithubErrorKind::RateLimited], true);
    }
}
