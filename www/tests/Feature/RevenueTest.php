<?php

namespace Tests\Feature;

use App\Enums\Store;
use App\Filament\App\Resources\Products\Widgets\ProductRevenue;
use App\Filament\App\Resources\StoreApps\Pages\EditStoreApp;
use App\Jobs\SyncStoreRevenue;
use App\Mcp\Servers\StoreMetricsServer;
use App\Mcp\Tools\GetRevenueTool;
use App\Models\RevenueAmount;
use App\Models\StoreApp;
use App\Models\User;
use App\Models\Workspace;
use App\Reports\RevenueReport;
use App\Stores\Revenue\ImportRevenue;
use App\Stores\Revenue\StoreRevenueReports;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class RevenueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_google_replaces_earnings_for_a_month_and_includes_corrections_once(): void
    {
        [, $app] = $this->createApp(Store::GooglePlay, 'com.example.app', [
            'auth' => 'oauth', 'refresh_token' => 'token', 'reports_bucket' => 'pubsite_prod_rev_1',
        ]);
        $prefix = 'https://storage.googleapis.com/storage/v1/b/pubsite_prod_rev_1/o';
        $objects = ['earnings/earnings_202611.zip', 'earnings/earnings_202611_adjustment.zip'];
        $header = "Transaction Type,Package ID,Buyer Country,Merchant Currency,Amount (Merchant Currency)\n";
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test', 'expires_in' => 3600]),
            $prefix.'?*' => Http::response(['items' => array_map(fn ($name) => ['name' => $name, 'generation' => 1], $objects)]),
            $prefix.'/'.rawurlencode($objects[0]).'?*' => Http::response($this->zip($header
                ."Charge,com.example.app,TR,USD,100.00\nGoogle fee,com.example.app,TR,USD,-15\n"
                ."Tax,com.example.app,TR,USD,-10\nCharge refund,com.example.app,TR,USD,-5\n"
                ."Charge,com.example.app,DE,EUR,20\nCharge,com.other.app,TR,USD,999\n")),
            $prefix.'/'.rawurlencode($objects[1]).'?*' => Http::response($this->zip($header."Adjustment,com.example.app,TR,USD,2.50\n")),
        ]);

        $job = new SyncStoreRevenue($app->storeAccount, '2026-11');
        $job->handle(app(StoreRevenueReports::class));
        $job->handle(app(StoreRevenueReports::class));

        $report = app(RevenueReport::class)->forApps(StoreApp::whereKey($app->id), '2026-11-01', '2026-11-30', byCountry: true);
        $this->assertSame(['EUR' => '20.000000', 'USD' => '72.500000'], array_column($report['rows'], 'amount', 'currency'));
        $this->assertSame(['DE', 'TR'], array_column($report['rows'], 'country'));
        $this->assertDatabaseCount('raw_reports', 2);
        $this->assertDatabaseCount('revenue_amounts', 3);
    }

    public function test_apple_uses_signed_proceeds_and_fiscal_period_from_the_report(): void
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        [, $app] = $this->createApp(Store::AppStore, '123', [
            'issuer_id' => '69a6de7e-1111-2222-3333-444455556666',
            'key_id' => 'ABC123XYZ9', 'private_key' => $pem, 'vendor_number' => '100123',
        ]);
        $content = "Start Date\tEnd Date\tApple Identifier\tCountry of Sale\tExtended Partner Share\tPartner Share Currency\n"
            ."10/25/2026\t11/28/2026\t123\tTR\t20.50\tTRY\n10/25/2026\t11/28/2026\t123\tTR\t-1.25\tTRY\n";
        Http::fake(['https://api.appstoreconnect.apple.com/v1/financeReports*' => Http::response(gzencode($content))]);

        (new SyncStoreRevenue($app->storeAccount, '2026-11'))->handle(app(StoreRevenueReports::class));

        Http::assertSent(fn (Request $request) => $request['filter[regionCode]'] === 'Z1'
            && $request['filter[reportType]'] === 'FINANCE_DETAIL'
            && $request['filter[reportDate]'] === '2026-11');
        $report = app(RevenueReport::class)->forApps(StoreApp::whereKey($app->id), '2026-11-01', '2026-11-30');
        $this->assertSame('19.250000', $report['rows'][0]['amount']);
        $this->assertSame('2026-10-25', $report['rows'][0]['period_start']);
        $this->assertSame('2026-11-28', $report['rows'][0]['period_end']);
        $this->assertSame('partial', $report['coverage'][0]['status']);
        $this->assertSame([], $report['totals']);
    }

    public function test_huawei_upload_replaces_only_the_selected_apps_period_and_preserves_recorded_zero(): void
    {
        $this->travelTo('2026-12-03');
        [$user, $app] = $this->createApp(Store::AppGallery, 'huawei-123');
        $product = $app->workspace->products()->create(['name' => 'Example']);
        $app->update(['product_id' => $product->id]);
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($app->workspace);

        $this->uploadHuawei($app, "amount,currency\n10.25,EUR\n");
        $this->uploadHuawei($app, "amount,currency\n0,EUR\n");

        $this->assertDatabaseCount('revenue_amounts', 1);
        $this->assertSame('0.000000', RevenueAmount::query()->sole()->amount);

        Livewire::withoutLazyLoading()->test(ProductRevenue::class, ['record' => $product])
            ->assertSee('Net mağaza geliri')
            ->assertSee('0 EUR')
            ->assertSee('Dönem toplamı');
    }

    public function test_mcp_returns_scoped_revenue_and_requires_full_selection_for_totals(): void
    {
        [$user, $huawei] = $this->createApp(Store::AppGallery, 'huawei-1');
        [, $unrelated] = $this->createApp(Store::AppGallery, 'huawei-2');
        [, $pending] = $this->createApp(Store::AppStore, 'pending', workspace: $huawei->workspace);

        app(ImportRevenue::class)->huawei($huawei, '2026-11-01', '2026-11-30', "amount,currency,country\n0,USD,TR\n");
        app(ImportRevenue::class)->huawei($unrelated, '2026-11-01', '2026-11-30', "amount,currency\n999,USD\n");

        StoreMetricsServer::actingAs($user)->tool(GetRevenueTool::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('metric', 'revenue')
                ->has('rows', 1)->where('rows.0.store_app_id', $huawei->id)->where('rows.0.amount', '0.000000')
                ->has('coverage', 2)->where('coverage.1.store_app_id', $pending->id)->where('coverage.1.status', 'pending')
                ->has('totals', 0));

        StoreMetricsServer::actingAs($user)->tool(GetRevenueTool::class, [
            'from' => '2026-11-01', 'to' => '2026-11-30', 'store_app_ids' => [$huawei->id],
        ])->assertOk()->assertStructuredContent(fn ($json) => $json
            ->where('totals.0.currency', 'USD')->where('totals.0.amount', '0.000000')->etc());
    }

    public function test_huawei_rejects_overlapping_periods_and_keeps_the_existing_amounts(): void
    {
        [, $app] = $this->createApp(Store::AppGallery, 'huawei-1');
        $importer = app(ImportRevenue::class);
        $csv = "amount,currency\n50,EUR\n";
        $importer->huawei($app, '2026-11-01', '2026-11-30', $csv);

        try {
            $importer->huawei($app, '2026-11-02', '2026-12-01', $csv);
            $this->fail('The overlapping period must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('çakışan', $exception->getMessage());
        }

        $this->assertSame('50.000000', RevenueAmount::query()->sole()->amount);
    }

    private function uploadHuawei(StoreApp $app, string $csv): void
    {
        Livewire::test(EditStoreApp::class, ['record' => $app->getRouteKey()])
            ->callAction('importRevenue', data: [
                'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
                'report' => UploadedFile::fake()->createWithContent('settlement.csv', $csv),
            ])->assertHasNoActionErrors();
    }

    private function createApp(Store $store, string $id, array $credentials = [], ?Workspace $workspace = null): array
    {
        if ($workspace === null) {
            $user = User::factory()->create();
            $workspace = Workspace::create(['name' => 'Example', 'owner_id' => $user->id]);
            $workspace->users()->attach($user, ['role' => 'owner']);
        }

        $account = $workspace->storeAccounts()->create([
            'store' => $store, 'label' => $store->label(), 'status' => 'active',
            'credentials' => $credentials, 'revenue_enabled' => true,
        ]);

        return [$workspace->owner, $account->storeApps()->create([
            'workspace_id' => $workspace->id, 'store' => $store, 'external_id' => $id, 'name' => $id,
        ])];
    }

    private function zip(string $csv): string
    {
        $file = tempnam(sys_get_temp_dir(), 'earnings-');
        try {
            $zip = new ZipArchive;
            $zip->open($file, ZipArchive::OVERWRITE);
            $zip->addFromString('earnings.csv', $csv);
            $zip->close();

            return file_get_contents($file);
        } finally {
            unlink($file);
        }
    }
}
