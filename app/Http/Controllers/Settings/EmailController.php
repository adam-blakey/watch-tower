<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Notifications\TestEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class EmailController extends Controller
{
    /**
     * Mailers that accept every email without delivering it to anyone.
     */
    public const UNDELIVERED_TRANSPORTS = ['log', 'array'];

    public function show(Request $request): Response
    {
        $mailer = (string) config('mail.default');
        $settings = (array) config("mail.mailers.{$mailer}", []);
        $transport = $settings['transport'] ?? null;

        return Inertia::render('settings/email', [
            'mail' => [
                'mailer' => $mailer,
                'transport' => $transport,
                'host' => $transport === 'smtp' ? ($settings['host'] ?? null) : null,
                'port' => $transport === 'smtp' ? ($settings['port'] ?? null) : null,
                'from_address' => config('mail.from.address'),
                'from_name' => config('mail.from.name'),
                'delivers' => ! in_array($transport, self::UNDELIVERED_TRANSPORTS, true),
            ],
            'recipient' => $request->user()->email,
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();

        try {
            $user->notifyNow(new TestEmail);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'The test email could not be sent: '.$exception->getMessage());
        }

        return back()->with('success', "Test email sent to {$user->email}.");
    }
}
