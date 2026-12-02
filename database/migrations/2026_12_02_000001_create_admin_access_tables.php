<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('username', 80)->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('locked_at')->nullable();
            $table->unsignedInteger('auth_version')->default(0);
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->string('key', 80)->primary();
        });
        Schema::create('user_permissions', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission_key', 80);
            $table->foreign('permission_key')->references('key')->on('permissions');
            $table->primary(['user_id', 'permission_key']);
        });
        Schema::create('admin_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->constrained()->restrictOnDelete();
            $table->string('action', 80);
            $table->json('details');
            $table->timestamp('created_at');
        });
        DB::table('permissions')->insert(['key' => 'partner_share.create']);
        DB::table('user_permissions')->insertUsing(['user_id', 'permission_key'],
            DB::table('partner_shares')->select('owner_id')->selectRaw('? as permission_key', ['partner_share.create'])->distinct());
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_activities');
        Schema::dropIfExists('user_permissions');
        Schema::dropIfExists('permissions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['locked_at', 'auth_version']));
        Schema::dropIfExists('admins');
    }
};
