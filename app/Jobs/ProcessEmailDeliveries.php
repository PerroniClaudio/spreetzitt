<?php

namespace App\Jobs;

use App\Services\Email\EmailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

class ProcessEmailDeliveries implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 60;

    public function __construct(public ?int $scheduledFor = null) {}

    public function uniqueId(): string
    {
        return $this->scheduledFor ? 'scheduled:'.$this->scheduledFor : 'immediate';
    }

    public function uniqueFor(): int
    {
        return max(0, ($this->scheduledFor ?? time()) - time()) + 90;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store(config('email_delivery.cache_store'));
    }

    public function handle(EmailSender $sender): void
    {
        $delay = $sender->processNext();

        // The scheduler also recovers pending deliveries if a worker or dispatch stops.
        if ($delay !== null && config('queue.default') !== 'sync') {
            $when = time() + $delay;
            self::dispatch($when)->delay($delay);
        }
    }
}
