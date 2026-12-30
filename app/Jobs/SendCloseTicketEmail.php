<?php

namespace App\Jobs;

use App\Jobs\Concerns\SendsUniqueEmails;
use App\Mail\CloseTicketEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Email\TrackedEmail;

class SendCloseTicketEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SendsUniqueEmails, SerializesModels;

    protected $ticket;

    protected $message;

    protected $brand_url;

    protected $sendToDataOwner;

    protected ?int $updateId = null;

    /**
     * Create a new job instance.
     */
    public function __construct($ticket, $message, $brand_url, $sendToDataOwner = false, ?int $updateId = null)
    {
        $this->ticket = $ticket;
        $this->message = $message;
        $this->brand_url = $brand_url;
        $this->sendToDataOwner = $sendToDataOwner;
        $this->updateId = $updateId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $referer = $this->ticket->referer;
        $refererIT = $this->ticket->refererIt;
        $sentEmails = [];

        // L'invio al data_owner è in un evento uguale a questo ma dispacciato a parte, con sendToDataOwner = true
        if ($this->sendToDataOwner == true) {
            $userLink = config('app.frontend_url').'/support/user/data-owner/ticket/'.$this->ticket->id;

            // Inviare la mail di chiusura al data-owner (ultimo argomento true)
            if (isset($this->ticket->company->data_owner_email) && $this->ticket->company->data_owner_email != null && filter_var($this->ticket->company->data_owner_email, FILTER_VALIDATE_EMAIL)) {
                $this->sendEmailOnce($sentEmails, $this->ticket->company->data_owner_email, function (string $email) use ($userLink): void {
                    $event = $this->updateId ?? $this->job?->uuid();
                    TrackedEmail::ticket(
                        $email,
                        new CloseTicketEmail($this->ticket, $this->message, $userLink, $this->brand_url, true),
                        $this->ticket,
                        'ticket_closed',
                        $this->updateId,
                        eventKey: $event ? $event.':data-owner' : null,
                    );
                });
            }

        } else {
            $userLink = config('app.frontend_url').'/support/user/ticket/'.$this->ticket->id;

            // Inviare la mail di chiusura all'utente che l'ha aperto, se non è admin
            if (! $this->ticket->user['is_admin'] && $this->ticket->user->email) {
                if (filter_var($this->ticket->user->email, FILTER_VALIDATE_EMAIL)) {
                    $this->sendEmailOnce($sentEmails, $this->ticket->user->email, function (string $email) use ($userLink): void {
                        TrackedEmail::ticket($email, new CloseTicketEmail($this->ticket, $this->message, $userLink, $this->brand_url), $this->ticket, 'ticket_closed', $this->updateId, true, $this->updateId ?? $this->job?->uuid());
                    });
                }
            }

            // Inviare la mail di chiusura al {{ strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('referente_it', 'referente IT')) }}
            if ($refererIT && $refererIT->email) {
                if (filter_var($refererIT->email, FILTER_VALIDATE_EMAIL)) {
                    $this->sendEmailOnce($sentEmails, $refererIT->email, function (string $email) use ($userLink): void {
                        TrackedEmail::ticket($email, new CloseTicketEmail($this->ticket, $this->message, $userLink, $this->brand_url), $this->ticket, 'ticket_closed', $this->updateId, true, $this->updateId ?? $this->job?->uuid());
                    });
                }
            }

            // Inviare la mail di chiusura al referente in sede, se è diverso dal {{ strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('referente_it', 'referente IT')) }}
            if ($referer && ($refererIT ? $refererIT->id !== $referer->id : true) && $referer->email) {
                if (filter_var($referer->email, FILTER_VALIDATE_EMAIL)) {
                    $this->sendEmailOnce($sentEmails, $referer->email, function (string $email) use ($userLink): void {
                        TrackedEmail::ticket($email, new CloseTicketEmail($this->ticket, $this->message, $userLink, $this->brand_url), $this->ticket, 'ticket_closed', $this->updateId, true, $this->updateId ?? $this->job?->uuid());
                    });
                }
            }
        }

    }
}
