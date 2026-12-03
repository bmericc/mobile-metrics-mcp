<?php

namespace App\Stores\Revenue;

use App\Enums\Store;
use App\Models\RevenueAmount;
use App\Models\StoreAccount;
use App\Models\StoreApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final class ImportRevenue
{
    public function huawei(StoreApp $app, string $from, string $to, string $content): void
    {
        $account = $app->storeAccount;
        $from = RevenueFile::date($from, 'Y-m-d');
        $to = RevenueFile::date($to, 'Y-m-d');

        if ($account->store !== Store::AppGallery || $app->store !== Store::AppGallery || $to < $from) {
            throw new InvalidArgumentException('Geçerli bir AppGallery uygulaması ve rapor dönemi seçin.');
        }

        $amounts = [];
        foreach (RevenueFile::rows($content, ['amount', 'currency']) as $row) {
            RevenueFile::addAmount($amounts, $app->id,
                RevenueFile::money($row['amount'], $row['currency'], $row['country'] ?? ''));
        }

        if ($amounts === []) {
            throw new InvalidArgumentException('Uzlaşma dosyasında en az bir gelir satırı olmalı.');
        }
        foreach (collect($amounts)->groupBy('currency') as $currencyAmounts) {
            if ($currencyAmounts->contains('country', '') && $currencyAmounts->contains(fn (array $row) => $row['country'] !== '')) {
                throw new InvalidArgumentException('Aynı para birimi için ülke satırlarıyla genel toplamı birlikte yüklemeyin.');
            }
        }

        $this->replace($account, "huawei:{$app->id}:{$from}:{$to}", $from, $to, [
            'settlement' => ['content' => $content, 'amounts' => array_values($amounts)],
        ], $app);
    }

    /**
     * Replace the published amounts for this source period after all its files have been parsed.
     *
     * @param  array<string, array{content: string, amounts: array<array{store_app_id: int, currency: string, country: string, amount: string}>}>  $documents
     */
    public function replace(StoreAccount $account, string $periodKey, string $from, string $to, array $documents, ?StoreApp $manualApp = null): void
    {
        DB::transaction(function () use ($account, $periodKey, $from, $to, $documents, $manualApp): void {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->id);
            if (! $account->revenue_enabled) {
                throw new InvalidArgumentException('Mağaza hesabında gelir raporlamasını etkinleştirin.');
            }

            $source = 'revenue:'.$periodKey.':';
            $rawReports = $account->rawReports()->where('source', 'like', $source.'%');
            if ($manualApp !== null) {
                $appExists = $account->storeApps()->whereKey($manualApp->id)->lockForUpdate()->first();
                $overlapping = $account->rawReports()
                    ->where('store_app_id', $manualApp->id)
                    ->where('source', 'like', 'revenue:huawei:%')
                    ->where('source', 'not like', $source.'%')
                    ->whereDate('period_start', '<=', $to)
                    ->whereDate('period_end', '>=', $from)
                    ->exists();
                if (! $appExists || $overlapping) {
                    throw new InvalidArgumentException('Bu uygulama için çakışan bir uzlaşma dönemi var veya uygulama bu hesaba bağlı değil.');
                }
            }

            RevenueAmount::query()->whereIn('raw_report_id', $rawReports->select('id'))->delete();
            $knownApps = $account->storeApps()->lockForUpdate()->pluck('id')->flip();
            $seen = [];

            foreach ($documents as $name => $document) {
                $checksum = hash('sha256', $document['content']);
                if (isset($seen[$checksum])) {
                    continue;
                }
                $seen[$checksum] = true;

                $key = hash('sha256', $source.$name);
                $path = "raw-reports/{$account->store->value}/{$account->id}/revenue/{$key}-{$checksum}";
                if (! Storage::disk('local')->exists($path) && ! Storage::disk('local')->put($path, $document['content'])) {
                    throw new RuntimeException('Gelir raporu özel depolama alanına yazılamadı.');
                }

                $raw = $account->rawReports()->updateOrCreate(['path' => $path], [
                    'store_app_id' => $manualApp?->id,
                    'source' => $source.$key,
                    'period_start' => $from,
                    'period_end' => $to,
                    'checksum' => $checksum,
                    'processed_at' => now(),
                ]);

                $amounts = [];
                foreach ($document['amounts'] as $amount) {
                    if (! $knownApps->has($amount['store_app_id'])) {
                        continue;
                    }

                    $amounts[] = ['raw_report_id' => $raw->id, ...$amount];
                }

                foreach (array_chunk($amounts, 500) as $chunk) {
                    RevenueAmount::query()->insert($chunk);
                }
            }
        });
    }
}
