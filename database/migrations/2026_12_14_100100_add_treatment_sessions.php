<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A progress note is a therapy session: what was done, against which plan.
 * Plans get a session target and a discharge record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_notes', function (Blueprint $table) {
            $table->json('treatments')->nullable()->after('plan');
            $table->tenantForeign('treatment_plan_id', 'treatment_plans', nullable: true)->after('appointment_id');
        });

        Schema::table('treatment_plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('planned_sessions')->nullable()->after('frequency_per_week');
            $table->date('completed_on')->nullable()->after('status');
            $table->text('outcome')->nullable()->after('completed_on');
        });
    }

    public function down(): void
    {
        Schema::table('clinical_notes', function (Blueprint $table) {
            $table->dropForeign('clinical_notes_treatment_plan_id_tenant_fk');
            $table->dropColumn(['treatments', 'treatment_plan_id']);
        });
        Schema::table('treatment_plans', fn (Blueprint $table) => $table->dropColumn(['planned_sessions', 'completed_on', 'outcome']));
    }
};
