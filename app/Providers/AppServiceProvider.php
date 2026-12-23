<?php

namespace App\Providers;

use App\Auth\TrustedDevice;
use App\Models\PersonalAccessToken;
use App\Models\PlatformAdmin;
use App\Reports\StaleSummaries;
use App\Services\Mail\SmtpMailManager;
use App\Support\Database\BlueprintMacros;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantlessEloquentUserProvider;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->extend('mail.manager', fn ($manager, $app) => new SmtpMailManager($app)); // mail servers set up in the app
    }

    public function boot(): void
    {
        BlueprintMacros::register();

        Model::shouldBeStrict(! $this->app->isProduction());

        Auth::provider('tenantless-eloquent', fn ($app, array $config) => new TenantlessEloquentUserProvider($app['hash'], $config['model']));
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8)->letters()->numbers());

        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim(config('app.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        StaleSummaries::register();
        $this->configureRateLimiting();
        $this->configureApiDocs();
    }

    private function configureRateLimiting(): void
    {
        // The class keeps staff #5, patient #5 and console admin #5 in separate buckets.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by(($user = $request->user()) ? $user::class.':'.$user->id : $request->ip()));

        // Credential endpoints: per account+IP and per IP, to slow both targeted and spray attacks, and per
        // account alone so that changing (or faking) the address does not buy unlimited guesses.
        // A browser with a device cookie for this very account (TrustedDevice) skips the per-account limit,
        // so an attacker elsewhere cannot lock the owner out by spending it.
        RateLimiter::for('login', function (Request $request) {
            $login = TrustedDevice::identifier($request);

            return array_filter([
                Limit::perMinute(5)->by($login.'|'.$request->ip()),
                Limit::perMinute(30)->by($request->ip()),
                $login !== '' && ! TrustedDevice::trusts($request) ? Limit::perHour(100)->by('account:'.$login) : null,
            ]);
        });

        // Patient password-reset codes: per number or address at the clinic, and per IP.
        RateLimiter::for('portal-reset', fn (Request $request) => [
            Limit::perHour(10)->by('reset:'.strtolower((string) $request->input('clinic')).':'.TrustedDevice::identifier($request)),
            Limit::perMinute(10)->by($request->ip()),
            Limit::perHour(60)->by($request->ip()),
        ]);

        RateLimiter::for('signup', fn (Request $request) => [Limit::perMinute(3)->by($request->ip()), Limit::perDay(10)->by($request->ip())]);

        RateLimiter::for('portal-booking', fn (Request $request) => Limit::perHour(20)->by('patient:'.Auth::guard('patient')->id()));

        // Public forms are also limited per clinic, so a flood from many addresses cannot bury its inbox.
        RateLimiter::for('public-enquiry', fn (Request $request) => [Limit::perMinute(3)->by($request->ip()), Limit::perDay(30)->by($request->ip()), Limit::perHour(120)->by('clinic:'.$request->route('slug'))]);

        // Public booking page: generous reads (slot browsing), tight writes.
        RateLimiter::for('public-booking-read', fn (Request $request) => Limit::perMinute(90)->by($request->ip()));
        RateLimiter::for('public-booking', fn (Request $request) => [Limit::perMinute(4)->by($request->ip()), Limit::perDay(25)->by($request->ip()), Limit::perHour(120)->by('clinic:'.$request->route('slug'))]);

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // Outbound messaging costs money per message and can be abused for spam.
        RateLimiter::for('messaging', fn (Request $request) => [
            Limit::perMinute(20)->by('user:'.$request->user()?->id),
            Limit::perHour(300)->by('tenant:'.$request->user()?->tenant_id),
        ]);

        RateLimiter::for('support', fn (Request $request) => Limit::perHour(30)->by('user:'.$request->user()?->id));
    }

    private function configureApiDocs(): void
    {
        Gate::define('viewApiDocs', fn ($user = null) => $this->app->environment('local')
            || Auth::guard('platform')->user() instanceof PlatformAdmin);

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $openApi->secure(SecurityScheme::apiKey('cookie', 'physio360_session'));
        });
    }
}
