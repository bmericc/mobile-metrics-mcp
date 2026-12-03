<?php

namespace App\Stores\Revenue;

use App\Models\StoreAccount;
use App\Stores\AppStore\AppStoreClient;
use App\Stores\AppStore\JwtSigner;
use App\Stores\AppStore\SalesReports;
use App\Stores\GooglePlay\BulkReports;
use App\Stores\GooglePlay\GoogleClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;

final class StoreRevenueReports
{
    private const GOOGLE_TYPES = [
        'charge', 'charge refund', 'charge rebill', 'google fee', 'google fee refund', 'google fee rebill',
        'tax', 'tax refund', 'tax rebill', 'adjustment', 'chargeback', 'chargeback reversal',
    ];

    public function __construct(
        private readonly ImportRevenue $importer,
        private readonly JwtSigner $signer,
    ) {}

    public function google(StoreAccount $account, CarbonImmutable $month): int
    {
        $client = new GoogleClient($account);
        $bucket = $client->bucket();
        if ($bucket === null) {
            throw new InvalidArgumentException('Google Play finans raporları için rapor bucket’ı gerekiyor.');
        }

        $prefix = 'earnings/earnings_'.$month->format('Ym');
        $objects = collect((new BulkReports($client))->objects($prefix))
            ->pluck('name')
            ->filter(fn (string $name) => str_ends_with(strtolower($name), '.zip'));
        if (! $objects->contains($prefix.'.zip')) {
            return 0;
        }

        $apps = $account->storeApps()->pluck('id', 'external_id');
        $documents = [];

        foreach ($objects as $name) {
            $content = $client->download('https://storage.googleapis.com/storage/v1/b/'.$bucket.'/o/'.rawurlencode($name).'?alt=media');
            $amounts = [];

            foreach (RevenueFile::rows(RevenueFile::googleCsv($content), [
                'transaction type', 'package id', 'buyer country', 'merchant currency', 'amount (merchant currency)',
            ]) as $row) {
                $app = $apps->get($row['package id']);
                if ($app === null || strtolower($row['sales channel'] ?? '') === 'outside play store') {
                    continue;
                }

                if (! in_array(strtolower($row['transaction type']), self::GOOGLE_TYPES, true)) {
                    throw new InvalidArgumentException('Google Play gelir raporunda desteklenmeyen işlem türü var.');
                }

                RevenueFile::addAmount($amounts, $app,
                    RevenueFile::money($row['amount (merchant currency)'], $row['merchant currency'], $row['buyer country']));
            }

            $documents[$name] = ['content' => $content, 'amounts' => array_values($amounts)];
        }

        $this->importer->replace($account, 'google:'.$month->format('Y-m'),
            $month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString(), $documents);

        return array_sum(array_map(fn (array $document) => count($document['amounts']), $documents));
    }

    public function apple(StoreAccount $account, CarbonImmutable $month): int
    {
        $vendor = SalesReports::vendorNumber($account);
        if ($vendor === null) {
            throw new InvalidArgumentException('Apple finans raporları için Vendor number gerekiyor.');
        }

        try {
            $content = (new AppStoreClient($account, $this->signer))->raw('/v1/financeReports', [
                'filter[regionCode]' => 'Z1',
                'filter[reportDate]' => $month->format('Y-m'),
                'filter[reportType]' => 'FINANCE_DETAIL',
                'filter[vendorNumber]' => $vendor,
            ]);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 404) {
                return 0;
            }

            throw $exception;
        }

        $apps = $account->storeApps()->pluck('id', 'external_id');
        $amounts = [];
        $from = $to = null;

        foreach (RevenueFile::rows(RevenueFile::appleTsv($content), [
            'start date', 'end date', 'apple identifier', 'country of sale', 'extended partner share', 'partner share currency',
        ], "\t") as $row) {
            $start = RevenueFile::date($row['start date'], 'm/d/Y');
            $end = RevenueFile::date($row['end date'], 'm/d/Y');
            $from ??= $start;
            $to ??= $end;

            if ($start !== $from || $end !== $to || $end < $start) {
                throw new InvalidArgumentException('Apple finans raporunda birbiriyle uyuşmayan mali dönem tarihleri var.');
            }

            if (($app = $apps->get($row['apple identifier'])) !== null) {
                RevenueFile::addAmount($amounts, $app,
                    RevenueFile::money($row['extended partner share'], $row['partner share currency'], $row['country of sale']));
            }
        }

        if ($from !== null) {
            $this->importer->replace($account, 'apple:'.$month->format('Y-m'), $from, $to, [
                'finance-detail' => ['content' => $content, 'amounts' => array_values($amounts)],
            ]);
        }

        return count($amounts);
    }
}
