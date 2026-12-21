<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing & subscription specification v1.0: flat plans with entitlements
 * (limits and features), an add-on catalogue, annual prices, and add-ons
 * snapshotted onto each term. A null limit means unlimited; null features mean
 * every feature (plans created before entitlements existed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unsignedBigInteger('annual_price_minor')->nullable()->after('price_minor');
            $table->unsignedInteger('max_patients')->nullable()->after('max_staff');
            $table->unsignedInteger('max_appointments_per_month')->nullable()->after('max_patients');
            $table->unsignedInteger('storage_mb')->nullable()->after('max_appointments_per_month');
            $table->unsignedInteger('api_requests_daily')->nullable()->after('storage_mb');
            $table->json('features')->nullable()->after('api_requests_daily');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('is_active');
            $table->boolean('is_recommended')->default(false)->after('sort_order');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            // Copied from the plan (add-ons kept separately) when the term starts.
            $table->unsignedInteger('max_patients')->nullable()->after('max_staff');
            $table->unsignedInteger('max_appointments_per_month')->nullable()->after('max_patients');
            $table->unsignedInteger('storage_mb')->nullable()->after('max_appointments_per_month');
            $table->unsignedInteger('api_requests_daily')->nullable()->after('storage_mb');
            $table->json('features')->nullable()->after('api_requests_daily');
            $table->json('addons')->nullable()->after('features'); // [{code,name,quantity,unit_price_minor,...}]
        });

        Schema::create('subscription_addons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 80);
            $table->string('description')->nullable();
            // quantity: adds `unit_size` of `resource` per unit bought. feature: switches `feature` on.
            $table->string('kind', 10);
            $table->string('resource', 32)->nullable(); // staff | branches | storage_mb | api_requests_daily
            $table->string('feature', 32)->nullable();
            $table->unsignedInteger('unit_size')->default(1);
            $table->string('unit_label', 60);
            $table->char('currency_code', 3)->default('INR');
            $table->foreign('currency_code')->references('code')->on('currencies');
            $table->unsignedBigInteger('price_minor'); // per unit, per month
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->datetimes();
        });

        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->string('kind', 8)->default('plan')->after('subscription_plan_id'); // plan | addons (mid-term top-up)
            $table->json('addons')->nullable()->after('seats');
            $table->unsignedBigInteger('tax_minor')->default(0)->after('amount_minor'); // included in amount_minor
        });
    }

    public function down(): void
    {
        Schema::table('subscription_orders', fn (Blueprint $table) => $table->dropColumn(['kind', 'addons', 'tax_minor']));
        Schema::dropIfExists('subscription_addons');
        Schema::table('tenant_subscriptions', fn (Blueprint $table) => $table->dropColumn(['max_patients', 'max_appointments_per_month', 'storage_mb', 'api_requests_daily', 'features', 'addons']));
        Schema::table('subscription_plans', fn (Blueprint $table) => $table->dropColumn(['annual_price_minor', 'max_patients', 'max_appointments_per_month', 'storage_mb', 'api_requests_daily', 'features', 'sort_order', 'is_recommended']));
    }
};
