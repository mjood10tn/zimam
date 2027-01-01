<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The GitHub Apps this panel made, one per connected GitHub account (v1.2.0). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_connections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('app_id')->unique();
            $table->string('client_id');
            $table->string('slug');
            $table->string('html_url');
            // GitHub's numeric id; the login is only for display, since it can change.
            $table->unsignedBigInteger('account_id')->unique();
            $table->string('account_login');
            $table->string('account_type');
            // Laravel's encrypted cast, both.
            $table->text('private_key');
            $table->text('webhook_secret');
            // Null until the app is installed.
            $table->unsignedBigInteger('installation_id')->nullable();
            // all or selected.
            $table->string('repository_selection')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_connections');
    }
};
