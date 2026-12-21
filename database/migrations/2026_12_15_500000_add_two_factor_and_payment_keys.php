<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_admins', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable()->after('password'); // encrypted; null = set up at next sign-in
            $table->unsignedBigInteger('two_factor_last_step')->nullable()->after('two_factor_secret'); // a code works once
        });

        Schema::table('payments', function (Blueprint $table) {
            // Made up by the app per payment form, so sending the same form twice records one payment.
            $table->uuid('idempotency_key')->nullable()->after('gateway_payment_id');
            $table->unique(['tenant_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
        Schema::table('platform_admins', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_last_step']));
    }
};
