<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['auth_challenges', 'api_tokens'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // Existing rows are TOTP; no mailbox authorization is backfilled.
                $table->string('mfa_method', 30)->default('totp');
                $table->string('email_mfa_authorization_version', 64)->nullable();
            });
        }
        // AUTH-08 is not deployed: extend its pending additive migration.
        // A hash alone cannot distinguish an uncommitted delivery from usable proof.
        Schema::table('auth_challenges', function (Blueprint $table): void {
            $table->string('email_mfa_delivery_id', 64)->nullable();
            $table->string('email_mfa_delivery_state', 16)->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('MFA method evidence requires an authentication-preserving forward repair.');
    }
};
