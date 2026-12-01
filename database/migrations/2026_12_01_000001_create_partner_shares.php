<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['uploads', 'user_uploads'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->boolean('partner_protected')->default(false);
                $table->unsignedInteger('partner_write_version')->default(0);
            });
        }
        Schema::create('partner_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('scope', 16);
            $table->unsignedBigInteger('file_id');
            $table->string('username', 80);
            $table->string('password_hash');
            $table->boolean('can_edit')->default(false);
            $table->boolean('allow_download')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['scope', 'file_id']);
        });
        Schema::create('partner_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('partner_share_id')->constrained()->cascadeOnDelete();
            $table->string('secret_hash', 64);
            $table->unsignedInteger('revision');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->uuid('office_key')->nullable();
            $table->string('source_hash', 64)->nullable();
            $table->string('last_event', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_grants');
        Schema::dropIfExists('partner_shares');
        foreach (['uploads', 'user_uploads'] as $tableName) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn(['partner_protected', 'partner_write_version']));
        }
    }
};
