<?php

namespace App\Filament\Resources\Races\RelationManagers;

use App\Enums\RaceGenderRule;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Support\RaceDefaults;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

/**
 * ประเภทการแข่งของงานนี้ (เดี่ยว/คู่ × เพศ) พร้อมราคา ขั้นราคา จำนวนรับ และน้ำหนักต่อสถานี
 * ราคาเป็นราคาต่อใบสมัคร ประเภทคู่จึงเป็นราคาต่อทีม
 */
class CategoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'categories';

    protected static ?string $title = 'ประเภท ราคา และน้ำหนัก';

    protected static ?string $modelLabel = 'ประเภท';

    protected static ?string $pluralModelLabel = 'ประเภท';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        /** @var Race $race */
        $race = $this->getOwnerRecord();

        return $schema->components([
            Section::make('ประเภท')
                ->columns(['default' => 1, 'md' => 3])
                ->columnSpanFull()
                ->schema([
                    TextInput::make('name')->label('ชื่อประเภท')->required()->maxLength(60)->placeholder('เช่น คู่ ผสม'),
                    Select::make('team_size')->label('รูปแบบ')
                        ->options([1 => 'เดี่ยว (1 คน)', 2 => 'คู่ (2 คน)'])
                        ->default(1)
                        ->required()
                        ->live()
                        ->disabled(fn (?RaceCategory $record) => $record && $record->entries()->exists())
                        ->helperText(fn (?RaceCategory $record) => $record && $record->entries()->exists() ? 'มีใบสมัครแล้ว เปลี่ยนรูปแบบไม่ได้' : null),
                    Select::make('gender_rule')->label('เพศ')
                        ->options(fn (Get $get) => collect(RaceGenderRule::cases())
                            ->reject(fn (RaceGenderRule $r) => $r === RaceGenderRule::Mixed && (int) $get('team_size') < 2)
                            ->mapWithKeys(fn (RaceGenderRule $r) => [$r->value => $r->label()]))
                        ->default(RaceGenderRule::Male->value)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set, Get $get) {
                            if ($state && ($rule = RaceGenderRule::tryFrom($state))) {
                                $youth = filled($get('max_age')) && (int) $get('max_age') < 18;
                                $set('weights', $youth ? RaceDefaults::youthWeights() : RaceDefaults::weights($rule));
                            }
                        })
                        ->helperText('เปลี่ยนเพศแล้วน้ำหนักด้านล่างจะกลับเป็นค่าตั้งต้นของเพศนั้น'),
                    TextInput::make('min_age')->label('อายุต่ำสุด')->numeric()->minValue(5)->maxValue(99)->suffix('ปี')
                        ->placeholder((string) $race->min_age)
                        ->helperText('ว่าง = ใช้อายุขั้นต่ำของงาน ('.$race->min_age.' ปี) นับ ณ วันแข่ง'),
                    TextInput::make('max_age')->label('อายุสูงสุด')->numeric()->minValue(5)->maxValue(99)->suffix('ปี')
                        ->placeholder('ไม่จำกัด')
                        ->gte('min_age')
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get) => filled($get('max_age')) && (int) $get('max_age') < 18
                            ? 'ประเภทเด็ก: ผู้ปกครองเป็นผู้สมัคร ยอมรับกติกาแทน และไม่บังคับอีเมล/เบอร์ของเด็ก'
                            : 'ตั้งต่ำกว่า 18 ปี = ประเภทเด็ก ผู้ปกครองสมัครแทน'),
                    Toggle::make('age_grouped')->label('จัดอันดับแยกกลุ่มอายุ')->default(true)->inline(false)
                        ->helperText(fn () => $race->ageGroupList()
                            ? 'กลุ่มอายุของงาน: '.collect($race->ageGroupList())->pluck('label')->implode(' · ').' ปี (ตั้งในแท็บข้อมูลงาน) ประเภทเด็กมักปิดไว้'
                            : 'งานนี้ยังไม่ได้ตั้งกลุ่มอายุ (ตั้งในแท็บข้อมูลงาน)'),
                    Toggle::make('awards_prizes')->label('ชิงเงินรางวัล overall')->default(true)->inline(false)
                        ->helperText(fn () => $race->prizeList()
                            ? 'เงินรางวัลของงาน: '.collect($race->prizeList())->map(fn ($amount, $place) => 'อันดับ '.$place.' ฿'.number_format($amount))->implode(' · ').' (ตั้งในแท็บข้อมูลงาน)'
                            : 'งานนี้ยังไม่ได้ตั้งเงินรางวัล (ตั้งในแท็บข้อมูลงาน)'),
                    Textarea::make('description')->label('คำอธิบายสั้น')->rows(2)->maxLength(200)->columnSpanFull(),
                    TextInput::make('capacity')->label('รับสูงสุดของประเภทนี้')->numeric()->minValue(0)->placeholder('ไม่จำกัดแยก')
                        ->helperText(fn () => $race->capacity ? 'เว้นว่าง = ใช้ยอดรวมของงาน ('.number_format($race->capacity).' ที่)' : 'เว้นว่าง = ไม่จำกัด')
                        ->suffix(fn (Get $get) => (int) $get('team_size') > 1 ? 'ทีม' : 'คน'),
                    TextInput::make('sort_order')->label('ลำดับ')->numeric()->default(fn () => (int) $race->categories()->max('sort_order') + 1),
                    Toggle::make('is_active')->label('เปิดรับสมัคร')->default(true)->inline(false),
                ]),

            Section::make('ราคา')
                ->description('ใช้ขั้นราคาแรกที่ยังไม่หมดเวลาและยังไม่ครบโควตา ถ้าไม่เหลือขั้นไหนใช้ราคาปกติ · 0 = ฟรี · ยอดที่ต้องชำระขั้นต่ำ 20 บาท')
                ->columnSpanFull()
                ->schema([
                    TextInput::make('price')->label(fn (Get $get) => 'ราคาปกติ '.((int) $get('team_size') > 1 ? '(ต่อทีม)' : '(ต่อคน)'))
                        ->numeric()->minValue(0)->prefix('฿')->required()
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get) => (int) $get('team_size') > 1 && is_numeric($get('price'))
                            ? 'ใส่ยอดรวมทั้งทีม หน้าเว็บแสดงเป็น "฿'.number_format((float) $get('price') / (int) $get('team_size')).' ต่อคน" ทีม '.(int) $get('team_size').' คน ชำระรวม ฿'.number_format((float) $get('price'))
                            : null)
                        ->rule(fn () => fn ($attr, $value, $fail) => (float) $value > 0 && (float) $value < 20 ? $fail('ราคาต้องเป็น 0 หรือตั้งแต่ 20 บาท') : null),
                    TextInput::make('list_price')->label(fn (Get $get) => 'ราคาเต็มที่แสดงขีดฆ่า '.((int) $get('team_size') > 1 ? '(ต่อทีม)' : '(ต่อคน)'))
                        ->numeric()->minValue(0)->prefix('฿')->placeholder('ไม่แสดง')
                        ->helperText('ไม่บังคับ เช่น เด็กฟรี: ราคาปกติ 0 ราคาเต็ม 590 (คู่ 980) หน้าเว็บแสดง "ฟรี" คู่กับ ฿590 ต่อคนขีดฆ่า'),
                    Repeater::make('price_tiers')->label('ขั้นราคา (เช่น Early Bird)')
                        ->columns(['default' => 1, 'md' => 4])
                        ->schema([
                            TextInput::make('label')->label('ชื่อขั้น')->required()->maxLength(40)->placeholder('Early Bird'),
                            TextInput::make('price')->label('ราคา')->numeric()->minValue(0)->prefix('฿')->required(),
                            DateTimePicker::make('until')->label('ใช้ได้ถึง')->native(false)->seconds(false)->placeholder('ไม่กำหนด'),
                            TextInput::make('quota')->label('โควตา')->numeric()->minValue(1)->placeholder('ไม่จำกัด')
                                ->suffix(fn (Get $get) => (int) $get('../../team_size') > 1 ? 'ทีม' : 'คน'),
                        ])
                        ->defaultItems(0)
                        ->reorderableWithButtons()
                        ->addActionLabel('เพิ่มขั้นราคา'),
                ]),

            Section::make('น้ำหนักต่อสถานี')
                ->description('แสดงในตารางน้ำหนักบนหน้างาน เว้นว่างหรือใส่ - ถ้าสถานีนั้นไม่มีน้ำหนัก')
                ->columns(['default' => 1, 'md' => 4])
                ->columnSpanFull()
                ->collapsible()
                ->schema(collect($race->stationList())->map(fn (array $s) => TextInput::make('weights.'.$s['key'])
                    ->label($s['name'])
                    ->maxLength(60)
                    ->default(RaceDefaults::weights(RaceGenderRule::Male)[$s['key']] ?? null))->all()),
        ]);
    }

    public function table(Table $table): Table
    {
        /** @var Race $race */
        $race = $this->getOwnerRecord();

        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('ประเภท')->weight('bold')->description(fn (RaceCategory $r) => $r->formatLabel().' · '.$r->gender_rule->label().' · '.$r->ageLabel()),
                TextColumn::make('price')->label('ราคาตอนนี้')
                    // ส่งเป็นข้อความ ถ้าส่ง array ตาราง Filament จะจัดรูปทีละค่าในนั้น (ค่าแรกเป็น null เมื่อไม่มีช่วงราคาพิเศษ แล้วหน้าแก้งานแข่งล้ม)
                    ->state(fn (RaceCategory $r) => (($p = $r->currentPrice())['price'] > 0 ? '฿'.number_format($p['price']) : 'ฟรี')
                        .($p['was'] ? ' (เต็ม ฿'.number_format($p['was']).')' : ''))
                    ->description(fn (RaceCategory $r) => ($p = $r->currentPrice())['label']
                        ? $p['label'].' · ปกติ ฿'.number_format($p['regular']).($p['left'] !== null ? ' · เหลือ '.$p['left'] : '')
                        : ($r->isTeam() ? 'ต่อทีม '.$r->team_size.' คน · คนละ ฿'.number_format($r->perPerson($r->currentPrice()['price'])) : 'ต่อคน')),
                TextColumn::make('taken')->label('สมัครแล้ว')
                    ->state(fn (RaceCategory $r) => $r->takenCount().' / '.($r->capacity ?? 'รวม '.($race->capacity ?? '∞')))
                    ->description(fn (RaceCategory $r) => 'ยืนยันแล้ว '.$r->entries()->where('status', 'confirmed')->count())
                    ->color(fn (RaceCategory $r) => $r->isFull() ? 'danger' : null),
                ToggleColumn::make('is_active')->label('เปิดรับ'),
            ])
            ->headerActions([
                CreateAction::make()->label('เพิ่มประเภท')->modalWidth('5xl'),
            ])
            ->recordActions([
                EditAction::make()->modalWidth('5xl'),
                DeleteAction::make()
                    ->before(function (RaceCategory $record, DeleteAction $action) {
                        if ($record->entries()->exists()) {
                            Notification::make()->title('ลบไม่ได้')->body('ประเภทนี้มีใบสมัครแล้ว ปิดรับสมัครแทน')->danger()->send();
                            $action->cancel();
                        }
                    }),
            ]);
    }
}
