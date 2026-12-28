<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which AI tool did what, on tables v1.0.0 has (D8). Plain columns with no
 * foreign key: in SQLite, Laravel adds one by copying the table, dropping it
 * and renaming the copy, while the old panel still writes to it during an
 * upgrade. The clean-up empties them when it deletes a connection.
 */
return new class extends Migration
{
    private const CONNECTION_COLUMNS = ['agent_jobs' => 'ai_connection_id', 'agent_actions' => 'ai_connection_id', 'sites' => 'ai_setup_connection_id'];

    public function up(): void
    {
        foreach (self::CONNECTION_COLUMNS as $name => $column) {
            Schema::table($name, function (Blueprint $table) use ($column) {
                $table->unsignedBigInteger($column)->nullable()->index();
            });
        }
        Schema::table('site_repositories', function (Blueprint $table) {
            $table->timestamp('ai_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (self::CONNECTION_COLUMNS as $name => $column) {
            Schema::table($name, function (Blueprint $table) use ($column) {
                $table->dropIndex([$column]);
                $table->dropColumn($column);
            });
        }
        Schema::table('site_repositories', function (Blueprint $table) {
            $table->dropColumn('ai_changed_at');
        });
    }
};
