<?php

namespace App\Mcp;

/** What a tool's call does (D4). */
enum ToolKind
{
    case Read;

    /** Needs Write and runs at once. */
    case Write;

    /** Needs Write, and the owner's approval each time (D6). */
    case Approval;

    /** The same, but runs at once on a site this tool is still setting up (D7). */
    case SetupApproval;
}
