<?php

namespace Tests\Feature\Github;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\GithubFixtures;
use Tests\TestCase;

final class GithubConnectionTest extends TestCase
{
    use GithubFixtures;
    use RefreshDatabase;

    public function testTheModelHidesAndEncryptsItsSecrets(): void
    {
        $connection = $this->githubConnection();

        $this->assertArrayNotHasKey('private_key', $connection->toArray());
        $this->assertArrayNotHasKey('webhook_secret', $connection->toArray());
        $row = DB::table('github_connections')->first();
        $this->assertStringNotContainsString('PRIVATE KEY', $row->private_key);
        $this->assertNotSame('hook-secret-value', $row->webhook_secret);
    }
}
