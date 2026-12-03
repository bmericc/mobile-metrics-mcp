<x-filament-widgets::widget>
    @include('filament.product-report._styles')
    <x-filament::section heading="Net mağaza geliri" description="Tutarlar mağazanın rapor döneminde ve orijinal para biriminde gösterilir.">
        {{ $this->dates }}

        @if ($rows === [])
            <p class="kr-empty">Seçilen aralıkta gelir raporu bulunamadı.</p>
        @else
            <div class="kr-scroll">
                <table class="kr-table">
                    <thead>
                        <tr><th>Uygulama</th><th>Mağaza</th><th>Rapor dönemi</th><th class="num">Net gelir</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ $row['app'] }}</td>
                                <td>{{ \App\Enums\Store::from($row['store'])->label() }}</td>
                                <td>{{ $row['period_start'] }} – {{ $row['period_end'] }}</td>
                                <td class="num">{{ rtrim(rtrim($row['amount'], '0'), '.') }} {{ $row['currency'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($totals !== [])
                        <tfoot>
                            @foreach ($totals as $total)
                                <tr><td colspan="3">Dönem toplamı</td><td class="num">{{ rtrim(rtrim($total['amount'], '0'), '.') }} {{ $total['currency'] }}</td></tr>
                            @endforeach
                        </tfoot>
                    @endif
                </table>
            </div>
        @endif

        @foreach ($coverage as $item)
            @if ($item['status'] !== 'reported')
                <p class="kr-muted">
                    {{ $item['app'] }} · {{ \App\Enums\Store::from($item['store'])->label() }} ·
                    {{ match ($item['status']) {
                        'unavailable' => 'Gelir raporlaması kapalı veya mağaza ayarları eksik.',
                        'partial' => 'Rapor kapsamı seçilen dönemle tam eşleşmiyor.',
                        default => $item['last_sync_failed'] ? 'Son gelir eşitlemesi başarısız.' : 'Rapor bekleniyor.',
                    } }}
                </p>
            @endif
        @endforeach
    </x-filament::section>
</x-filament-widgets::widget>
