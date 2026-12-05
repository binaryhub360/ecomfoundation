<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Requires one cron entry on the server:
        //   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1

        // POS sync bridge.
        if (config('sync.enabled')) {
            $schedule->job(new \App\Jobs\DeliverSyncOutbox())->everyMinute();
            $schedule->command('sync:prune-nonces')->daily();
        }

        // Work through queued jobs (QUEUE_CONNECTION=database). Exits when the
        // queue is empty or after 50 s, so it suits shared hosting without a
        // process supervisor. Keep it last: it blocks until it exits.
        $schedule->command('queue:work --stop-when-empty --max-time=50 --tries=3')
            ->everyMinute()
            ->withoutOverlapping(10);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
