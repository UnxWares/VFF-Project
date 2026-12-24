<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double authentification des comptes (App\Services\Auth\TwoFactor) :
 *
 *   - `users.two_factor_secret` : secret TOTP (RFC 6238), chiffré par la clé de l'application (cast
 *     `encrypted`) : il sert à calculer les codes, il ne peut donc pas être haché ;
 *   - `users.two_factor_confirmed_at` : date de l'activation, confirmée par un premier code (null tant
 *     que l'activation n'est pas confirmée : la double authentification n'est alors pas active) ;
 *   - `users.two_factor_recovery_codes` : empreintes (Hash::make) des codes de secours encore valables,
 *     jamais les codes eux-mêmes ;
 *   - `users.two_factor_last_step` : pas de temps du dernier code accepté (30 s), pour refuser de
 *     rejouer un code déjà utilisé ;
 *   - `two_factor_trusted_devices` : appareils dispensés du code pendant 30 jours au plus (« faire
 *     confiance à cet appareil »). Seule l'empreinte SHA-256 du jeton du cookie est gardée, sans
 *     adresse IP ni navigateur. Supprimés avec le compte (clé étrangère en cascade), purgés à échéance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->jsonb('two_factor_recovery_codes')->nullable();
            $table->bigInteger('two_factor_last_step')->nullable();
        });

        Schema::create('two_factor_trusted_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'expires_at']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_trusted_devices');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['two_factor_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes', 'two_factor_last_step']);
        });
    }
};
