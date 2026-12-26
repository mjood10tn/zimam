<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A change an AI tool asked for, waiting for the owner or decided (D6, D8). Arguments never hold a secret. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('ai_connection_id')->constrained()->cascadeOnDelete();
            // The row the request is about. No cascade: a deleted target must be noticed.
            $table->nullableMorphs('target');
            $table->string('tool', 64);
            $table->text('arguments');
            $table->string('status', 16)->index();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('agent_job_id')->nullable()->constrained('agent_jobs')->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');
    }
};
