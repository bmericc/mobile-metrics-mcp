<?php

namespace App\Filament\App\Resources\StoreApps\Pages;

use App\Enums\Store;
use App\Filament\App\Resources\StoreApps\StoreAppResource;
use App\Stores\Revenue\ImportRevenue;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class EditStoreApp extends EditRecord
{
    protected static string $resource = StoreAppResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importRevenue')
                ->label('Uzlaşma raporu yükle')
                ->visible(fn () => $this->record->store === Store::AppGallery && $this->record->storeAccount->revenue_enabled)
                ->schema([
                    DatePicker::make('period_start')->label('Dönem başlangıcı')->required(),
                    DatePicker::make('period_end')->label('Dönem sonu')->required()->afterOrEqual('period_start'),
                    FileUpload::make('report')->label('CSV dosyası')
                        ->helperText('Bu uygulamanın dönemdeki tüm uzlaşma satırlarını yükleyin. Sütunlar amount, currency ve varsa country. Aynı dönem tekrar yüklenirse önceki tutarların yerini alır.')
                        ->storeFiles(false)->maxSize(5120)->required(),
                ])
                ->action(function (array $data, ImportRevenue $importer): void {
                    $file = $data['report'];
                    if (! $file instanceof TemporaryUploadedFile) {
                        Notification::make()->title('CSV dosyası okunamadı')->danger()->send();

                        return;
                    }

                    try {
                        $importer->huawei($this->record, $data['period_start'], $data['period_end'], $file->get());
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Uzlaşma raporu içe aktarıldı')->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
