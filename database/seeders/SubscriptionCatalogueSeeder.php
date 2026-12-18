<?php

namespace Database\Seeders;

use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Database\Seeder;

/**
 * SYSNAC's price list, from the Pricing & Subscription Specification v1.0
 * (India, INR, before tax). Safe to run again: it updates by code, so a price
 * edited in the console is reset to the specification only by running this.
 */
class SubscriptionCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->plans() as $order => $plan) {
            SubscriptionPlan::query()->updateOrCreate(['code' => $plan['code']], $plan + ['sort_order' => $order, 'currency_code' => 'INR', 'billing_cycle' => 'monthly', 'pricing' => 'flat', 'is_active' => true]);
        }

        foreach ($this->addons() as $order => $addon) {
            SubscriptionAddon::query()->updateOrCreate(['code' => $addon['code']], $addon + ['sort_order' => $order, 'currency_code' => 'INR', 'is_active' => true]);
        }

        // Per-user and other earlier plans are no longer sold; clinics already on them keep their terms.
        SubscriptionPlan::query()->whereNotIn('code', array_column($this->plans(), 'code'))->update(['is_active' => false]);
    }

    /** @return list<array<string, mixed>> */
    private function plans(): array
    {
        $features = fn (array $overrides) => $overrides + [
            'clinical_assessments' => 'full', 'exercise_library' => 'full', 'digital_consent' => 'full',
            'patient_portal' => false, 'payment_links' => false, 'packages' => false, 'insurance' => false,
            'messaging' => false, 'advanced_reports' => false, 'data_exports' => 'limited', 'audit_logs' => 'none',
            'hr_payroll' => false, 'priority_support' => false, 'support_sla' => false,
        ];
        $growth = ['patient_portal' => true, 'payment_links' => true, 'packages' => true, 'insurance' => true, 'messaging' => true, 'advanced_reports' => true, 'data_exports' => 'full', 'priority_support' => true];

        return [
            [
                'code' => SubscriptionService::FREE_PLAN, 'name' => 'Free', 'description' => 'Solo practitioners and clinics starting out.', 'price_minor' => 0,
                'max_staff' => 2, 'max_branches' => 1, 'max_patients' => 100, 'max_appointments_per_month' => 100, 'storage_mb' => 500, 'api_requests_daily' => 100,
                'features' => $features(['clinical_assessments' => 'basic', 'exercise_library' => 'basic', 'digital_consent' => 'basic', 'data_exports' => 'none']),
            ],
            [
                'code' => 'starter', 'name' => 'Starter', 'description' => 'Small physiotherapy clinics.', 'price_minor' => 99_900, 'annual_price_minor' => 999_000,
                'max_staff' => 5, 'max_branches' => 1, 'max_patients' => 500, 'max_appointments_per_month' => null, 'storage_mb' => 2_048, 'api_requests_daily' => 500,
                'features' => $features([]),
            ],
            [
                'code' => 'growth', 'name' => 'Growth', 'description' => 'Growing clinics. Patient portal, payment links, packages, insurance and messaging.', 'price_minor' => 199_900, 'annual_price_minor' => 1_999_000, 'is_recommended' => true,
                'max_staff' => 15, 'max_branches' => 3, 'max_patients' => 2_000, 'max_appointments_per_month' => null, 'storage_mb' => 10_240, 'api_requests_daily' => 2_000,
                'features' => $features($growth + ['audit_logs' => 'basic']),
            ],
            [
                'code' => 'pro', 'name' => 'Pro', 'description' => 'Larger and multi-branch clinics. Advanced audit logs and a support SLA.', 'price_minor' => 399_900, 'annual_price_minor' => 3_999_000,
                'max_staff' => 30, 'max_branches' => 5, 'max_patients' => null, 'max_appointments_per_month' => null, 'storage_mb' => 25_600, 'api_requests_daily' => 10_000,
                'features' => $features($growth + ['audit_logs' => 'advanced', 'support_sla' => true]),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function addons(): array
    {
        return [
            ['code' => 'seat', 'name' => 'Additional staff seat', 'kind' => 'quantity', 'resource' => 'staff', 'unit_size' => 1, 'unit_label' => 'per staff account / month', 'price_minor' => 19_900, 'description' => 'Every active staff account uses one seat, whatever the role, on web and mobile.'],
            ['code' => 'branch', 'name' => 'Additional branch', 'kind' => 'quantity', 'resource' => 'branches', 'unit_size' => 1, 'unit_label' => 'per branch / month', 'price_minor' => 49_900, 'description' => null],
            ['code' => 'storage', 'name' => 'Additional storage', 'kind' => 'quantity', 'resource' => 'storage_mb', 'unit_size' => 10_240, 'unit_label' => 'per 10 GB / month', 'price_minor' => 19_900, 'description' => null],
            ['code' => 'api', 'name' => 'Additional API quota', 'kind' => 'quantity', 'resource' => 'api_requests_daily', 'unit_size' => 5_000, 'unit_label' => 'per 5,000 external API requests a day / month', 'price_minor' => 29_900, 'description' => 'For external integrations only, not the web and mobile apps.'],
            ['code' => 'hr_payroll', 'name' => 'HR & Payroll', 'kind' => 'feature', 'feature' => 'hr_payroll', 'unit_size' => 1, 'unit_label' => 'per clinic / month', 'price_minor' => 79_900, 'description' => 'Attendance with geofencing, leave, salary structures, payroll, payslips and staff insights.'],
            ['code' => 'priority_support', 'name' => 'Priority support', 'kind' => 'feature', 'feature' => 'priority_support', 'unit_size' => 1, 'unit_label' => 'per clinic / month', 'price_minor' => 49_900, 'description' => 'Included in Growth and Pro.'],
        ];
    }
}
