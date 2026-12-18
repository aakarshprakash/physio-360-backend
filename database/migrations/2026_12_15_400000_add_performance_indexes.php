<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Clinic-wide date ranges (calendar, reports) and the audit filters had no index to use. */
return new class extends Migration
{
    private const INDEXES = [
        'appointments' => [['tenant_id', 'starts_at']],
        'assessments' => [['tenant_id', 'assessed_at']],
        'progress_entries' => [['tenant_id', 'recorded_on']],
        'audit_logs' => [['tenant_id', 'actor_type', 'actor_id'], ['tenant_id', 'event']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, fn (Blueprint $table) => array_map(fn (array $columns) => $table->index($columns), $indexes));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $indexes) {
            Schema::table($name, fn (Blueprint $table) => array_map(fn (array $columns) => $table->dropIndex($columns), $indexes));
        }
    }
};
