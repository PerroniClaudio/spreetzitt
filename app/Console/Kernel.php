<?php

namespace App\Console;

use App\Services\Email\ExchangeBounceInbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        if (ExchangeBounceInbox::isConfigured()) {
            $schedule->command('email:sync-exchange-bounces')
                ->everyFiveMinutes()->onOneServer()->withoutOverlapping(4)->runInBackground();
        }

        $schedule->call(fn () => app(\App\Services\Email\EmailSender::class)->recover())
            ->name('recover-email-deliveries')->everyMinute()->onOneServer();

        $schedule->call(fn () => \App\Models\EmailDelivery::whereNotNull('payload')
            ->whereNotIn('status', ['pending', 'retrying', 'sending'])
            ->where('updated_at', '<', now()->subDays(config('email_delivery.payload_days')))
            ->update(['payload' => null]))
            ->name('purge-email-delivery-payloads')->daily()->onOneServer();

        // $schedule->command('inspire')->hourly();

        $schedule->job(new \App\Jobs\TicketStats)->everyFifteenMinutes()->onOneServer(); //ogni 15 min

        foreach (['08:00', '12:00', '16:00'] as $time) {
            $schedule->job(new \App\Jobs\PlatformActivity)->dailyAt($time)->onOneServer();
        }

        $isAutoAssignEnabled = config('app.auto_assign_ticket');

        if ($isAutoAssignEnabled) {
            $schedule->job(new \App\Jobs\AutoAssignTicket)->everyThirtyMinutes()->onOneServer();
        }

        //Send billing reminders
        $schedule->job(new \App\Jobs\SendBillingReminders)->dailyAt('06:00')->onOneServer();

        // Check hourly cost expiration weekly (every Monday at 08:00)
        $schedule->job(new \App\Jobs\CheckHourlyCostExpiration)->weeklyOn(1, '08:00')->onOneServer();

        // Esegui FetchNewsForSource per ogni NewsSource ogni giorno alle 6:00 - Da Fixare
        // $schedule->job(new \App\Jobs\FetchNewsForAllSources)->dailyAt('06:00');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
