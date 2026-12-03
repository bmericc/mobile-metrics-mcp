<?php

namespace App\Jobs;

use App\Enums\Store;
use App\Jobs\Concerns\RecordsSyncRun;
use App\Models\StoreAccount;
use App\Stores\Revenue\StoreRevenueReports;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncStoreRevenue implements ShouldBeUnique, ShouldQueue
{
    use Queueable, RecordsSyncRun;

    public int $uniqueFor = 3600;

    public function __construct(public StoreAccount $account, public string $month) {}

    public function uniqueId(): string
    {
        return $this->account->id.':'.$this->month;
    }

    public function handle(StoreRevenueReports $reports): void
    {
        if (! $this->account->revenue_enabled || $this->account->store === Store::AppGallery) {
            return;
        }

        $month = CarbonImmutable::createFromFormat('!Y-m', $this->month);
        $this->recordSyncRun($this->account, null, fn (): int => match ($this->account->store) {
            Store::GooglePlay => $reports->google($this->account, $month),
            Store::AppStore => $reports->apple($this->account, $month),
        });
    }
}
