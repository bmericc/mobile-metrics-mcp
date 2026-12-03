<?php

use App\Enums\Store;
use App\Jobs\SyncStoreAccount;
use App\Jobs\SyncStoreRevenue;
use App\Models\StoreAccount;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mağaza raporları genelde gece yarısından sonra (UTC) güncelleniyor.
Schedule::call(function () {
    StoreAccount::query()->where('status', 'active')->each(fn (StoreAccount $account) => SyncStoreAccount::dispatch($account));
})->dailyAt('06:00')->name('sync-store-accounts')->withoutOverlapping();

Schedule::call(function () {
    $month = today()->startOfMonth();
    StoreAccount::query()->where('status', 'active')->where('revenue_enabled', true)
        ->whereIn('store', [Store::GooglePlay->value, Store::AppStore->value])
        ->each(function (StoreAccount $account) use ($month): void {
            SyncStoreRevenue::dispatch($account, $month->copy()->subMonth()->format('Y-m'));
            SyncStoreRevenue::dispatch($account, $month->copy()->subMonths(2)->format('Y-m'));
        });
})->dailyAt('07:00')->name('sync-store-revenue')->withoutOverlapping();
