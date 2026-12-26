<?php

namespace App\Filament\Resources\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Filament\Resources\Races\Pages\CreateRace;
use App\Filament\Resources\Races\Pages\EditRace;
use App\Filament\Resources\Races\Pages\ListRaces;
use App\Filament\Resources\Races\RelationManagers\CategoriesRelationManager;
use App\Filament\Resources\Races\RelationManagers\ReadersRelationManager;
use App\Filament\Resources\Races\RelationManagers\TimingTokensRelationManager;
use App\Filament\Resources\Races\Schemas\RaceForm;
use App\Models\Race;
use App\Models\RacePayment;
use App\Services\Races\RaceEditions;
use App\Support\ThaiDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/**
 * งานแข่ง (Srisawan Hybrid Race ครั้งที่ 1, 2, …) ตั้งค่าทั้งหมดของงานอยู่ที่นี่
 * เป็นข้อมูลระดับองค์กร ไม่ผูกสาขา จึงให้ผู้ดูแลระบบจัดการเท่านั้น
 */
class RaceResource extends Resource
{
    protected static ?string $model = Race::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|\UnitEnum|null $navigationGroup = 'งานแข่ง';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'งานแข่ง';

    protected static ?string $modelLabel = 'งานแข่ง';

    protected static ?string $pluralModelLabel = 'งานแข่ง';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function form(Schema $schema): Schema
    {
        return RaceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('edition', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->withCount([
                'categories as capacity_total' => fn ($q) => $q->selectRaw('coalesce(sum(capacity), 0)'),
                'entries as confirmed_count' => fn ($q) => $q->where('status', RaceEntryStatus::Confirmed->value),
                'entries as pending_count' => fn ($q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now()),
            ]))
            ->columns([
                TextColumn::make('edition')->label('ครั้งที่')->sortable()->alignCenter()->weight('bold'),
                TextColumn::make('name')->label('งาน')
                    ->description(fn (Race $r) => $r->event_starts_at ? ThaiDate::long($r->event_starts_at).($r->venue_name ? ' · '.$r->venue_name : '') : 'ยังไม่กำหนดวัน'),
                TextColumn::make('status')->label('สถานะ')->badge()
                    ->description(fn (Race $r) => $r->stateLabel()),
                TextColumn::make('confirmed_count')->label('ยืนยันแล้ว')
                    ->formatStateUsing(fn ($state, Race $r) => $state.' / '.($r->capacity ?? $r->capacity_total))
                    ->description(fn (Race $r) => $r->pending_count ? 'รอชำระ '.$r->pending_count : null),
                TextColumn::make('revenue')->label('รายรับสุทธิ')
                    ->state(fn (Race $r) => static::revenue($r))
                    ->money('THB'),
            ])
            ->recordActions([
                Action::make('open')->label('ดูหน้าเว็บ')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')
                    ->url(fn (Race $r) => $r->url(), shouldOpenInNewTab: true),
                Action::make('monitor')->label('แดชบอร์ด')->icon('heroicon-o-presentation-chart-line')->color('gray')
                    ->url(fn (Race $r) => route('race.monitor', $r->slug), shouldOpenInNewTab: true),
                Action::make('cards')->label('ลงทะเบียนการ์ด')->icon('heroicon-o-identification')->color('gray')
                    ->url(fn (Race $r) => route('race.cards', $r->slug), shouldOpenInNewTab: true),
                EditAction::make(),
                static::nextEditionAction(),
            ]);
    }

    /** ยอดชำระสำเร็จหักยอดที่คืนแล้ว */
    public static function revenue(Race $race): float
    {
        $q = RacePayment::query()
            ->where('status', PaymentStatus::Succeeded->value)
            ->whereHas('entry', fn ($e) => $e->where('race_id', $race->id));

        return (float) $q->sum('amount') - (float) $q->sum('refunded_amount');
    }

    public static function nextEditionAction(): Action
    {
        return Action::make('nextEdition')
            ->label('สร้างครั้งถัดไป')
            ->icon('heroicon-o-document-duplicate')
            ->color('primary')
            ->modalHeading(fn () => 'สร้างงานครั้งที่ '.RaceEditions::nextEditionNumber())
            ->modalDescription('คัดลอกประเภท ราคา ขั้นราคา น้ำหนัก กติกา และหน้าโปรโมตจากงานนี้ เลื่อนวันของขั้นราคาตามวันแข่งใหม่ · งานใหม่เริ่มเป็นร่าง ยังไม่เปิดรับสมัครจนกว่าจะตั้งวันรับสมัครและประกาศ')
            ->schema([
                DateTimePicker::make('event_starts_at')->label('วันแข่งครั้งใหม่')->native(false)->seconds(false)->required()->minDate(now()),
                TextInput::make('slug')->label('ลิงก์')->prefix(url('/race').'/')
                    ->default(fn () => 'hybrid-race-'.RaceEditions::nextEditionNumber())
                    ->required()->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                    ->unique(table: 'races', column: 'slug'),
            ])
            ->modalSubmitActionLabel('สร้างร่าง')
            ->action(function (Race $record, array $data) {
                $race = app(RaceEditions::class)->next($record, Carbon::parse($data['event_starts_at']), $data['slug'], auth()->user());
                Notification::make()->title('สร้าง '.$race->title().' แล้ว')->body('ตั้งวันรับสมัคร ตรวจราคาและรูป แล้วเปลี่ยนสถานะเป็นประกาศ')->success()->send();

                return redirect(static::getUrl('edit', ['record' => $race]));
            });
    }

    public static function getRelations(): array
    {
        return [CategoriesRelationManager::class, TimingTokensRelationManager::class, ReadersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRaces::route('/'),
            'create' => CreateRace::route('/create'),
            'edit' => EditRace::route('/{record}/edit'),
        ];
    }
}
