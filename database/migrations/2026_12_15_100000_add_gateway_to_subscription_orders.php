<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Which gateway settles an online order: razorpay | upi. Existing online orders are Razorpay. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->string('gateway', 10)->nullable()->after('method');
        });

        DB::table('subscription_orders')->where('method', 'online')->update(['gateway' => 'razorpay']);
    }

    public function down(): void
    {
        Schema::table('subscription_orders', fn (Blueprint $table) => $table->dropColumn('gateway'));
    }
};
