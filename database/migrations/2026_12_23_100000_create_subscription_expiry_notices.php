<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per clinic, end date and warning: the daily job sends each warning once.
        Schema::create('subscription_expiry_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->date('ends_on');
            $table->unsignedTinyInteger('days_before');
            $table->dateTime('sent_at');
            $table->unique(['tenant_id', 'ends_on', 'days_before']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_expiry_notices');
    }
};
