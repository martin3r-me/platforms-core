<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit-Tabelle für Code-Mode-Läufe (Slice 6, #8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('code_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->char('source_hash', 64);
            $table->string('status', 16)->default('running'); // running | ok | error | unavailable
            $table->unsignedInteger('calls_count')->default(0);
            $table->unsignedInteger('plans_count')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('fuel_used')->nullable();
            $table->text('error')->nullable();
            $table->json('result_preview')->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->index('team_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('code_runs');
    }
};
