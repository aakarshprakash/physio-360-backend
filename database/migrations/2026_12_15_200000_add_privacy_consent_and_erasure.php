<?php

use App\Auth\RoleRegistrar;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DPDP Act groundwork: record when and on which notice version a person agreed to
 * the privacy notice, let a patient opt out of messages, and mark erased patients.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dateTime('privacy_consent_at')->nullable();
            $table->string('privacy_notice_version', 16)->nullable();
            $table->dateTime('messaging_opted_out_at')->nullable();
            $table->dateTime('erased_at')->nullable();
        });

        foreach (['enquiries', 'booking_requests'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dateTime('privacy_consent_at')->nullable();
                $table->string('privacy_notice_version', 16)->nullable();
            });
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->dateTime('terms_accepted_at')->nullable();
            $table->string('terms_version', 16)->nullable();
        });

        app(RoleRegistrar::class)->sync(); // new permission: patients.erase
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['terms_accepted_at', 'terms_version']));
        foreach (['enquiries', 'booking_requests'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['privacy_consent_at', 'privacy_notice_version']));
        }
        Schema::table('patients', fn (Blueprint $table) => $table->dropColumn(['privacy_consent_at', 'privacy_notice_version', 'messaging_opted_out_at', 'erased_at']));
    }
};
