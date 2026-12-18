<?php

use App\Auth\PlatformTwoFactor;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Notifications\AppointmentNotification;
use App\Reports\DailySummaryService;
use App\Services\Billing\PackageService;
use App\Services\Messaging\PaymentReminderService;
use App\Services\Scheduling\BookingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\ClinicClosure;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

/*
| Every tenant-owned operation runs inside TenantContext::run() so the global
| scope applies exactly as it does for HTTP requests.
*/
$eachTenant = function (callable $callback) {
    Tenant::query()->where('status', 'active')->eachById(function (Tenant $tenant) use ($callback) {
        try {
            app(TenantContext::class)->run($tenant, $callback);
        } catch (Throwable $e) {
            report($e); // one clinic's fault must not stop the clinics after it
        }
    });
};

Artisan::command('appointments:send-reminders', function () use ($eachTenant) {
    $sent = 0;
    $eachTenant(function (Tenant $tenant) use (&$sent) {
        $hours = (int) $tenant->setting('reminder_hours_before', 24);
        Appointment::query()
            ->whereIn('status', [AppointmentStatus::Scheduled, AppointmentStatus::Confirmed])
            ->whereNull('reminder_sent_at')
            ->whereBetween('starts_at', [now(), now()->addHours($hours)])
            ->with(['patient', 'practitioner', 'branch', 'tenant'])
            ->eachById(function (Appointment $appointment) use (&$sent) { // by id: the loop changes what the query matches
                // Marked first, so a crash after sending cannot send the same reminder again.
                $appointment->forceFill(['reminder_sent_at' => now()])->saveQuietly();
                if (! ($email = $appointment->patient?->email) || $appointment->patient->messaging_opted_out_at) {
                    return;
                }
                try {
                    Notification::route('mail', $email)->notify(new AppointmentNotification($appointment, 'reminder'));
                    $sent++;
                } catch (Throwable $e) {
                    $appointment->forceFill(['reminder_sent_at' => null])->saveQuietly(); // tried again on the next run
                    report($e);
                }
            });
    });
    $this->info("Sent {$sent} reminder(s).");
})->purpose('Email patients about upcoming appointments');

Artisan::command('reports:summarize {--days=2 : Number of local days to (re)compute, ending today}', function (DailySummaryService $summaries) use ($eachTenant) {
    $days = max(1, (int) $this->option('days'));
    $eachTenant(function (Tenant $tenant) use ($summaries, $days) {
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
        Branch::query()->each(function (Branch $branch) use ($summaries, $tenant, $today, $days) {
            for ($i = $days - 1; $i >= 0; $i--) {
                $summaries->store($tenant, $branch, $today->subDays($i));
            }
        });
    });
    $this->info('Summaries updated.');
})->purpose('Refresh daily report summaries');

Artisan::command('packages:expire', function (PackageService $packages) use ($eachTenant) {
    $total = 0;
    $eachTenant(function (Tenant $tenant) use ($packages, &$total) {
        $total += $packages->expireDue(CarbonImmutable::now($tenant->timezone)->startOfDay());
    });
    $this->info("Expired {$total} package(s).");
})->purpose('Expire session packages past their validity date');

Artisan::command('invoices:send-payment-reminders {--force : Send now instead of waiting for 10:00 clinic time}', function (PaymentReminderService $reminders) use ($eachTenant) {
    $sent = 0;
    $eachTenant(function (Tenant $tenant) use ($reminders, &$sent) {
        // Runs hourly; each clinic is reminded once a day at 10:00 local time.
        if (! $this->option('force') && (int) CarbonImmutable::now($tenant->timezone)->format('G') !== 10) {
            return;
        }
        // A lapsed clinic is read-only, so nothing goes out in its name.
        if (app(SubscriptionService::class)->status($tenant)->isReadOnly()) {
            return;
        }
        $sent += $reminders->sendScheduled($tenant);
    });
    $this->info("Sent {$sent} payment reminder(s).");
})->purpose('Send automatic payment reminders for overdue invoices');

Artisan::command('appointments:rebase-timezones', function (BookingService $booking) use ($eachTenant) {
    $moved = 0;
    $eachTenant(function () use ($booking, &$moved) {
        Appointment::query()
            ->whereIn('status', AppointmentStatus::blockingValues())
            ->where('starts_at', '>', now())
            ->each(function (Appointment $appointment) use ($booking, &$moved) {
                $moved += $booking->rebaseFromLocalTime($appointment) ? 1 : 0;
            });
    });
    $this->info("Re-derived UTC times for {$moved} appointment(s). Run after tzdata updates.");
})->purpose('Recompute UTC instants of future appointments from their stored local time');

Artisan::command('clinics:close-due', function (ClinicClosure $closure) {
    $failed = 0;
    foreach ($closure->due() as $tenant) {
        try {
            $closure->close($tenant);
            $this->info("Closed clinic #{$tenant->id}.");
        } catch (Throwable $e) {
            report($e); // left open, retried tomorrow
            $this->error("Clinic #{$tenant->id} could not be closed: {$e->getMessage()}");
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Erase the data of clinics whose closure grace period has passed');

Artisan::command('platform:create-admin {email} {name} {--password=}', function () {
    $password = $this->option('password') ?: Str::password(16);
    $admin = PlatformAdmin::query()->firstOrNew(['email' => strtolower($this->argument('email'))]);
    $admin->name = $this->argument('name');
    $admin->password = $password;
    $admin->save();
    $this->info("Platform admin {$admin->email} ready.");
    if (! $this->option('password')) {
        $this->warn("Generated password: {$password}");
    }
})->purpose('Create or reset a SYSNAC console administrator');

Artisan::command('platform:reset-2fa {email}', function (PlatformTwoFactor $twoFactor) {
    $admin = PlatformAdmin::query()->where('email', strtolower($this->argument('email')))->first();
    if (! $admin) {
        $this->error('No console administrator has this email address.');

        return 1;
    }
    $twoFactor->reset($admin);
    $this->info("{$admin->email} sets up a new authenticator app at the next sign-in.");

    return 0;
})->purpose('Let a console administrator who lost their phone set up a new authenticator app');

Artisan::command('demo:refresh {--force : Allow on a production install}', function () {
    if (app()->isProduction() && ! $this->option('force')) {
        $this->error('Refusing to add demo data in production. Pass --force on a demo or UAT server.');

        return 1;
    }
    $added = app(DemoSeeder::class)->topUp();
    if (! $added) {
        $this->warn('No demo clinic (slug "demo") found.');

        return 0;
    }
    $this->call('reports:summarize', ['--days' => 45]);
    $this->info('Demo clinic brought up to date: '.collect($added)->map(fn ($n, $k) => "{$n} {$k}")->implode(', ').'.');

    return 0;
})->purpose('Add current demo activity (visits, bills, enquiries) to the demo clinic without removing anything');

Schedule::command('appointments:send-reminders')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('reports:summarize')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('packages:expire')->dailyAt('00:30')->onOneServer();
Schedule::command('clinics:close-due')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
Schedule::command('invoices:send-payment-reminders')->hourlyAt(5)->withoutOverlapping()->onOneServer();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
