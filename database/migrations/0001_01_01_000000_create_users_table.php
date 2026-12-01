<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('dolibarr_id')->unique();
            $table->string('login');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            // Null until the user authenticates once: an administrator can
            // grant access to a Dolibarr user who has not connected yet.
            $table->text('api_key')->nullable();
            $table->string('api_key_hash', 64)->nullable()->unique();
            $table->boolean('is_admin')->default(false);
            $table->boolean('can_use')->default(false);
            $table->boolean('can_write')->default(false);
            $table->boolean('can_sql')->default(false);
            $table->boolean('can_accounting')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
