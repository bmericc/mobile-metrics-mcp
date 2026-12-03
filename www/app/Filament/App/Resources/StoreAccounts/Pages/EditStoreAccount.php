<?php

namespace App\Filament\App\Resources\StoreAccounts\Pages;

use App\Actions\VerifyStoreAccount;
use App\Enums\Store;
use App\Filament\App\Resources\StoreAccounts\StoreAccountResource;
use App\Jobs\SyncStoreRevenue;
use App\Stores\GooglePlay\GoogleClient;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditStoreAccount extends EditRecord
{
    protected static string $resource = StoreAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncRevenue')
                ->label('Geliri eşitle')
                ->visible(fn () => $this->record->revenue_enabled && $this->record->store !== Store::AppGallery)
                ->schema([
                    TextInput::make('month')->label('Rapor ayı (YYYY-AA)')
                        ->default(today()->startOfMonth()->subMonth()->format('Y-m'))
                        ->rule('date_format:Y-m')->required(),
                ])
                ->action(function (array $data): void {
                    SyncStoreRevenue::dispatch($this->record, $data['month']);
                    Notification::make()->title('Gelir eşitlemesi kuyruğa alındı')->success()->send();
                }),
            DeleteAction::make(),
        ];
    }

    /**
     * Gizli olmayan alanlar forma geri basılır; anahtarlar basılmaz.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['credentials'] = array_intersect_key(
            $this->record->credentials ?? [],
            array_flip(['reports_bucket', 'issuer_id', 'key_id', 'vendor_number', 'client_id', 'package_names', 'review_site', 'review_countries']),
        );

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['credentials'] = [
            ...$this->record->credentials,
            ...array_filter($data['credentials'] ?? [], fn ($value) => filled($value)),
            // Bucket bilinçli olarak boşaltılabilmeli (opsiyonel alan).
            'reports_bucket' => GoogleClient::bucketName($data['credentials']['reports_bucket'] ?? null),
        ];

        return $data;
    }

    protected function afterSave(): void
    {
        app(VerifyStoreAccount::class)($this->record);
    }
}
