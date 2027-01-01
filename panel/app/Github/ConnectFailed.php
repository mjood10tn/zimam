<?php

namespace App\Github;

use RuntimeException;

/** Why connecting an account ended without one, in words for the owner. */
final class ConnectFailed extends RuntimeException
{
    /** @param  ?string  $link  where GitHub has the app that is left over */
    public function __construct(string $message, public readonly ?string $link = null)
    {
        parent::__construct($message);
    }
}
