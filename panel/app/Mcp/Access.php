<?php

namespace App\Mcp;

/** The two boxes of a row on the approval page (D1). Write includes Read. */
enum Access: string
{
    case Read = 'read';
    case Write = 'write';
}
