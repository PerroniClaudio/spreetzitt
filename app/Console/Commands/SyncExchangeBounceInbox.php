<?php

namespace App\Console\Commands;

use App\Services\Email\ExchangeBounceInbox;
use Illuminate\Console\Command;

class SyncExchangeBounceInbox extends Command
{
    protected $signature = 'email:sync-exchange-bounces';

    protected $description = 'Registra i mancati recapiti rilevati nella casella Exchange Online configurata';

    public function handle(ExchangeBounceInbox $inbox): int
    {
        if (ExchangeBounceInbox::isConfigured()) {
            $this->info('Esiti aggiornati: '.$inbox->sync());
        }

        return self::SUCCESS;
    }
}
