<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each upgrade and rollback of Zimam itself (R07-D7, D9, D10): from where to
 * where, who asked (the panel or an automatic patch), its job and how it
 * ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zimam_upgrades', function (Blueprint $table) {
            $table->id();
            $table->string('from_version', 64);
            $table->string('to_version', 64);
            $table->string('trigger', 8);
            $table->foreignId('agent_job_id')->nullable()->constrained('agent_jobs')->nullOnDelete();
            $table->string('status', 16);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zimam_upgrades');
    }
};
