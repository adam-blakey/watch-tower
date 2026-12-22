<?php

use App\Models\User;
use App\Notifications\TestEmail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->withoutVite();
    $this->superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
});

it('is only open to super admins', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $this->actingAs($admin)->get(route('settings.email.show'))->assertForbidden();
    $this->actingAs($admin)->post(route('settings.email.test'))->assertForbidden();
});

it('shows the mail configuration and warns when the mailer does not deliver', function () {
    config(['mail.default' => 'log', 'mail.from.address' => 'watch@example.test']);

    $this->actingAs($this->superAdmin)
        ->get(route('settings.email.show'))
        ->assertInertia(fn ($page) => $page
            ->component('settings/email')
            ->where('mail.mailer', 'log')
            ->where('mail.delivers', false)
            ->where('mail.from_address', 'watch@example.test')
            ->where('recipient', $this->superAdmin->email));

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);

    $this->actingAs($this->superAdmin)
        ->get(route('settings.email.show'))
        ->assertInertia(fn ($page) => $page
            ->where('mail.delivers', true)
            ->where('mail.host', 'smtp.example.test')
            ->where('mail.port', 587));
});

it('sends a test email to the signed-in user straight away', function () {
    Notification::fake();

    $this->actingAs($this->superAdmin)
        ->from(route('settings.email.show'))
        ->post(route('settings.email.test'))
        ->assertRedirect(route('settings.email.show'))
        ->assertSessionHas('success');

    Notification::assertSentTo($this->superAdmin, TestEmail::class);
});

it('shows the error when the mail server refuses the email', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);

    $this->actingAs($this->superAdmin)
        ->from(route('settings.email.show'))
        ->post(route('settings.email.test'))
        ->assertRedirect(route('settings.email.show'))
        ->assertSessionHas('error', fn (string $error) => str_starts_with($error, 'The test email could not be sent:'));
});
