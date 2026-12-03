<?php

namespace App\Mcp\Servers;

use App\AppVersion;
use App\Mcp\Tools\ComparePeriodsTool;
use App\Mcp\Tools\GetMetricsTool;
use App\Mcp\Tools\GetRevenueTool;
use App\Mcp\Tools\GetReviewsTool;
use App\Mcp\Tools\ListAppsTool;
use App\Mcp\Tools\SyncStatusTool;
use App\Mcp\Tools\TopCountriesTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Mobile Metrics MCP')]
#[Version(AppVersion::CURRENT)]
#[Instructions('Google Play, Apple App Store ve Huawei AppGallery uygulamalarının istatistiklerini ve yorumlarını sorgular. Önce list-apps ile kullanıcının çalışma alanındaki uygulama ve ürünleri bul. Günlük metriklerin güncelliğini sync-status ile kontrol et. Net mağaza geliri için get-revenue kullan; tutarları değerlendirirken rapor dönemini, para birimini ve kapsamı dikkate al. Araçlar salt okunurdur.')]
class StoreMetricsServer extends Server
{
    protected array $tools = [
        ListAppsTool::class,
        GetMetricsTool::class,
        GetRevenueTool::class,
        ComparePeriodsTool::class,
        TopCountriesTool::class,
        GetReviewsTool::class,
        SyncStatusTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
