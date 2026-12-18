<?php

use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Puts the specification's plans and add-ons on sale, and retires the earlier
 * per-user plans (clinics already on them keep their running terms).
 */
return new class extends Migration
{
    public function up(): void
    {
        // A fresh database has no currencies yet; ReferenceDataSeeder seeds the catalogue after them.
        if (DB::table('currencies')->where('code', 'INR')->exists()) {
            (new SubscriptionCatalogueSeeder)->run();
        }
    }

    public function down(): void
    {
        // Prices stay; the schema migration drops the columns they use.
    }
};
