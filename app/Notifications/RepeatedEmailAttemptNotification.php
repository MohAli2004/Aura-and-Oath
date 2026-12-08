<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RepeatedEmailAttemptNotification extends Notification
{
    public function __construct(
        public string $email,
        public int $attempts,
        public ?User $customer = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Repeated attempts on one email')
            ->line($this->body());

        if ($this->customer && ! $this->customer->trashed()) {
            $mail->action('View customer', url('/admin/customers/'.$this->customer->id));
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Repeated attempts on one email',
            'message' => $this->body(),
            'url' => $this->customer && ! $this->customer->trashed()
                ? route('admin.customers.show', $this->customer)
                : route('admin.notifications.index'),
            'email' => $this->email,
            'attempts' => $this->attempts,
            'for_admin' => true,
        ];
    }

    protected function body(): string
    {
        return $this->email.' was submitted '.$this->attempts.' times. Check that the real owner of this inbox is the person using it.';
    }
}
