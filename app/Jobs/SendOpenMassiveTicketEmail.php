<?php

namespace App\Jobs;

use App\Jobs\Concerns\SendsUniqueEmails;
use App\Mail\OpenMassiveTicketEmail;
use App\Models\Group;
use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Email\TrackedEmail;

class SendOpenMassiveTicketEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SendsUniqueEmails, SerializesModels;

    protected $ticketsInfo;

    protected $brand_url;

    /**
     * Create a new job instance.
     */
    public function __construct($ticketsInfo, $brand_url)
    {
        $this->ticketsInfo = $ticketsInfo;
        $this->brand_url = $brand_url;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (empty($this->ticketsInfo)) {
            return;
        }

        $sampleTicket = Ticket::findOrFail($this->ticketsInfo[0]['id']);

        $ticketUser = $sampleTicket->user;
        $company = $sampleTicket->company;
        $ticketType = $sampleTicket->ticketType;
        $category = $ticketType->category;
        $group = Group::where('id', $sampleTicket->group_id)->first();
        $groupEmail = $group ? $group->email : null;

        $supportMail = config('mail.to_address');
        $sentEmails = [];
        // Inviarla anche a tutti i membri del gruppo?
        // In ogni caso invia la mail al supporto ed al gruppo di appartenenza.
        $this->sendEmailOnce($sentEmails, $supportMail, function (string $email) use ($sampleTicket, $company, $ticketType, $category): void {
            TrackedEmail::ticket($email, new OpenMassiveTicketEmail($this->ticketsInfo, $company, $ticketType, $category, $this->brand_url, 'admin'), $sampleTicket, 'tickets_imported', null, false, $this->job?->uuid());
        });
        $this->sendEmailOnce($sentEmails, $groupEmail, function (string $email) use ($sampleTicket, $company, $ticketType, $category): void {
            TrackedEmail::ticket($email, new OpenMassiveTicketEmail($this->ticketsInfo, $company, $ticketType, $category, $this->brand_url, 'admin'), $sampleTicket, 'tickets_imported', null, false, $this->job?->uuid());
        });
        // Altrimenti si potrebbe inviare una mail al supporto per avvisare che il gruppo non ha un indirizzo email associato. Utile solo per i gruppi preesistenti.

        // Se l'utente che ha creato il ticket non è admin invia la mail anche a lui.
        if (! $ticketUser['is_admin']) {
            $this->sendEmailOnce($sentEmails, $ticketUser['email'], function (string $email) use ($sampleTicket, $company, $ticketType, $category): void {
                TrackedEmail::ticket($email, new OpenMassiveTicketEmail($this->ticketsInfo, $company, $ticketType, $category, $this->brand_url, 'user'), $sampleTicket, 'tickets_imported', null, false, $this->job?->uuid());
            });
        }

        $referer = $sampleTicket->referer;
        $refererIT = $sampleTicket->refererIt;

        // Se l'utente interessato (referer) è impostato ed è diverso dall'utente che ha aperto il ticket, gli invia la mail.
        if ($referer && $referer->id !== $ticketUser->id && $referer->email) {
            $this->sendEmailOnce($sentEmails, $referer->email, function (string $email) use ($sampleTicket, $company, $ticketType, $category): void {
                TrackedEmail::ticket($email, new OpenMassiveTicketEmail($this->ticketsInfo, $company, $ticketType, $category, $this->brand_url, 'referer'), $sampleTicket, 'tickets_imported', null, false, $this->job?->uuid());
            });
        }

        // Se il {{ strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('referente_it', 'referente IT')) }} è impostato ed è diverso dall'utente e dall'utente interessato (referer), gli invia la mail.
        if ($refererIT && ($referer ? $refererIT->id !== $referer->id : true) && $refererIT->id !== $ticketUser->id && $refererIT->email) {
            $this->sendEmailOnce($sentEmails, $refererIT->email, function (string $email) use ($sampleTicket, $company, $ticketType, $category): void {
                TrackedEmail::ticket($email, new OpenMassiveTicketEmail($this->ticketsInfo, $company, $ticketType, $category, $this->brand_url, 'referer_it'), $sampleTicket, 'tickets_imported', null, false, $this->job?->uuid());
            });
        }

    }
}
