<?php

namespace App\Filament\Resources\RaceCoupons;

use App\Filament\Resources\RaceCoupons\Pages\CreateRaceCoupon;
use App\Filament\Resources\RaceCoupons\Pages\EditRaceCoupon;
use App\Filament\Resources\RaceCoupons\Pages\ListRaceCoupons;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceCoupon;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * โค้ดส่วนลดค่าสมัครแข่ง แยกจากคูปองจองยิม (ใช้ข้ามกันไม่ได้)
 * นับครั้งที่ใช้จากใบสมัครที่ยังถือที่อยู่ ใบที่หมดเวลาหรือยกเลิกคืนสิทธิ์เอง
 */
class RaceCouponResource extends Resource
{
    protected static ?string $model = RaceCoupon::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|\UnitEnum|null $navigationGroup = 'งานแข่ง';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'โค้ดส่วนลดงานแข่ง';

    protected static ?string $modelLabel = 'โค้ดส่วนลด';

    protected static ?string $pluralModelLabel = 'โค้ดส่วนลดงานแข่ง';

    protected static ?string $recordTitleAttribute = 'code';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('โค้ด')
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label('โค้ด')->placeholder('เช่น RACE1EARLY')
                        ->helperText('ตัวพิมพ์ใหญ่ ไม่มีช่องว่าง ผู้สมัครพิมพ์เล็กหรือใหญ่ก็ใช้ได้')
                        ->required()->maxLength(40)
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            if (! preg_match('/^[A-Z0-9_-]+$/', RaceCoupon::normalize($value))) {
                                $fail('โค้ดใช้ได้เฉพาะตัวอักษรอังกฤษ ตัวเลข ขีดกลาง และขีดล่าง');
                            }
                        })
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule, $state) => $rule->where('code', RaceCoupon::normalize($state)))
                        ->dehydrateStateUsing(fn ($state) => RaceCoupon::normalize($state))
                        ->suffixAction(Action::make('random')
                            ->icon('heroicon-o-arrow-path')
                            ->tooltip('สุ่มโค้ด')
                            ->action(fn (callable $set) => $set('code', 'HR'.strtoupper(Str::random(6))))),
                    TextInput::make('name')->label('ชื่อแคมเปญ')->placeholder('เช่น ส่วนลดสมาชิกยิม')->required()->maxLength(120),
                    Textarea::make('note')->label('หมายเหตุ (แอดมินเห็นคนเดียว)')->rows(2)->columnSpanFull(),
                ]),

            Section::make('ส่วนลด')
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    Select::make('type')->label('แบบ')
                        ->options([RaceCoupon::TYPE_PERCENT => 'เปอร์เซ็นต์', RaceCoupon::TYPE_FIXED => 'จำนวนเงิน (บาท)'])
                        ->default(RaceCoupon::TYPE_PERCENT)->required()->live(),
                    TextInput::make('value')->label(fn (Get $get) => $get('type') === RaceCoupon::TYPE_FIXED ? 'ลด (บาท)' : 'ลด (%)')
                        ->numeric()->minValue(0.01)
                        ->maxValue(fn (Get $get) => $get('type') === RaceCoupon::TYPE_FIXED ? 1000000 : 100)
                        ->required(),
                    TextInput::make('max_discount')->label('ลดได้สูงสุด (บาท)')->helperText('เว้นว่าง = ไม่จำกัด')->numeric()->minValue(1)
                        ->visible(fn (Get $get) => $get('type') === RaceCoupon::TYPE_PERCENT),
                    Select::make('race_id')->label('ใช้กับงาน')
                        ->options(fn () => Race::orderByDesc('edition')->get()->mapWithKeys(fn (Race $r) => [$r->id => $r->title()]))
                        ->placeholder('ทุกงาน')
                        ->live()
                        ->afterStateUpdated(fn (callable $set) => $set('category_ids', [])),
                    Select::make('category_ids')->label('เฉพาะประเภท')
                        ->multiple()
                        ->options(fn (Get $get) => $get('race_id')
                            ? RaceCategory::where('race_id', $get('race_id'))->orderBy('sort_order')->pluck('name', 'id')
                            : [])
                        ->placeholder('ทุกประเภท')
                        ->helperText('เลือกงานก่อน เว้นว่าง = ทุกประเภท')
                        ->visible(fn (Get $get) => filled($get('race_id')))
                        ->columnSpan(['sm' => 2]),
                ]),

            Section::make('ช่วงเวลาและจำนวนครั้ง')
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    DateTimePicker::make('starts_at')->label('เริ่มใช้ได้')->native(false)->seconds(false)->placeholder('ทันที'),
                    DateTimePicker::make('expires_at')->label('หมดอายุ')->native(false)->seconds(false)->placeholder('ไม่หมดอายุ')->after('starts_at'),
                    TextInput::make('max_uses')->label('ใช้ได้ทั้งหมด (ใบสมัคร)')->helperText('เว้นว่าง = ไม่จำกัด')->numeric()->minValue(1),
                    Toggle::make('is_active')->label('เปิดใช้')->default(true)->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['race', 'batch', 'holdingEntries']))
            ->columns([
                TextColumn::make('code')->label('โค้ด')->badge()->color('gray')->copyable()->copyMessage('คัดลอกโค้ดแล้ว')->searchable(),
                TextColumn::make('name')->label('แคมเปญ')->searchable()
                    ->description(fn (RaceCoupon $r) => ($r->race ? $r->race->title() : 'ทุกงาน').(filled($r->category_ids) ? ' · '.count($r->category_ids).' ประเภท' : '')
                        .($r->batch ? ' · ใบที่ '.$r->serial.($r->recipient ? ' · ให้ '.$r->recipient : '') : '')),
                TextColumn::make('value')->label('ส่วนลด')->formatStateUsing(fn (RaceCoupon $r) => $r->discountLabel()),
                TextColumn::make('uses')->label('ใช้แล้ว')->state(fn (RaceCoupon $r) => $r->usedCount().($r->max_uses ? ' / '.$r->max_uses : '')),
                TextColumn::make('expires_at')->label('หมดอายุ')->dateTime('d/m/Y H:i')->placeholder('ไม่หมดอายุ')->sortable()
                    ->color(fn (RaceCoupon $r) => $r->expires_at?->isPast() ? 'danger' : null),
                IconColumn::make('is_active')->label('เปิดใช้')->boolean(),
            ])
            ->filters([TernaryFilter::make('is_active')->label('เปิดใช้')])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRaceCoupons::route('/'),
            'create' => CreateRaceCoupon::route('/create'),
            'edit' => EditRaceCoupon::route('/{record}/edit'),
        ];
    }
}
