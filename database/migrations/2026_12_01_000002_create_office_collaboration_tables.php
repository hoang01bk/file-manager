<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('office_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('scope', 16);
            $table->unsignedBigInteger('file_id');
            $table->string('source_hash', 64);
            $table->boolean('has_editors')->default(false);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['scope', 'file_id']);
        });
        Schema::create('office_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('office_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('partner_grant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name');
            $table->boolean('can_edit');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('office_members');
        Schema::dropIfExists('office_sessions');
    }
};
