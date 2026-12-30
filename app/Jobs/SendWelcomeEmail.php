<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\ActivationToken;
use App\Services\Email\TrackedEmail;

class SendWelcomeEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $user;

    protected $url;

    /**
     * Create a new job instance.
     */
    public function __construct($user, $url)
    {
        $this->user = $user;
        $this->url = $url;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $companyIds = $this->user->companies()->limit(2)->pluck('companies.id');
        $token = ActivationToken::where('uid', $this->user->id)
            ->where('token', basename($this->url))->first();

        if ($token) {
            TrackedEmail::invitation($this->user, $token, $companyIds->count() === 1 ? $companyIds->first() : null);
        }
    }
}
