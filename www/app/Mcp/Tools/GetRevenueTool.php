<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ScopesToUser;
use App\Reports\RevenueReport;
use App\Stores\Metric;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Mağaza finans raporlarındaki net geliştirici gelirini, orijinal para birimini ve kaynak dönem tarihlerini döndürür. Tam eşleşen dönemler ve aynı para birimi için toplam verir. Boş kapsam sıfır gelir ifade etmez.')]
class GetRevenueTool extends Tool
{
    use ScopesToUser;

    public function handle(Request $request, RevenueReport $report): ResponseFactory
    {
        $validated = $request->validate([
            ...$this->appFilterRules(),
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'currency' => 'sometimes|alpha:ascii|size:3',
            'country' => 'sometimes|alpha:ascii|size:2',
            'group_by_country' => 'sometimes|boolean',
        ]);

        return Response::structured([
            'metric' => Metric::REVENUE,
            ...$report->forApps(
                $this->apps($request),
                $validated['from'],
                $validated['to'],
                isset($validated['currency']) ? strtoupper($validated['currency']) : null,
                isset($validated['country']) ? strtoupper($validated['country']) : null,
                (bool) ($validated['group_by_country'] ?? false),
            ),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->appFilterSchema($schema),
            'from' => $schema->string()->required()->description('Başlangıç tarihi (YYYY-MM-DD).'),
            'to' => $schema->string()->required()->description('Bitiş tarihi (YYYY-MM-DD), dahil.'),
            'currency' => $schema->string()->description('ISO para birimi kodu, ör. TRY. Dönüşüm yapılmaz.'),
            'country' => $schema->string()->description('Kaynak rapordaki satış ülkesi, ör. TR.'),
            'group_by_country' => $schema->boolean()->description('Ülke kırılımını göster. Ülkesi bilinmeyen satırlarda country null döner.'),
        ];
    }
}
