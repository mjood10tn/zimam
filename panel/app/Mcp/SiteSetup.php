<?php

namespace App\Mcp;

use App\Models\AiConnection;
use App\Models\Site;

/**
 * The time in which an AI tool may set up a site it created without asking
 * for each step (v1.1.0, D7): until a release goes live, or the owner touches
 * the site. Until then the site holds nothing of the owner's.
 */
final class SiteSetup
{
    /** Asked of the database, not of $site alone: it may have ended since that was read. */
    public static function covers(Site $site, AiConnection $c): bool
    {
        return $site->ai_setup_connection_id === $c->id
            && Site::whereKey($site->id)->where('ai_setup_connection_id', $c->id)->exists()
            && AiConnection::connected()->whereKey($c->id)->exists();
    }

    /** For good. Called before what ends it, so that nothing gets in between. */
    public static function end(Site $site): void
    {
        Site::whereKey($site->id)->whereNotNull('ai_setup_connection_id')->update(['ai_setup_connection_id' => null]);
        $site->ai_setup_connection_id = null;
        $site->syncOriginalAttribute('ai_setup_connection_id');
    }
}
