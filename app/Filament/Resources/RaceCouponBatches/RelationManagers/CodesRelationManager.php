<?php

namespace App\Filament\Resources\RaceCouponBatches\RelationManagers;

use App\Filament\Resources\RaceEntries\RaceEntryResource;
use App\Models\RaceCoupon;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** โค้ดทุกตัวในชุด: จดชื่อผู้รับ ดูว่าใช้กับใบสมัครไหน และปิดใช้ทีละโค้ด */
class CodesRelationManager extends RelationManager
{
    protected static string $relationship = 'codes';

    protected static ?string $title = 'โค้ดในชุด';

    protected static ?string $modelLabel = 'โค้ด';

    protected $listeners = ['refreshCodes' => '$refresh'];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('code')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['holdingEntries.user', 'holdingEntries.category']))
            ->defaultSort('serial')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('serial')->label('#')->sortable()->width('1%'),
                TextColumn::make('code')->label('โค้ด')->fontFamily('mono')->weight('semibold')
                    ->copyable()->copyMessage('คัดลอกโค้ดแล้ว')->searchable(),
                TextInputColumn::make('recipient')->label('ผู้รับ')->placeholder('จดว่าแจกให้ใคร')
                    ->rules(['nullable', 'string', 'max:120'])->searchable(),
                TextColumn::make('use_state')->label('สถานะ')->badge()
                    ->state(fn (RaceCoupon $r) => $r->useState()['label'])
                    ->color(fn (RaceCoupon $r) => $r->useState()['color'])
                    ->description(fn (RaceCoupon $r) => ($e = $r->useState()['entry'])
                        ? $e->reference.' · '.$e->category?->name.' · '.$e->user?->displayName()
                        : null)
                    ->url(fn (RaceCoupon $r) => ($e = $r->useState()['entry']) ? RaceEntryResource::getUrl('view', ['record' => $e]) : null),
                ToggleColumn::make('is_active')->label('เปิดใช้'),
            ])
            ->filters([
                SelectFilter::make('used')->label('สถานะ')
                    ->options(['unused' => 'ยังไม่ใช้', 'used' => 'ใช้แล้วหรือกันที่ไว้'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'unused' => $query->whereDoesntHave('holdingEntries'),
                        'used' => $query->whereHas('holdingEntries'),
                        default => $query,
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('deactivate')->label('ปิดใช้')->icon('heroicon-o-no-symbol')->color('danger')
                        ->requiresConfirmation()
                        ->action(fn (Collection $records) => RaceCoupon::whereKey($records->modelKeys())->update(['is_active' => false]))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('activate')->label('เปิดใช้')->icon('heroicon-o-check')
                        ->action(fn (Collection $records) => RaceCoupon::whereKey($records->modelKeys())->update(['is_active' => true]))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }
}
