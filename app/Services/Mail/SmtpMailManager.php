<?php

namespace App\Services\Mail;

use App\Tenancy\TenantContext;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Picks the mail server for each email: the current clinic's own if it set one
 * up, else SYSNAC's from the console, else the one in .env. Mail that SYSNAC
 * itself sends asks for the "platform" mailer, which skips the clinic's.
 */
class SmtpMailManager extends MailManager
{
    public const PLATFORM = 'platform';

    public function mailer($name = null)
    {
        if ($name !== null && $name !== self::PLATFORM) {
            return parent::mailer($name);
        }

        $tenant = $name === null ? $this->app->make(TenantContext::class)->tenant() : null;
        if ($tenant && $smtp = SmtpSettings::forClinic($tenant)) {
            return $this->smtp($smtp, publicOnly: true);
        }

        // Built per email rather than kept: queue workers run for days and must notice new settings.
        return ($smtp = SmtpSettings::forPlatform()) ? $this->smtp($smtp, publicOnly: false) : parent::mailer();
    }

    private function smtp(array $smtp, bool $publicOnly): Mailer
    {
        $mailer = $this->build([
            'transport' => 'smtp',
            'scheme' => $smtp['port'] === 465 ? 'smtps' : 'smtp',
            'require_tls' => true,
            'timeout' => $this->app['config']['mail.mailers.smtp.timeout'],
            'local_domain' => $this->app['config']['mail.mailers.smtp.local_domain'],
        ] + $smtp);
        $mailer->alwaysFrom($smtp['from_address'], $smtp['from_name']);

        $transport = $mailer->getSymfonyTransport();
        $stream = $transport instanceof EsmtpTransport ? $transport->getStream() : null;
        if ($publicOnly && $stream instanceof SocketStream) {
            $stream->setHost(PublicHost::resolve($smtp['host']));
            $stream->setStreamOptions(['ssl' => ['peer_name' => $smtp['host']]]); // the certificate is for the name, not the address
        }

        return $mailer;
    }
}
