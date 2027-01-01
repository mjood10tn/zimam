<?php

namespace App\Github;

/** Why a call to GitHub failed. */
enum GithubErrorKind: string
{
    // Worth waiting for: GithubError::mayRetry().
    case Unreachable = 'unreachable';
    case RateLimited = 'rate_limited';

    // Refused: asking again gives the same answer.
    case Unauthorized = 'unauthorized';
    case Forbidden = 'forbidden';
    case Suspended = 'suspended';
    case NotFound = 'not_found';
    case Invalid = 'invalid';
    case Unexpected = 'unexpected';
}
