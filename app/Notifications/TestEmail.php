<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TestEmail extends Notification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('['.config('app.name').'] Test email')
            ->greeting('Email is working')
            ->line('This is a test email sent from the Email settings page. Issue notifications are sent through the same mailer.')
            ->action('Open '.config('app.name'), route('home'));
    }
}
