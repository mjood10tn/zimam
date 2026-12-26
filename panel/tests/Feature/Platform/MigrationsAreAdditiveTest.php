<?php

namespace Tests\Feature\Platform;

use App\Support\AdditiveMigrations;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * R07-D8: panel migrations added since the last release tag only add
 * tables, columns and indexes, so a rollback within the minor runs the
 * previous panel on the newer schema. A minor release that must drop
 * something, after a release in which nothing reads it, lists that
 * migration in MINOR_ONLY.
 */
final class MigrationsAreAdditiveTest extends TestCase
{
    /** Migrations allowed to drop or rename: for a minor release only, reviewed by the owner. */
    private const MINOR_ONLY = [];

    /** v1.0.0's newest migration: what sorts after it runs while the old panel still writes. */
    private const V1_0_0_LAST = '2026_12_21_000001_add_redirect_aliases_to_sites';

    public function testMigrationsCheckRefusesDropColumn(): void
    {
        $fixture = <<<'PHP'
            <?php
            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::table('sites', function (Blueprint $table) {
                        $table->string('note')->nullable();
                        $table->dropColumn('old');
                        $table->renameColumn('a', 'b');
                    });
                    Schema::drop('legacy');
                }

                public function down(): void
                {
                    Schema::dropIfExists('sites');
                }
            };
            PHP;

        $this->assertSame(['->dropColumn(', '->renameColumn(', 'Schema::drop('], AdditiveMigrations::violations($fixture));
        $this->assertSame([], AdditiveMigrations::violations(file_get_contents(database_path('migrations/2026_11_25_000005_create_zimam_upgrades_table.php'))));
    }

    public function testMigrationsSinceTheLastTagOnlyAdd(): void
    {
        $root = dirname(base_path());
        $tag = trim((string) shell_exec('git -C '.escapeshellarg($root).' describe --tags --abbrev=0 --match "v*" 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        if ($tag === '') {
            // CI fetches the tags (ci.yml), so only a checkout without git skips.
            $this->assertFalse((bool) getenv('CI'), 'CI must fetch the release tags for the migrations check');
            $this->markTestSkipped('No release tag in this checkout.');
        }
        $added = array_filter(explode("\n", (string) shell_exec('git -C '.escapeshellarg($root).' diff --name-only --diff-filter=A '.escapeshellarg($tag).' -- panel/database/migrations')));
        $refused = [];
        foreach ($added as $file) {
            if (! in_array(basename($file), self::MINOR_ONLY, true) && is_file($root.'/'.$file)) {
                foreach (AdditiveMigrations::violations(file_get_contents($root.'/'.$file)) as $call) {
                    $refused[] = basename($file).': '.$call;
                }
            }
        }
        $this->assertSame([], $refused, "Migrations since {$tag} must only add (R07-D8)");
    }

    /**
     * In SQLite, Laravel adds a foreign key or changes a column by copying
     * the table to __temp__, dropping it and renaming the copy, outside a
     * transaction. An upgrade migrates while the old panel still writes, so
     * no new migration may do that to a table in use.
     */
    public function testNoTableInUseIsRebuilt(): void
    {
        config(['database.connections.additive' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        $new = false;
        $ran = 0;
        $rebuilt = [];
        Event::listen(MigrationStarted::class, function (MigrationStarted $event) use (&$new, &$ran): void {
            $name = basename((string) (new \ReflectionClass($event->migration))->getFileName(), '.php');
            $new = strcmp($name, self::V1_0_0_LAST) > 0;
            $ran += (int) $new;
        });
        DB::connection('additive')->listen(function ($query) use (&$new, &$rebuilt): void {
            if ($new && str_contains($query->sql, '__temp__')) {
                $rebuilt[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'additive', '--force' => true]));

        $this->assertGreaterThan(0, $ran);
        $this->assertSame([], $rebuilt);
    }
}
