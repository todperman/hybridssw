<?php

namespace App\Filament\Resources\RaceCouponBatches;

use App\Filament\Resources\RaceCouponBatches\Pages\CreateRaceCouponBatch;
use App\Filament\Resources\RaceCouponBatches\Pages\EditRaceCouponBatch;
use App\Filament\Resources\RaceCouponBatches\Pages\ListRaceCouponBatches;
use App\Filament\Resources\RaceCouponBatches\Pages\ViewRaceCouponBatch;
use App\Filament\Resources\RaceCouponBatches\RelationManagers\CodesRelationManager;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceCoupon;
use App\Models\RaceCouponBatch;
use App\Support\RaceCouponBatchExport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * ชุดโค้ดสำหรับแจก: สร้างทีละหลายโค้ด ใช้ได้โค้ดละหนึ่งใบสมัคร
 * ดาวน์โหลดรายการเป็นไฟล์ Excel พิมพ์บัตรพร้อม QR และจดว่าแจกใบไหนให้ใคร
 */
class RaceCouponBatchResource extends Resource
{
    protected static ?string $model = RaceCouponBatch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|\UnitEnum|null $navigationGroup = 'งานแข่ง';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'ชุดโค้ดแจก';

    protected static ?string $modelLabel = 'ชุดโค้ด';

    protected static ?string $pluralModelLabel = 'ชุดโค้ดแจก';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function form(Schema $schema): Schema
    {
        $locked = fn (string $operation) => $operation !== 'create';

        return $schema->components([
            Section::make('ชุดโค้ด')
                ->columns(['default' => 1, 'md' => 2])
                ->columnSpanFull()
                ->schema([
                    TextInput::make('name')->label('ชื่อชุด')->placeholder('เช่น สิทธิ์สมัครฟรี ผู้สนับสนุน')
                        ->helperText('ผู้สมัครเห็นชื่อนี้คู่กับส่วนลด')
                        ->required()->maxLength(120),
                    Select::make('race_id')->label('งานแข่ง')
                        ->options(fn () => Race::orderByDesc('edition')->get()->mapWithKeys(fn (Race $r) => [$r->id => $r->title()]))
                        ->default(fn () => Race::current()?->id)
                        ->required()->live()->disabled($locked)
                        ->afterStateUpdated(function (callable $set, $state) {
                            $set('category_ids', []);
                            $set('prefix', 'HR'.(Race::find($state)?->edition ?? ''));
                        }),
                    TextInput::make('count')->label('จำนวนโค้ด')
                        ->numeric()->integer()->minValue(1)->maxValue(RaceCouponBatch::MAX_CODES)->default(50)
                        ->helperText('แต่ละโค้ดใช้ได้หนึ่งใบสมัคร ประเภทคู่ใช้โค้ดเดียวทั้งทีม')
                        ->required()->visibleOn('create'),
                    TextInput::make('prefix')->label('ขึ้นต้นโค้ด')
                        ->default(fn () => 'HR'.(Race::current()?->edition ?? ''))
                        ->helperText(fn (Get $get) => 'ตัวอย่างโค้ด: '.RaceCouponBatch::normalizePrefix($get('prefix')).'-7KQ4-M9XP')
                        ->required()->live(onBlur: true)->maxLength(6)
                        ->regex('/^[A-Za-z0-9]{2,6}$/')
                        ->validationMessages(['regex' => 'ใช้ตัวอักษรอังกฤษหรือตัวเลข 2–6 ตัว'])
                        ->disabled($locked),
                ]),

            Section::make('ส่วนลด')
                ->description(fn (string $operation) => $operation === 'create' ? null : 'ส่วนลดเปลี่ยนไม่ได้หลังสร้างชุด ถ้าต้องการส่วนลดอื่นให้สร้างชุดใหม่')
                ->columns(['default' => 1, 'sm' => 3])
                ->columnSpanFull()
                ->schema([
                    Select::make('type')->label('แบบ')
                        ->options([RaceCoupon::TYPE_PERCENT => 'เปอร์เซ็นต์', RaceCoupon::TYPE_FIXED => 'จำนวนเงิน (บาท)'])
                        ->default(RaceCoupon::TYPE_PERCENT)->required()->live()->disabled($locked),
                    TextInput::make('value')->label(fn (Get $get) => $get('type') === RaceCoupon::TYPE_FIXED ? 'ลด (บาท)' : 'ลด (%)')
                        ->numeric()->minValue(0.01)
                        ->maxValue(fn (Get $get) => $get('type') === RaceCoupon::TYPE_FIXED ? 1000000 : 100)
                        ->default(100)->required()->disabled($locked),
                    TextInput::make('max_discount')->label('ลดได้สูงสุด (บาท)')->helperText('เว้นว่าง = ไม่จำกัด')->numeric()->minValue(1)
                        ->visible(fn (Get $get) => $get('type') === RaceCoupon::TYPE_PERCENT)->disabled($locked),
                    Select::make('category_ids')->label('เฉพาะประเภท')
                        ->multiple()
                        ->options(fn (Get $get) => $get('race_id')
                            ? RaceCategory::where('race_id', $get('race_id'))->orderBy('sort_order')->pluck('name', 'id')
                            : [])
                        ->placeholder('ทุกประเภทที่มีค่าสมัคร')
                        ->helperText('เว้นว่าง = ทุกประเภท (ประเภทที่ฟรีอยู่แล้วใช้โค้ดไม่ได้)')
                        ->disabled($locked)
                        ->columnSpanFull(),
                ]),

            Section::make('ช่วงเวลา')
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    DateTimePicker::make('starts_at')->label('เริ่มใช้ได้')->native(false)->seconds(false)->placeholder('ทันที'),
                    DateTimePicker::make('expires_at')->label('หมดอายุ')->native(false)->seconds(false)
                        ->placeholder('ใช้ได้จนปิดรับสมัคร')->after('starts_at'),
                    Textarea::make('note')->label('หมายเหตุ (แอดมินเห็นคนเดียว)')->placeholder('เช่น แจกผู้สนับสนุนและทีมงาน')
                        ->rows(2)->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(['default' => 2, 'md' => 4])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('race.title')->label('งานแข่ง')->state(fn (RaceCouponBatch $r) => $r->race?->title()),
                    TextEntry::make('discount')->label('ส่วนลด')->state(fn (RaceCouponBatch $r) => $r->discountLabel()),
                    TextEntry::make('categories')->label('ใช้ได้กับ')->state(fn (RaceCouponBatch $r) => $r->categoryLabel()),
                    TextEntry::make('until')->label('ใช้ได้ถึง')->state(fn (RaceCouponBatch $r) => RaceCouponBatchExport::validUntil($r)),
                    TextEntry::make('codes')->label('จำนวนโค้ด')->state(fn (RaceCouponBatch $r) => number_format($r->codeCount()).' โค้ด · ขึ้นต้น '.$r->prefix),
                    TextEntry::make('used')->label('ใช้แล้ว')
                        ->state(fn (RaceCouponBatch $r) => number_format($r->usedCount()).' / '.number_format($r->codeCount()))
                        ->helperText('นับใบที่ยืนยันแล้วและใบที่ยังกันที่ไว้ ใบที่หมดเวลาหรือยกเลิกคืนโค้ดให้ใช้ใหม่ได้'),
                    TextEntry::make('created')->label('สร้างโดย')
                        ->state(fn (RaceCouponBatch $r) => trim(($r->createdBy?->displayName() ?? 'ระบบ').' · '.$r->created_at?->format('d/m/Y H:i'))),
                    TextEntry::make('note')->label('หมายเหตุ')->placeholder('-'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('race')->withCount('codes'))
            ->columns([
                TextColumn::make('name')->label('ชุด')->searchable()
                    ->description(fn (RaceCouponBatch $r) => $r->race?->title().' · ขึ้นต้น '.$r->prefix),
                TextColumn::make('value')->label('ส่วนลด')->state(fn (RaceCouponBatch $r) => $r->discountLabel()),
                TextColumn::make('codes_count')->label('โค้ด')->numeric(),
                TextColumn::make('used')->label('ใช้แล้ว')->state(fn (RaceCouponBatch $r) => $r->usedCount().' / '.$r->codeCount()),
                TextColumn::make('expires_at')->label('ใช้ได้ถึง')->state(fn (RaceCouponBatch $r) => RaceCouponBatchExport::validUntil($r)),
                TextColumn::make('created_at')->label('สร้างเมื่อ')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->recordActions([
                ViewAction::make()->label('ดูโค้ด'),
                static::exportAction(),
                static::cardsAction(),
            ]);
    }

    public static function exportAction(): Action
    {
        return Action::make('export')
            ->label('ดาวน์โหลด Excel')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(fn (RaceCouponBatch $record) => RaceCouponBatchExport::download($record));
    }

    public static function cardsAction(): Action
    {
        return Action::make('cards')
            ->label('พิมพ์บัตร')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->url(fn (RaceCouponBatch $record) => route('race-coupon-cards', $record), shouldOpenInNewTab: true);
    }

    public static function getRelations(): array
    {
        return [CodesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRaceCouponBatches::route('/'),
            'create' => CreateRaceCouponBatch::route('/create'),
            'view' => ViewRaceCouponBatch::route('/{record}'),
            'edit' => EditRaceCouponBatch::route('/{record}/edit'),
        ];
    }
}
