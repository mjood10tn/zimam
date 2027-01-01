<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether a site deploys with a deploy key or through a GitHub connection (v1.2.0). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_repositories', function (Blueprint $table) {
            $table->string('source')->default('deploy_key');
            // No foreign key to github_connections on purpose: after a
            // disconnect the site must still say which account it needs.
            $table->unsignedBigInteger('github_account_id')->nullable();
            $table->unsignedBigInteger('github_repository_id')->nullable();
            $table->timestamp('access_lost_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_repositories', function (Blueprint $table) {
            $table->dropColumn(['source', 'github_account_id', 'github_repository_id', 'access_lost_at']);
        });
    }
};
