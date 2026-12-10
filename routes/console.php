<?php

use App\Domain\Analytics\Actions\PurgeAnalyticsEvents;
use App\Domain\Aquarium\Actions\SendDueReminders;
use App\Domain\IdentityAccess\Actions\ExpireFishroom;
use App\Domain\IdentityAccess\Actions\PurgeUnverifiedAccounts;
use App\Domain\Shops\Actions\BuildDailyReports;
use App\Domain\Shops\Actions\ExpireOffers;
use App\Domain\Shops\Actions\ExpireOverdueOrders;
use App\Domain\Shops\Actions\NotifyRecordWatchers;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\PurgeOfferImports;
use App\Domain\Shops\Actions\PurgeShopApiLogs;
use App\Domain\Shops\Actions\PurgeShopArchives;
use App\Domain\Shops\Services\Actions\PseudonymizeServiceRequests;
use App\Support\Operations\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('shops:daily-reports {--date= : Data biznesowa w formacie RRRR-MM-DD}', function () {
    $date = $this->option('date');
    $today = now(config('app.display_timezone'))->toDateString();
    $validator = Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', "before:{$today}"]]);
    if ($date !== null && $validator->fails()) {
        $this->error('Podaj minioną datę biznesową w formacie RRRR-MM-DD.');

        return 1;
    }

    $count = app(BuildDailyReports::class)->handle(businessDate: $date);
    $this->info("Liczba zapisanych raportów: {$count}");

    return 0;
})->purpose('Generuje raporty dobowe sklepów');

Artisan::command('analytics:purge', function () {
    $count = app(PurgeAnalyticsEvents::class)->handle();
    $this->info("Liczba usuniętych zdarzeń: {$count}");

    return 0;
})->purpose('Usuwa zdarzenia telemetryczne starsze niż ustawiony okres retencji');

Schedule::call(fn () => app(ExpireFishroom::class)->handle())->daily()->name('expire-fishroom')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PurgeUnverifiedAccounts::class)->handle())->daily()->name('purge-unverified-accounts')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(ExpireOffers::class)->handle())->hourly()->name('expire-offers')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(ExpireOverdueOrders::class)->handle())->everyMinute()->name('expire-overdue-orders')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PurgeOfferImports::class)->handle())->hourly()->name('purge-offer-imports')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PurgeShopArchives::class)->handle())->hourly()->name('purge-shop-archives')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PurgeShopApiLogs::class)->handle())->daily()->name('purge-shop-api-logs')->onOneServer()->withoutOverlapping();
Schedule::command('analytics:purge')->daily()->name('purge-analytics-events')->onOneServer()->withoutOverlapping();
Schedule::command('shops:daily-reports')->hourly()->name('shop-daily-reports')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PseudonymizeOrders::class)->handle())->daily()->name('pseudonymize-orders')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(PseudonymizeServiceRequests::class)->handle())->daily()->name('pseudonymize-service-requests')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(NotifyRecordWatchers::class)->handle())->everyFifteenMinutes()->name('notify-record-watchers')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(SendDueReminders::class)->handle())->hourly()->name('send-due-reminders')->onOneServer()->withoutOverlapping();
Schedule::call(fn () => app(SchedulerHeartbeat::class)->beat())->everyMinute()->name('scheduler-heartbeat')->onOneServer()->withoutOverlapping();
Schedule::command('backup:run')->dailyAt((string) config('operations.backup.schedule.run_at', '02:30'))->name('backup-run')->onOneServer()->withoutOverlapping();
Schedule::command('backup:verify')->dailyAt((string) config('operations.backup.schedule.verify_at', '03:30'))->name('backup-verify')->onOneServer()->withoutOverlapping();
