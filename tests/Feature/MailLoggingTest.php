<?php

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

it('logs the envelope of every mail notification sent, without its body', function () {
    Log::spy();
    $user = User::factory()->create(['email' => 'reset@example.com']);

    $user->notifyNow(new class extends Notification
    {
        public function via(object $notifiable): array
        {
            return ['mail'];
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)->subject('Reset your password')->line('secret-token-123');
        }
    });

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'Mail sent'
        && $context['to'] === ['reset@example.com']
        && $context['subject'] === 'Reset your password'
        && $context['notification'] !== null
        && ! str_contains(json_encode($context), 'secret-token-123'))->once();
});

it('keeps mail and notification entries in Telescope outside local', function (string $type) {
    $entry = IncomingEntry::make([])->type($type);

    expect(collect(Telescope::$filterUsing)->every(fn (Closure $filter): bool => $filter($entry)))->toBeTrue();
})->with([EntryType::MAIL, EntryType::NOTIFICATION]);
