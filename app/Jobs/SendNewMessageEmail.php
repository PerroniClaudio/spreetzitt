<?php

namespace App\Jobs;

use App\Jobs\Concerns\SendsUniqueEmails;
use App\Mail\NewMessageEmail;
use App\Models\Group;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Email\TrackedEmail;

class SendNewMessageEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SendsUniqueEmails, SerializesModels;

    protected $ticket;

    protected $user;

    protected $message;

    protected $brand_url;

    protected ?int $messageId = null;

    /**
     * Create a new job instance.
     */
    public function __construct($ticket, $user, $message, $brand_url, ?int $messageId = null)
    {
        $this->ticket = $ticket;
        $this->user = $user;
        $this->message = $message;
        $this->brand_url = $brand_url;
        $this->messageId = $messageId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $ticketUser = $this->ticket->user;
        $handler = $this->ticket->handler;
        $referer = $this->ticket->referer;
        $refererIT = $this->ticket->refererIt;
        $link_user = config('app.frontend_url').'/support/user/ticket/'.$this->ticket->id;
        $link_admin = config('app.frontend_url').'/support/admin/ticket/'.$this->ticket->id;
        $userLogoRedirectUrl = config('app.frontend_url');
        $adminLogoRedirectUrl = config('app.frontend_url').'/support/admin';
        $supportMail = config('mail.to_address');
        $group = Group::where('id', $this->ticket->group_id)->first();
        $groupEmail = $group ? $group->email : null;
        $sentEmails = [];

        // Inviarlo all'utente che ha creato il ticket se non è admin e se non ha inviato lui il messaggio
        if (! $ticketUser->is_admin && $ticketUser->id !== $this->user->id && $ticketUser->email) {
            $this->sendEmailOnce($sentEmails, $ticketUser->email, function (string $email) use ($link_user, $userLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('user', $this->ticket, $this->message, $link_user, $this->brand_url, $userLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, true, $this->messageId ?? $this->job?->uuid());
            });
        }

        // Se chi ha creato il ticket è admin, se non l'ha inviato lui, solo se il ticket non ha il gestore, gli si invia la mail.
        if ($ticketUser->is_admin && $ticketUser->id !== $this->user->id && ! $handler && $ticketUser->email) {
            $this->sendEmailOnce($sentEmails, $ticketUser->email, function (string $email) use ($link_admin, $adminLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('admin', $this->ticket, $this->message, $link_admin, $this->brand_url, $adminLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, false, $this->messageId ?? $this->job?->uuid());
            });
        }

        // Inviarlo all'utente interessato (referer) se non l'ha inviato lui e se è diverso dal {{ strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('referente_it', 'referente IT')) }}
        if ($referer && $referer->id !== $this->user->id && ($refererIT ? $refererIT->id !== $referer->id : true) && $referer->email) {
            $this->sendEmailOnce($sentEmails, $referer->email, function (string $email) use ($link_user, $userLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('referer', $this->ticket, $this->message, $link_user, $this->brand_url, $userLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, true, $this->messageId ?? $this->job?->uuid());
            });
        }

        // Inviarlo al {{ strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('referente_it', 'referente IT')) }} se non l'ha inviato lui
        if ($refererIT && $refererIT->id !== $this->user->id && $refererIT->email) {
            $this->sendEmailOnce($sentEmails, $refererIT->email, function (string $email) use ($link_user, $userLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('referer_it', $this->ticket, $this->message, $link_user, $this->brand_url, $userLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, true, $this->messageId ?? $this->job?->uuid());
            });
        }

        // Inviarlo al gruppo se non l'ha inviato un admin
        $sentToGroup = false;
        if ($groupEmail && ! $this->user->is_admin) {
            $sentBeforeGroup = count($sentEmails);
            $this->sendEmailOnce($sentEmails, $groupEmail, function (string $email) use ($link_admin, $adminLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('admin', $this->ticket, $this->message, $link_admin, $this->brand_url, $adminLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, false, $this->messageId ?? $this->job?->uuid());
            });
            $sentToGroup = count($sentEmails) > $sentBeforeGroup;
        }

        // Il codice corretto dovrebbe essere questo, ma il fatto è che non riesco a replicare il doppio messaggio per fare il test. Devo riprovarci.
        // Inviarlo al gestore se c'è, non l'ha inviato lui e non è stato inviato al gruppo (perchè il gestore dovrebbe già essere nel gruppo e non serve inviarla due volte).
        if ($handler && $handler->id !== $this->user->id && $handler->email && ! $sentToGroup) {
            $this->sendEmailOnce($sentEmails, $handler->email, function (string $email) use ($link_admin, $adminLogoRedirectUrl): void {
                TrackedEmail::ticket($email, new NewMessageEmail('admin', $this->ticket, $this->message, $link_admin, $this->brand_url, $adminLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, false, $this->messageId ?? $this->job?->uuid());
            });
        }

        // Inviarlo al supporto in ogni caso
        $this->sendEmailOnce($sentEmails, $supportMail, function (string $email) use ($link_admin, $adminLogoRedirectUrl): void {
            TrackedEmail::ticket($email, new NewMessageEmail('support', $this->ticket, $this->message, $link_admin, $this->brand_url, $adminLogoRedirectUrl, $this->user), $this->ticket, 'ticket_message', $this->messageId, false, $this->messageId ?? $this->job?->uuid());
        });

    }
}
