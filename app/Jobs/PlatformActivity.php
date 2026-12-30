<?php

namespace App\Jobs;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Email\TrackedEmail;

class PlatformActivity implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        //
        $tickets = Ticket::where('status', '!=', 7)->with('company', 'ticketType')->orderBy('created_at', 'desc')->get();
        $supportMail = config('mail.to_address');
        foreach (array_unique(array_filter([$supportMail, 'p.massafra@ifortech.com', 'e.salsano@ifortech.com', 'c.perroni@ifortech.com'])) as $recipient) {
            TrackedEmail::enqueue($recipient, new \App\Mail\PlatformActivityMail($tickets), 'platform_activity', [
                'event_key' => $this->job?->uuid(),
            ]);
        }
    }
}
