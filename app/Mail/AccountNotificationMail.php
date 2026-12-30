<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AccountNotificationMail extends Mailable
{
    use SerializesModels;

    public function __construct(public User $user, public ?string $resetToken = null) {}

    public function build(): self
    {
        $notification = $this->resetToken
            ? new ResetPassword($this->resetToken)
            : new VerifyEmail;
        $mail = $notification->toMail($this->user);

        return $this->subject($mail->subject)->markdown($mail->markdown, $mail->data());
    }
}
