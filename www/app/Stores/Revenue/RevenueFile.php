<?php

namespace App\Stores\Revenue;

use App\Stores\Csv;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Intl\Currencies;
use ZipArchive;

final class RevenueFile
{
    public static function date(string $value, string $format): string
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
        if ($date === false || $date->format($format) !== $value) {
            throw new InvalidArgumentException('Gelir raporundaki dönem tarihi geçersiz.');
        }

        return $date->format('Y-m-d');
    }

    /**
     * @return iterable<array<string, string>>
     */
    public static function rows(string $content, array $columns, string $delimiter = ','): iterable
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, Csv::decode($content));
            rewind($stream);
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            $header = array_map(fn ($name) => strtolower(trim((string) $name)), $header ?: []);

            if (array_diff($columns, $header) || count($header) !== count(array_unique($header))) {
                throw new InvalidArgumentException('Gelir raporunda gereken sütunlar bulunamadı: '.implode(', ', $columns));
            }

            while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header)) {
                    throw new InvalidArgumentException('Gelir raporundaki bir satırın sütun sayısı eşleşmiyor.');
                }

                yield array_combine($header, array_map(fn ($value) => trim((string) $value), $values));
            }
        } finally {
            fclose($stream);
        }
    }

    public static function googleCsv(string $content): string
    {
        $file = tmpfile();
        $zip = new ZipArchive;
        $opened = false;
        try {
            fwrite($file, $content);
            $opened = $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::RDONLY) === true;
            if (! $opened) {
                throw new InvalidArgumentException('Google Play gelir arşivi okunamadı.');
            }

            $csv = null;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $member = $zip->statIndex($index);
                if (! str_ends_with(strtolower($member['name']), '.csv')) {
                    continue;
                }
                if ($csv !== null || $member['size'] > 128 * 1024 * 1024) {
                    throw new InvalidArgumentException('Google Play gelir arşivindeki CSV dosyası tek olmalı ve 128 MB sınırını aşmamalı.');
                }

                $csv = $zip->getFromIndex($index);
            }

            if (! is_string($csv)) {
                throw new InvalidArgumentException('Google Play gelir arşivinde CSV bulunamadı.');
            }

            return $csv;
        } finally {
            if ($opened) {
                $zip->close();
            }
            fclose($file);
        }
    }

    public static function appleTsv(string $content): string
    {
        if (! str_starts_with($content, "\x1f\x8b")) {
            return $content;
        }

        $decoded = @gzdecode($content, 128 * 1024 * 1024);

        return $decoded === false
            ? throw new RuntimeException('Apple finans raporu açılamadı veya boyut sınırını aştı.')
            : $decoded;
    }

    /**
     * @return array{currency: string, country: string, amount: string}
     */
    public static function money(string $amount, string $currency, string $country = ''): array
    {
        $currency = strtoupper($currency);
        $country = strtoupper($country);

        if (! Currencies::exists($currency) || ($country !== '' && ! preg_match('/^[A-Z]{2}$/D', $country))
            || ! preg_match('/^[+-]?\d{1,16}(?:\.\d{1,6})?$/D', $amount)) {
            throw new InvalidArgumentException('Gelir raporunda geçersiz tutar, para birimi veya ülke kodu var.');
        }

        return ['currency' => $currency, 'country' => $country, 'amount' => $amount];
    }

    /**
     * @param  array<string, array{store_app_id: int, currency: string, country: string, amount: string}>  $totals
     * @param  array{currency: string, country: string, amount: string}  $money
     */
    public static function addAmount(array &$totals, int $appId, array $money): void
    {
        $group = implode(':', [$appId, $money['currency'], $money['country']]);
        $amount = bcadd($totals[$group]['amount'] ?? '0', $money['amount'], 6);
        $totals[$group] = ['store_app_id' => $appId, ...$money, 'amount' => $amount];
    }
}
