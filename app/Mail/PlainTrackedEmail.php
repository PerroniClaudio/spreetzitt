<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class PlainTrackedEmail extends Mailable
{
    public function __construct(public string $mailSubject, public string $body) {}

    public function build(): self
    {
        return $this->subject($this->mailSubject)->text('emails.tracked-plain');
    }
}
