<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beneficiary_operations', function (Blueprint $table): void {
            // NULL leaves historical operation identities and receipts untouched.
            $table->uuid('client_request_id')->nullable();
            $table->string('client_request_hash', 64)->nullable();
            $table->unique(['user_id', 'provider_id', 'client_request_id'], 'beneficiary_client_intent_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve durable beneficiary intent tombstones; use a forward-only correction.');
    }
};
