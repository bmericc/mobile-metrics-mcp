<?php

namespace App\Filament\App\Resources\Products\Widgets;

use App\Models\Product;
use App\Reports\RevenueReport;
use Filament\Forms\Components\DatePicker;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Validator;

class ProductRevenue extends Widget implements HasSchemas
{
    use InteractsWithSchemas;

    public Product $record;

    public array $period = [];

    protected string $view = 'filament.product-report.revenue';

    protected int|string|array $columnSpan = 'full';

    public function mount(): void
    {
        $month = today()->startOfMonth()->subMonth();
        $this->period = ['from' => $month->toDateString(), 'to' => $month->endOfMonth()->toDateString()];
    }

    public function dates(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('from')->label('Başlangıç')->live()->required(),
            DatePicker::make('to')->label('Bitiş')->live()->required()->afterOrEqual('from'),
        ])->statePath('period')->columns(2);
    }

    protected function getViewData(): array
    {
        $period = Validator::make($this->period, [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        if ($period->fails()) {
            return ['rows' => [], 'coverage' => [], 'totals' => []];
        }

        return app(RevenueReport::class)->forApps(
            $this->record->storeApps()->getQuery()->visibleTo(auth()->user()),
            $this->period['from'],
            $this->period['to'],
        );
    }
}
