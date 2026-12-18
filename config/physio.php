<?php

return [

    /*
    | SYSNAC support desk shown in the clinic portal's Help & Support page.
    | New tickets and clinic replies are emailed to support.email.
    */
    'support' => [
        'email' => env('SYSNAC_SUPPORT_EMAIL', 'support@sysnac.com'),
        'phone' => env('SYSNAC_SUPPORT_PHONE', '+91 484 000 0000'),
        'whatsapp' => env('SYSNAC_SUPPORT_WHATSAPP'),
        'hours' => env('SYSNAC_SUPPORT_HOURS', 'Mon–Sat, 9:00–18:00 IST'),
        'docs_url' => env('SYSNAC_DOCS_URL'),
    ],

    /*
    | SMS / WhatsApp delivery. Each clinic stores its own Twilio credentials
    | (encrypted, Settings → Messaging). Without them, messages are logged as
    | "manual" and staff send them via a prefilled WhatsApp / SMS link.
    */
    /*
    | Self-service sign-up from the clinic app: a new clinic gets a free trial,
    | then chooses a plan and pays (Settings → Subscription).
    */
    'signup' => [
        'enabled' => (bool) env('SELF_SIGNUP_ENABLED', true),
        'trial_days' => (int) env('TRIAL_DAYS', 14),
    ],

    /*
    | SYSNAC's own subscription invoices. Plan and add-on prices are before
    | tax; set the rate here once the tax treatment is confirmed.
    */
    'billing' => [
        'tax_percent' => (float) env('SUBSCRIPTION_TAX_PERCENT', 0),
    ],

    /*
    | Messages staff may send from the app in 24 hours, per clinic. Anyone can
    | start a trial, so trials get far less: email goes out in SYSNAC's name.
    */
    'messaging' => [
        'daily_limit' => (int) env('MESSAGES_DAILY_LIMIT', 2000),
        'trial_daily_limit' => (int) env('MESSAGES_TRIAL_DAILY_LIMIT', 50),
    ],

    'twilio' => [
        'base_url' => env('TWILIO_BASE_URL', 'https://api.twilio.com'),
    ],

];
