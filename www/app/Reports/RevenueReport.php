<?php

namespace App\Reports;

use App\Enums\Store;
use App\Enums\SyncStatus;
use App\Jobs\SyncStoreRevenue;
use App\Models\RevenueAmount;
use App\Models\SyncRun;
use Illuminate\Database\Eloquent\Builder;

final class RevenueReport
{
    /**
     * @return array{rows: array, coverage: array, totals: array}
     */
    public function forApps(Builder $apps, string $from, string $to, ?string $currency = null, ?string $country = null, bool $byCountry = false): array
    {
        $selected = $apps->with('storeAccount:id,revenue_enabled')->orderBy('id')
            ->get(['id', 'name', 'store', 'store_account_id'])->keyBy('id');
        $enabled = $selected->filter(fn ($app) => $app->storeAccount->revenue_enabled);
        $lastSyncStatus = SyncRun::query()->whereIn('id', SyncRun::query()->selectRaw('MAX(id)')
            ->whereIn('store_account_id', $enabled->pluck('store_account_id')->unique())
            ->where('job', class_basename(SyncStoreRevenue::class))->groupBy('store_account_id'))
            ->pluck('status', 'store_account_id');
        $matched = RevenueAmount::query()
            ->join('raw_reports', 'raw_reports.id', '=', 'revenue_amounts.raw_report_id')
            ->join('store_accounts', 'store_accounts.id', '=', 'raw_reports.store_account_id')
            ->where('store_accounts.revenue_enabled', true)
            ->whereIn('revenue_amounts.store_app_id', $enabled->modelKeys())
            ->whereDate('raw_reports.period_start', '<=', $to)
            ->whereDate('raw_reports.period_end', '>=', $from)
            ->select('revenue_amounts.store_app_id', 'revenue_amounts.currency', 'revenue_amounts.country', 'revenue_amounts.amount',
                'raw_reports.period_start', 'raw_reports.period_end');

        $available = [];
        $exactPeriod = [];
        $rows = [];

        foreach ($matched->toBase()->cursor() as $item) {
            $app = $selected->get($item->store_app_id);
            $periodStart = substr($item->period_start, 0, 10);
            $periodEnd = substr($item->period_end, 0, 10);
            $available[$app->id] = true;

            if (($currency !== null && $currency !== $item->currency) || ($country !== null && $country !== $item->country)) {
                continue;
            }

            if ($periodStart === $from && $periodEnd === $to) {
                $exactPeriod[$app->id] = true;
            }

            $rowCountry = $byCountry || $country !== null ? ($item->country ?: null) : null;
            $group = implode(':', [$app->id, $periodStart, $periodEnd, $item->currency, $rowCountry]);
            $rows[$group] = [
                'store_app_id' => $app->id,
                'app' => $app->name,
                'store' => $app->store->value,
                'source' => match ($app->store) {
                    Store::GooglePlay => 'earnings',
                    Store::AppStore => 'finance_detail',
                    Store::AppGallery => 'settlement',
                },
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'currency' => $item->currency,
                'country' => $rowCountry,
                'amount' => bcadd($rows[$group]['amount'] ?? '0', (string) $item->amount, 6),
            ];
        }

        $coverage = $selected->map(function ($app) use ($available, $exactPeriod, $lastSyncStatus): array {
            return [
                'store_app_id' => $app->id,
                'app' => $app->name,
                'store' => $app->store->value,
                'status' => match (true) {
                    ! $app->storeAccount->revenue_enabled => 'unavailable',
                    isset($exactPeriod[$app->id]) => 'reported',
                    isset($available[$app->id]) => 'partial',
                    default => 'pending',
                },
                'last_sync_failed' => $lastSyncStatus->get($app->store_account_id) === SyncStatus::Failed,
            ];
        })->values()->all();

        $totals = [];
        if (! $byCountry && $country === null) {
            foreach (collect($rows)->groupBy('currency') as $unit => $currencyRows) {
                $matching = $currencyRows->filter(fn (array $row) => $row['period_start'] === $from && $row['period_end'] === $to);
                if ($matching->pluck('store_app_id')->unique()->count() === $selected->count()) {
                    $totals[] = [
                        'currency' => $unit,
                        'amount' => $matching->reduce(fn (string $sum, array $row) => bcadd($sum, $row['amount'], 6), '0'),
                    ];
                }
            }
        }

        return [
            'rows' => collect($rows)->sortBy([['period_start', 'desc'], ['store', 'asc'], ['store_app_id', 'asc'], ['currency', 'asc'], ['country', 'asc']])->values()->all(),
            'coverage' => $coverage,
            'totals' => $totals,
        ];
    }
}
