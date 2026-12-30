<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;

/**
 * Sent to the current address of an account when a change of the address was requested.
 */
class EmailChangeRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $newEmail) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        // The address is user input and mail lines are rendered as Markdown: show it as literal text.
        $address = '`' . str_replace('`', '', $this->newEmail) . '`';

        return (new MailMessage())
            ->subject(Lang::get('Your email address is being changed'))
            ->line(Lang::get('A change of the email address of your Eurofurence account to :email was requested.', ['email' => $address]))
            ->line(Lang::get('The change takes effect once the new address has been confirmed.'))
            ->line(Lang::get('If this was not you, change your password now and contact us.'));
    }
}
