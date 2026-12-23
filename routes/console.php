<?php

use App\Auth\PlatformTwoFactor;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Notifications\SubscriptionEndingNotification;
use App\Reports\DailySummaryService;
use App\Services\Billing\PackageService;
use App\Services\Messaging\PaymentReminderService;
use App\Services\Scheduling\BookingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\ClinicClosure;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

Artisan::command('subscriptions:notify-ending', function (SubscriptionService $subscriptions) use ($eachTenant) {
    $sent = 0;
    $eachTenant(function (Tenant $tenant) use ($subscriptions, &$sent) {
        $status = $subscriptions->status($tenant);
        if ($status->isFree || $status->endsOn === null || ! in_array($status->daysLeft, [3, 1], true)) {
            return; // nothing ends, or not a warning day (a renewal or plan change moves the end date)
        }
        // Claimed first, once per clinic, end date and warning, so reruns and parallel servers do not repeat it.
        $claimed = DB::table('subscription_expiry_notices')->insertOrIgnore([
            'tenant_id' => $tenant->id, 'ends_on' => $status->endsOn, 'days_before' => $status->daysLeft, 'sent_at' => now(),
        ]);
        if ($claimed === 0) {
            return;
        }

        $managers = User::query()->where('is_active', true)->get()->filter(fn (User $user) => $user->can('settings.manage'));
        Notification::send($managers, new SubscriptionEndingNotification(
            $tenant->name, $status->isTrial, $status->planName, $status->endsOn, $status->daysLeft, (string) $status->readOnlyFrom, $status->expiringFeatures,
        ));
        $sent++;
    });
    $this->info("Warned {$sent} clinic(s).");
})->purpose('Email clinic owners and settings managers 3 days and 1 day before a trial or plan ends');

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

/** Shown once, here only: the console API never reveals an authenticator secret. */
$showAuthenticator = function (Command $command, array $enrolment) {
    $command->warn('Add this to the authenticator app now (it is not shown again):');
    $command->line("  Secret: {$enrolment['secret']}");
    $command->line("  URI:    {$enrolment['uri']}");
};

Artisan::command('platform:create-admin {email} {name} {--password=}', function (PlatformTwoFactor $twoFactor) use ($showAuthenticator) {
    $password = $this->option('password') ?: Str::password(16);
    $admin = PlatformAdmin::query()->firstOrNew(['email' => strtolower($this->argument('email'))]);
    $admin->name = $this->argument('name');
    $admin->password = $password;
    $admin->save();
    $this->info("Platform admin {$admin->email} ready.");
    if (! $this->option('password')) {
        $this->warn("Generated password: {$password}");
    }
    if ($admin->two_factor_secret) {
        $this->info('The existing authenticator app stays; run platform:reset-2fa to replace it.');
    } else {
        $showAuthenticator($this, $twoFactor->enroll($admin));
    }
})->purpose('Create or reset a SYSNAC console administrator');

Artisan::command('platform:reset-2fa {email}', function (PlatformTwoFactor $twoFactor) use ($showAuthenticator) {
    $admin = PlatformAdmin::query()->where('email', strtolower($this->argument('email')))->first();
    if (! $admin) {
        $this->error('No console administrator has this email address.');

        return 1;
    }
    $showAuthenticator($this, $twoFactor->reset($admin));
    $this->info("The old authenticator app for {$admin->email} no longer works.");

    return 0;
})->purpose('Give a console administrator who lost their phone a new authenticator secret');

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
Schedule::command('subscriptions:notify-ending')->dailyAt('03:30')->withoutOverlapping()->onOneServer(); // 09:00 in India
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
