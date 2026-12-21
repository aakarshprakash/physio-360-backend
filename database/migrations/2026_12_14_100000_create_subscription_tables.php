<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SYSNAC's own billing of clinics: the plans on sale, each clinic's terms
 * (append-only, latest row is current) and the payments received for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('code', 32)->unique();
            $table->string('description')->nullable();
            $table->char('currency_code', 3);
            $table->foreign('currency_code')->references('code')->on('currencies');
            $table->unsignedBigInteger('price_minor');
            $table->string('billing_cycle', 8);
            $table->unsignedSmallInteger('max_branches')->nullable(); // null = unlimited
            $table->unsignedSmallInteger('max_staff')->nullable();
            $table->boolean('is_active')->default(true);
            $table->datetimes();
        });

        Schema::create('tenant_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('subscription_plan_id')->constrained('subscription_plans')->restrictOnDelete();
            // Copied from the plan when the term starts, so later price or limit edits don't rewrite it.
            $table->string('plan_name', 60);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('price_minor');
            $table->string('billing_cycle', 8);
            $table->unsignedSmallInteger('max_branches')->nullable();
            $table->unsignedSmallInteger('max_staff')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('action', 10); // assigned | renewed | changed
            $table->foreignId('created_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->datetimes();
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('tenant_subscription_id')->nullable()->constrained('tenant_subscriptions')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->date('paid_on');
            $table->string('method', 16);
            $table->string('reference', 100)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->dateTime('voided_at')->nullable(); // entered in error; kept for the record
            $table->datetimes();
            $table->index(['tenant_id', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('tenant_subscriptions');
        Schema::dropIfExists('subscription_plans');
    }
};
