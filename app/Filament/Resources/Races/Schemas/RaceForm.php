<?php

namespace App\Filament\Resources\Races\Schemas;

use App\Enums\RaceStatus;
use App\Models\Race;
use App\Support\RaceDefaults;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * ฟอร์มงานแข่งหนึ่งครั้ง แบ่งเป็นแท็บตามงานที่ทำจริง: ข้อมูลงาน · หน้าโปรโมต · สถานี · กติกาและเอกสาร
 * ประเภทการแข่ง ราคา และน้ำหนักอยู่ในตาราง "ประเภท" ใต้ฟอร์ม (CategoriesRelationManager)
 * รูปทั้งหมดเก็บใน disk public โฟลเดอร์ races/ เพราะหน้าโปรโมตเป็นหน้าสาธารณะ
 */
class RaceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('race')
                ->columnSpanFull()
                ->persistTabInQueryString()
                ->tabs([
                    Tab::make('ข้อมูลงาน')->icon('heroicon-o-flag')->schema(static::details()),
                    Tab::make('หน้าโปรโมต')->icon('heroicon-o-photo')->schema(static::promo()),
                    Tab::make('สถานี')->icon('heroicon-o-bolt')->schema(static::stations()),
                    Tab::make('กติกาและเอกสาร')->icon('heroicon-o-document-text')->schema(static::documents()),
                ]),
        ]);
    }

    protected static function details(): array
    {
        return [
            Section::make('ชื่อและสถานะ')
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextInput::make('name')->label('ชื่องาน')->required()->maxLength(120)->default('Srisawan Hybrid Race'),
                    TextInput::make('edition')->label('ครั้งที่')->numeric()->minValue(1)->required()
                        ->unique(ignoreRecord: true)
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn ($state, callable $set, string $operation) => $operation === 'create' && $state ? $set('slug', 'hybrid-race-'.$state) : null),
                    TextInput::make('slug')->label('ลิงก์')
                        ->prefix(url('/race').'/')
                        ->required()->maxLength(60)
                        ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                        ->validationMessages(['regex' => 'ใช้ตัวอังกฤษพิมพ์เล็ก ตัวเลข และขีดกลางเท่านั้น'])
                        ->unique(ignoreRecord: true)
                        ->notIn(['my', 'signup', 'logout', 'entries', 'join']),
                    Select::make('status')->label('สถานะ')
                        ->options(RaceStatus::class)
                        ->default(RaceStatus::Draft->value)
                        ->required()
                        ->helperText('ร่าง = เห็นเฉพาะทีมงาน · เปิดรับสมัครตามช่วงวันด้านล่างเมื่อประกาศแล้ว')
                        ->columnSpan(['md' => 3]),
                ]),

            Section::make('วัน เวลา และสถานที่')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    DateTimePicker::make('event_starts_at')->label('เริ่มแข่ง (ปล่อยตัวรอบแรก)')->native(false)->seconds(false),
                    DateTimePicker::make('event_ends_at')->label('จบงาน')->native(false)->seconds(false)->after('event_starts_at'),
                    TextInput::make('venue_name')->label('สถานที่')->maxLength(160)->placeholder('เช่น สนามกีฬากลางจังหวัดนครสวรรค์'),
                    TextInput::make('map_url')->label('ลิงก์แผนที่ (ไม่บังคับ)')->url()->maxLength(500)->placeholder('https://maps.app.goo.gl/…')
                        ->helperText('ลิงก์ปุ่ม "เปิดใน Google Maps" เว้นว่าง = ค้นจากชื่อสถานที่'),
                    Textarea::make('venue_address')->label('ที่อยู่')->rows(2)->columnSpanFull(),
                    Toggle::make('show_map')->label('แสดงแผนที่บนหน้างาน')->default(true)->live()->inline(false),
                    TextInput::make('map_query')->label('ปักหมุดที่')->maxLength(200)->placeholder('เว้นว่าง = ใช้ชื่อสถานที่')
                        ->helperText('ถ้าหมุดไม่ตรง ใส่ชื่อเต็มพร้อมจังหวัด หรือพิกัด เช่น 15.70,100.12 (คัดลอกจาก Google Maps)')
                        ->visible(fn (Get $get) => (bool) $get('show_map')),
                ]),

            Section::make('การรับสมัคร')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    DateTimePicker::make('registration_opens_at')->label('เปิดรับสมัคร')->native(false)->seconds(false)
                        ->helperText('เว้นว่าง = ยังไม่กำหนด หน้าเว็บจะขึ้นว่า "เร็ว ๆ นี้"'),
                    DateTimePicker::make('registration_closes_at')->label('ปิดรับสมัคร')->native(false)->seconds(false)->after('registration_opens_at')
                        ->helperText('ปิดอัตโนมัติเมื่อถึงเวลานี้ เว้นว่าง = รับจนเต็มหรือจนถึงวันแข่ง'),
                    Toggle::make('registration_paused')->label('ปิดรับสมัครทันที')->default(false)->inline(false)
                        ->helperText('เปิด = หน้าเว็บขึ้นว่าปิดรับสมัคร และกดสมัครไม่ได้ ไม่ต้องรอถึงวันปิด ปิดสวิตช์เมื่อต้องการเปิดรับต่อ'),
                    DateTimePicker::make('edit_deadline_at')->label('ผู้แข่งแก้ข้อมูลเองได้ถึง')->native(false)->seconds(false)
                        ->helperText('เว้นว่าง = หนึ่งวันก่อนวันแข่ง'),
                    TextInput::make('capacity')->label('รับสมัครรวมทั้งงาน')->numeric()->minValue(1)->suffix('ที่')->placeholder('ไม่จำกัดรวม')
                        ->helperText('หนึ่งใบสมัครนับหนึ่งที่ ทีมคู่ก็นับหนึ่ง ใช้ร่วมกันทุกประเภท จำกัดแยกต่อรุ่นได้ด้านล่าง และต่อประเภทในแท็บประเภท'),
                    Fieldset::make('จำนวนรับต่อรุ่น')
                        ->columns(['default' => 1, 'sm' => 3])
                        ->schema(collect(RaceDefaults::DIVISION_CAPACITIES)->keys()->map(fn (string $key) => TextInput::make('division_capacities.'.$key)
                            ->label(Race::divisionLabel($key))->numeric()->minValue(1)->suffix($key === 'adult-2' ? 'ทีม' : 'ที่')->placeholder('ไม่จำกัด')
                        )->all())
                        ->columnSpanFull(),
                    TextInput::make('name_change_limit')->label('เปลี่ยนชื่อผู้แข่งได้')->numeric()->minValue(0)->maxValue(5)->suffix('ครั้งต่อคน')->default(1)->required()
                        ->helperText('หลังชำระแล้วผู้แข่งเปลี่ยนชื่อเองได้กี่ครั้ง รวมถึงให้คนอื่นแข่งแทน 0 = เปลี่ยนไม่ได้ (ผู้สมัครยกเลิกเองไม่ได้)'),
                    TextInput::make('hold_minutes')->label('กันที่ระหว่างรอชำระ')->numeric()->minValue(10)->maxValue(1440)->suffix('นาที')->default(30)->required(),
                    TextInput::make('consent_hold_hours')->label('กันที่ระหว่างรอผู้แข่งเซ็นแบบยินยอม')->numeric()->minValue(1)->maxValue(168)->suffix('ชั่วโมง')->default(24)->required()
                        ->helperText('ใบที่ยังรอคู่หรือคนที่สมัครให้เซ็น เซ็นครบแล้วต้องชำระภายในเวลากันที่ปกติ'),
                    TextInput::make('min_age')->label('อายุขั้นต่ำ ณ วันแข่ง')->numeric()->minValue(0)->maxValue(99)->suffix('ปี')->default(16)->required()
                        ->helperText('ใช้กับประเภทผู้ใหญ่ ประเภทเด็กตั้งช่วงอายุในตารางประเภท'),
                    Select::make('run_distance_m')->label('วิ่งก่อนแต่ละสถานี')
                        ->options([250 => '250 ม.', 500 => '500 ม. (ครึ่งระยะ)', 1000 => '1 กม. (เต็มระยะ)'])
                        ->default(500)->required()->selectablePlaceholder(false)
                        ->helperText('หน้างานแสดงระยะวิ่งรวม = ระยะนี้ × จำนวนสถานี'),
                    Toggle::make('gives_shirt')->label('แจกเสื้อที่ระลึก')->default(true)->live()->inline(false)
                        ->helperText('ปิด = ไม่ถามไซซ์เสื้อตอนสมัคร และซ่อนเรื่องเสื้อในหน้างาน'),
                    TagsInput::make('shirt_sizes')->label('ไซซ์เสื้อที่เลือกได้')->default(RaceDefaults::SHIRT_SIZES)->placeholder('พิมพ์ไซซ์แล้วกด Enter')->reorderable()
                        ->visible(fn (Get $get) => (bool) $get('gives_shirt')),
                ]),

            Section::make('กลุ่มอายุสำหรับจัดอันดับ')
                ->description('ผู้แข่งเลือกแค่เพศและเดี่ยว/คู่ ระบบจัดกลุ่มอายุให้จากวันเกิด ณ วันแข่ง ใช้จัดอันดับและรางวัลแยกกลุ่ม ราคาและจำนวนรับยังตั้งต่อประเภท แก้แล้วใบสมัครเดิมถูกจัดกลุ่มใหม่ทันที')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Repeater::make('age_groups')->label('ช่วงอายุ')
                        ->schema([
                            TextInput::make('min')->label('ตั้งแต่')->numeric()->minValue(0)->maxValue(99)->suffix('ปี')->required(),
                            TextInput::make('max')->label('ถึง')->numeric()->minValue(0)->maxValue(99)->suffix('ปี')->placeholder('ขึ้นไป'),
                        ])
                        ->columns(2)
                        ->grid(['default' => 1, 'md' => 2])
                        ->default([])
                        ->addActionLabel('เพิ่มช่วงอายุ')
                        ->reorderable(false)
                        ->helperText('เว้นช่อง "ถึง" ว่าง = อายุนั้นขึ้นไป ลบทุกช่วง = ไม่แยกกลุ่มอายุ')
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            if ($problem = Race::ageGroupProblem(array_values((array) $value))) {
                                $fail($problem);
                            }
                        })
                        ->columnSpanFull(),
                    Select::make('team_age_rule')->label('ประเภทคู่จัดกลุ่มด้วยอายุของ')
                        ->options(['youngest' => 'คนที่อายุน้อยกว่า', 'oldest' => 'คนที่อายุมากกว่า'])
                        ->default('youngest')->required()->selectablePlaceholder(false),
                ]),

            Section::make('เงินรางวัล overall')
                ->description('เงินรางวัลตามอันดับรวม (overall) ของแต่ละประเภท เลือกประเภทที่ชิงรางวัลได้ในแท็บประเภท ลบทุกอันดับ = ไม่แสดงเงินรางวัล')
                ->schema([
                    Repeater::make('overall_prizes')->hiddenLabel()
                        ->schema([
                            TextInput::make('amount')->label('เงินรางวัล')->numeric()->minValue(0)->prefix('฿')->required(),
                        ])
                        ->itemNumbers()
                        ->grid(['default' => 1, 'md' => 3])
                        ->default([['amount' => 2000], ['amount' => 1500], ['amount' => 1000]])
                        ->addActionLabel('เพิ่มอันดับ')
                        ->reorderableWithButtons()
                        ->helperText('เรียงจากอันดับ 1 ลงไป'),
                ]),

            Section::make('ติดต่อและการชำระเงิน')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('contact_line')->label('LINE สำหรับติดต่อ')->maxLength(80)->placeholder('@srisawanhybrid'),
                    TextInput::make('contact_phone')->label('เบอร์ติดต่อ')->tel()->maxLength(30),
                    Textarea::make('payment_instructions')
                        ->label('วิธีชำระเมื่อไม่ได้เปิดรับออนไลน์')
                        ->helperText('แสดงในหน้าชำระเงินเมื่อระบบชำระเงินตั้งเป็นแบบทีมงานบันทึกเอง เช่น เลขบัญชีสำหรับโอน')
                        ->rows(3)
                        ->columnSpanFull(),
                ]),
        ];
    }

    protected static function promo(): array
    {
        return [
            Section::make('ข้อความหลัก')
                ->schema([
                    TextInput::make('tagline')->label('คำโปรยใต้ชื่องาน')->maxLength(160),
                    Textarea::make('intro')->label('แนะนำงาน')->rows(4)->maxLength(2000),
                ]),

            Section::make('รูปโปรโมต')
                ->description('รูปแนวนอนคมชัดอย่างน้อย 1600 px ไม่เกิน 5 MB · ภาพหน้าปกจะถูกทับด้วยสีเข้มเพื่อให้อ่านตัวหนังสือได้')
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    static::image('hero_image', 'ภาพหน้าปก (แนวนอน)')->imageEditorAspectRatios(['16:9', '3:2']),
                    static::image('poster_image', 'โปสเตอร์ (แนวตั้ง)')->helperText('แสดงข้างหัวเรื่องบนจอกว้าง'),
                    static::image('share_image', 'ภาพตอนแชร์ลิงก์')->helperText('1200 × 630 px · เว้นว่างใช้ภาพหน้าปก')->imageEditorAspectRatios(['1.91:1']),
                    static::image('gallery', 'แกลเลอรี')->multiple()->reorderable()->maxFiles(12)->columnSpanFull(),
                ]),

            Section::make('สิ่งที่ได้รับ')
                ->schema([
                    Repeater::make('highlights')->hiddenLabel()
                        ->columns(['default' => 1, 'md' => 3])
                        ->schema([
                            Select::make('icon')->label('ไอคอน')->options(RaceDefaults::ICONS)->required()->default('sparkles'),
                            TextInput::make('title')->label('หัวข้อ')->required()->maxLength(60),
                            TextInput::make('text')->label('รายละเอียด')->maxLength(160),
                        ])
                        ->itemLabel(fn (array $state) => $state['title'] ?? null)
                        ->collapsible()
                        ->maxItems(8)
                        ->addActionLabel('เพิ่มสิ่งที่ได้รับ'),
                ]),

            Section::make('กำหนดการวันงาน')
                ->schema([
                    Repeater::make('schedule')->hiddenLabel()
                        ->columns(['default' => 1, 'md' => 4])
                        ->schema([
                            TextInput::make('time')->label('เวลา')->placeholder('07:30')->required()->maxLength(20),
                            TextInput::make('title')->label('กิจกรรม')->required()->maxLength(160)->columnSpan(['md' => 3]),
                        ])
                        ->itemLabel(fn (array $state) => trim(($state['time'] ?? '').' '.($state['title'] ?? '')) ?: null)
                        ->collapsible()
                        ->addActionLabel('เพิ่มกำหนดการ'),
                ]),

            Section::make('ผู้สนับสนุน')
                ->collapsed(fn (?Race $record) => blank($record?->sponsors))
                ->schema([
                    Repeater::make('sponsors')->hiddenLabel()
                        ->columns(['default' => 1, 'md' => 3])
                        ->schema([
                            TextInput::make('name')->label('ชื่อ')->required()->maxLength(80),
                            TextInput::make('url')->label('เว็บไซต์')->url()->maxLength(300),
                            static::image('logo', 'โลโก้')->maxSize(2048),
                        ])
                        ->itemLabel(fn (array $state) => $state['name'] ?? null)
                        ->collapsible()
                        ->defaultItems(0)
                        ->addActionLabel('เพิ่มผู้สนับสนุน'),
                ]),

            Section::make('คำถามที่พบบ่อย')
                ->schema([
                    Toggle::make('show_faqs')->label('แสดงคำถามที่พบบ่อยบนหน้างาน')->default(false)
                        ->helperText('ปิดไว้ได้โดยไม่ต้องลบคำถาม'),
                    Repeater::make('faqs')->hiddenLabel()
                        ->schema([
                            TextInput::make('q')->label('คำถาม')->required()->maxLength(200),
                            Textarea::make('a')->label('คำตอบ')->required()->rows(2)->maxLength(1000),
                        ])
                        ->itemLabel(fn (array $state) => $state['q'] ?? null)
                        ->collapsible()
                        ->collapsed()
                        ->addActionLabel('เพิ่มคำถาม'),
                ]),
        ];
    }

    protected static function stations(): array
    {
        return [
            Section::make('สถานีตามลำดับ')
                ->description('ระยะวิ่งก่อนแต่ละสถานีตั้งในแท็บ "ข้อมูลงาน" น้ำหนักของแต่ละประเภทตั้งในตาราง "ประเภท" ด้านล่าง · รหัสสถานีใช้จับคู่กับน้ำหนักและรูปตั้งต้น เปลี่ยนแล้วต้องตั้งน้ำหนักใหม่')
                ->schema([
                    Repeater::make('stations')->hiddenLabel()
                        ->columns(['default' => 1, 'md' => 4])
                        ->schema([
                            TextInput::make('name')->label('ชื่อ (อังกฤษ)')->required()->maxLength(40),
                            TextInput::make('thai')->label('ชื่อไทย')->maxLength(60),
                            TextInput::make('spec')->label('ระยะ/จำนวน')->placeholder('1,000 ม.')->maxLength(40),
                            Select::make('icon')->label('ภาพ')->options([
                                'ski-erg' => 'SkiErg', 'sled-push' => 'ดันเลื่อน', 'sled-pull' => 'ลากเลื่อน', 'burpee' => 'เบอร์พี',
                                'row' => 'พายเรือ', 'farmers-carry' => 'หิ้วเดิน', 'sandbag-lunge' => 'แซนด์แบ็กลันจ์', 'wall-ball' => 'วอลล์บอล',
                                'kettlebell' => 'เคตเทิลเบล', 'dumbbell' => 'ดัมเบล', 'box' => 'กล่อง', 'stopwatch' => 'นาฬิกาจับเวลา',
                            ])->required(),
                            TextInput::make('key')->label('รหัสสถานี')->required()->maxLength(30)->regex('/^[a-z0-9_]+$/')
                                ->helperText('อังกฤษพิมพ์เล็ก ไม่ซ้ำกัน'),
                            FileUpload::make('image')->label('รูปสถานี (สี่เหลี่ยมจัตุรัส)')
                                ->image()->disk('public')->directory('races/stations')->visibility('public')
                                ->imageEditor()->imageEditorAspectRatios(['1:1'])->imageCropAspectRatio('1:1')->imageResizeTargetWidth('800')->imageResizeTargetHeight('800')
                                ->maxSize(4096)
                                ->helperText('ว่าง = ใช้รูปตั้งต้นของสถานีนี้ (ถ้ามี) ไม่งั้นแสดงไอคอน')
                                ->columnSpanFull(),
                        ])
                        ->default(RaceDefaults::stations())
                        ->itemLabel(fn (array $state) => $state['name'] ?? null)
                        ->collapsible()
                        ->reorderableWithButtons()
                        ->maxItems(12)
                        ->addActionLabel('เพิ่มสถานี'),
                ]),
        ];
    }

    protected static function documents(): array
    {
        $toolbar = ['bold', 'italic', 'heading', 'bulletList', 'orderedList', 'link', 'undo', 'redo'];

        return [
            Section::make('กติกาการแข่งขัน')
                ->description(fn (?Race $record) => 'ผู้สมัครทุกคนต้องติ๊กยอมรับก่อนสมัคร แก้เนื้อหาแล้วจะนับเป็นฉบับใหม่'
                    .($record ? ' (ตอนนี้ฉบับที่ '.$record->rules_version.')' : '').' · ใช้ {min_age} แทนอายุขั้นต่ำ และ {race} แทนชื่องาน')
                ->schema([
                    MarkdownEditor::make('rules')->hiddenLabel()->toolbarButtons($toolbar)->required()->default(RaceDefaults::rules()),
                ]),
            Section::make('การรับรองสุขภาพและความเสี่ยง')
                ->schema([
                    MarkdownEditor::make('waiver')->hiddenLabel()->toolbarButtons($toolbar)->required()->default(RaceDefaults::waiver()),
                ]),
            Section::make('แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน')
                ->description(fn (?Race $record) => 'ผู้แข่งทุกคนอ่านและเซ็นของตัวเองก่อนชำระ คู่จึงได้ 2 แบบ เด็กผู้ปกครองเซ็นแทน อายุยังไม่ถึง 20 ปีเซ็นร่วมกับผู้ปกครอง'
                    .' · เว้นข้อความแบบว่างเพื่อปิดการเซ็น · แก้ข้อความแล้วนับเป็นฉบับใหม่ แบบที่เซ็นไปแล้วเก็บข้อความเดิมไว้'
                    .($record ? ' (ตอนนี้ฉบับที่ '.$record->consent_version.')' : ''))
                ->schema([
                    Textarea::make('consent_body')->label('ข้อความแบบ')->rows(9)->maxLength(8000)->default(RaceDefaults::consentBody())
                        ->helperText('ข้อความธรรมดา เว้นบรรทัดว่างระหว่างย่อหน้า'),
                    Textarea::make('consent_statement')->label('ข้อยืนยันที่ผู้แข่งติ๊ก')->rows(2)->maxLength(1000)->default(RaceDefaults::consentStatement())
                        ->requiredWith('consent_body'),
                    Textarea::make('consent_guardian_body')->label('ข้อความสำหรับผู้ปกครอง')->rows(4)->maxLength(3000)->default(RaceDefaults::consentGuardianBody())
                        ->helperText('{guardian} แทนชื่อผู้ปกครอง {athlete} แทนชื่อผู้แข่ง')
                        ->requiredWith('consent_body'),
                    Textarea::make('consent_guardian_statement')->label('ข้อยืนยันที่ผู้ปกครองติ๊ก')->rows(2)->maxLength(1000)->default(RaceDefaults::consentGuardianStatement())
                        ->requiredWith('consent_body'),
                ]),
            Section::make('นโยบายการยกเลิกและคืนเงิน')
                ->description('ข้อความตั้งต้นเป็นตัวอย่าง ต้องให้เจ้าของงานยืนยันก่อนประกาศ · {name_changes} แทนจำนวนครั้งที่เปลี่ยนชื่อได้')
                ->schema([
                    MarkdownEditor::make('refund_policy')->hiddenLabel()->toolbarButtons($toolbar)->default(RaceDefaults::refundPolicy()),
                ]),
        ];
    }

    protected static function image(string $name, string $label): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->disk('public')
            ->directory('races')
            ->visibility('public')
            ->image()
            ->imageEditor()
            ->maxSize(5120);
    }
}
