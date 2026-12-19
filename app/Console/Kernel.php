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
        Commands\UpdateUserFromMemberApi::class,
        Commands\CleanupPaymentTokens::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();
        //$schedule->command('update:users')->dailyAt('4:00'); // 4 A.M
        // Define the scheduled command to run at 4 am IST (10:30 pm UTC)
        $schedule->command('update:users')->dailyAt('22:30');
        $schedule->command('payment-tokens:cleanup')->daily();
        // Automatic daily HDFC checks are paused; admin-requested previews remain enabled below.
        // $schedule->command('payments:recover-hdfc --preview')->dailyAt('02:00')->timezone('Asia/Kolkata')->withoutOverlapping(1440);
        $schedule->command('payments:recover-hdfc --preview')->everyMinute()
            ->when(function () { return \Illuminate\Support\Facades\Cache::has('hdfc-recovery-requested'); })
            ->withoutOverlapping(1440);
        //$schedule->command('update:users')->dailyAt('7:00');
        $schedule->command('payments:recover-razorpay --preview')->everyMinute()
            ->when(function () { return \Illuminate\Support\Facades\Cache::has('razorpay-recovery-requested'); })
            ->withoutOverlapping(1440);
        $schedule->command('payments:recover-axis --preview')->everyMinute()
            ->when(function () { return \Illuminate\Support\Facades\Cache::has('axis-recovery-requested'); })
            ->withoutOverlapping(1440);
        $schedule->command('payments:recover-payu --preview')->everyMinute()
            ->when(function () { return \Illuminate\Support\Facades\Cache::has('payu-recovery-requested'); })
            ->withoutOverlapping(1440);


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
