<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class ConfirmEmailNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute(
            'email.confirm',
            now()->addHour(),
            [
                'user' => $notifiable->getKey(),
                'hash' => sha1((string) $notifiable->email),
            ]
        );

        return (new MailMessage)
            ->subject(__('storefront.email_confirm_subject'))
            ->line(__('storefront.email_confirm_mail'))
            ->action(__('storefront.email_confirm_action'), $url);
    }
}
