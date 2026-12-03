<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Logbuch + Token-Store für dry_run (MCP Slice 5, #7).
 *
 * Jede Zeile = ein Probelauf: die Vorschau (preview) + ein kurzlebiges,
 * einmaliges Freigabe-Token (als Hash). execute(approval_token=…) löst es ein.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_dry_runs', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->string('tool_name', 128)->index();
            $table->string('arguments_hash', 64);
            $table->string('mode', 16); // transactional | native
            $table->json('preview')->nullable();
            $table->string('status', 16)->default('pending'); // pending | consumed | expired
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_dry_runs');
    }
};
