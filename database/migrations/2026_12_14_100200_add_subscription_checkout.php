<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clinics buy and renew their own plan: per-user pricing, orders paid by bank
 * transfer/UPI (approved in the console) or online, and SYSNAC's payment details.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            // flat: price_minor per cycle. per_user: price_minor per staff seat per cycle.
            $table->string('pricing', 10)->default('flat')->after('price_minor');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('seats')->nullable()->after('max_staff');
        });

        Schema::create('subscription_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('plan_name', 60);
            $table->unsignedSmallInteger('seats')->nullable();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('billing_cycle', 8);
            $table->string('method', 10); // manual | online
            $table->string('status', 10)->default('pending'); // pending | paid | rejected | cancelled
            $table->string('reference', 100)->nullable(); // UTR / transaction id given by the clinic
            $table->string('note', 500)->nullable();
            $table->string('gateway_link_id', 64)->nullable()->unique();
            $table->string('gateway_link_url')->nullable();
            $table->string('gateway_payment_id', 64)->nullable()->unique();
            $table->foreignId('placed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('tenant_subscription_id')->nullable()->constrained('tenant_subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_payment_id')->nullable()->constrained('subscription_payments')->restrictOnDelete();
            $table->datetimes();
            $table->index(['tenant_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value');
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('subscription_orders');
        Schema::table('tenant_subscriptions', fn (Blueprint $table) => $table->dropColumn('seats'));
        Schema::table('subscription_plans', fn (Blueprint $table) => $table->dropColumn('pricing'));
    }
};
