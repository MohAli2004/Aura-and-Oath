<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailSecurityAlertNotification extends Notification
{
    public function __construct(public int $attempts) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('storefront.email_security_subject'))
            ->greeting(__('storefront.email_security_greeting', ['name' => $notifiable->name]))
            ->line(__('storefront.email_security_mail', ['count' => $this->attempts]))
            ->action(__('storefront.sign_in'), url('/login'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => __('storefront.email_security_subject'),
            'message' => __('storefront.email_security_mail', ['count' => $this->attempts]),
            'url' => route('login'),
        ];
    }
}
