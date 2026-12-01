<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 120);
            $t->string('status', 20)->default('active');          // active | suspended | disabled
            $t->string('status_reason', 500)->nullable();
            $t->string('currency', 3)->default('XOF');
            $t->string('timezone', 64)->default('Africa/Lome');
            $t->string('phone', 20)->nullable();
            $t->string('address', 255)->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->nullable()->constrained('shops')->restrictOnDelete();
            $t->string('role', 20);                                // superadmin | owner | employee
            $t->string('name', 120);
            $t->string('phone', 20)->nullable()->unique();         // format E.164
            $t->string('email', 190)->nullable()->unique();
            $t->string('password');
            $t->boolean('is_active')->default(true);
            $t->boolean('must_change_password')->default(false);
            $t->unsignedSmallInteger('failed_logins')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->text('mfa_secret')->nullable();                    // chiffré (cast "encrypted")
            $t->boolean('mfa_enabled')->default(false);
            $t->timestamp('last_login_at')->nullable();
            $t->string('locale', 5)->default('fr');
            $t->timestamps();
            $t->index(['shop_id', 'role']);
        });

        Schema::create('employee_permissions', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('permission', 40);
            $t->unique(['user_id', 'permission']);
        });

        // Jetons Sanctum : identifiants de type UUID, un jeton = une session/appareil révocable.
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->uuidMorphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();                     // haché SHA-256 par Sanctum
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamps();
        });

        Schema::create('password_reset_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('code_hash');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'expires_at']);
        });

        Schema::create('notification_settings', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->boolean('closure_reminder')->default(true);
            $t->string('reminder_time', 5)->default('20:00');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['notification_settings', 'password_reset_codes', 'personal_access_tokens', 'employee_permissions', 'users', 'shops'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
