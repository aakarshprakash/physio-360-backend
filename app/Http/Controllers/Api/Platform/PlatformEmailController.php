<?php

namespace App\Http\Controllers\Api\Platform;

use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\Mail\SmtpMailManager;
use App\Services\Mail\SmtpSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * SYSNAC's outgoing mail server: sign-up codes, password resets, support, and
 * the email of every clinic that has not set up its own. Wins over .env.
 *
 * @tags SYSNAC console
 */
class PlatformEmailController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'smtp' => SmtpSettings::describe(SmtpSettings::forPlatform()),
            'can_send' => SmtpSettings::platformCanSend(),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $smtp = SmtpSettings::fromRequest($request, SmtpSettings::forPlatform());
        PlatformSetting::put(SmtpSettings::KEY, SmtpSettings::seal($smtp));
        $this->audit->record('platform_email_changed', null, [], ['host' => $smtp['host'], 'username' => $smtp['username']]);

        return $this->show();
    }

    public function destroy(): JsonResponse
    {
        PlatformSetting::query()->whereKey(SmtpSettings::KEY)->delete();
        $this->audit->record('platform_email_changed', null, [], ['host' => null]);

        return $this->show();
    }

    /** Send a test email to the signed-in operator. */
    public function test(): JsonResponse
    {
        $to = Auth::guard('platform')->user()->email;
        SmtpSettings::sendTest($to, SmtpMailManager::PLATFORM);

        return response()->json(['data' => ['sent_to' => $to]]);
    }
}
