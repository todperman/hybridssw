<?php

namespace App\Filament\Resources\Races\RelationManagers;

use App\Models\Race;
use App\Models\RaceReader;
use App\Support\RaceCourse;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

/**
 * เครื่องอ่าน ESP32 ของงาน: Reader ID (A1, B1, A2, B2 …) อยู่จุดไหนของสนาม
 * เครื่องเพิ่มเข้ามาเองเมื่อส่งข้อมูลครั้งแรก ทีมงานเลือกจุดให้ แก้ภายหลังได้ ผลที่ผ่านมาคำนวณใหม่ให้ทั้งหมด
 */
class ReadersRelationManager extends RelationManager
{
    protected static string $relationship = 'readers';

    protected static ?string $title = 'เครื่องอ่านและสถานี';

    protected static ?string $modelLabel = 'เครื่องอ่าน';

    protected static ?string $pluralModelLabel = 'เครื่องอ่าน';

    public function isReadOnly(): bool
    {
        return false;
    }

    protected function race(): Race
    {
        /** @var Race */
        return $this->getOwnerRecord();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label('Reader ID')->required()->maxLength(40)
                ->regex('/^[A-Za-z0-9._:-]+$/')
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('race_id', $this->race()->id))
                ->helperText('ตรงกับ Reader ID ในหัวข้อ MQTT เช่น A1 หรือ B2 (ตัวพิมพ์ใหญ่เล็กต้องตรงกัน)'),
            Select::make('checkpoint')->label('อยู่ที่จุด')->options(fn () => RaceCourse::readerPoints($this->race()))
                ->placeholder('ยังไม่จับคู่')
                ->helperText('สนามที่ทุกสถานีใช้ทางเข้าออกร่วมกัน เลือกจากกลุ่ม "ประตูที่ใช้ร่วมทุกสถานี" เครื่องที่ตั้งจุดเดียวกันเลือกจุดเดียวกัน แก้ทีหลังได้ ผลที่ผ่านมาจะคำนวณใหม่ให้'),
            TextInput::make('note')->label('หมายเหตุ')->maxLength(80)->placeholder('เช่น เลน A · 192.168.50.111'),
        ])->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->description(fn () => 'เลือกว่า Reader ID แต่ละตัวตั้งอยู่จุดไหน เวลาที่เครื่องยังไม่จับคู่อ่านไว้จะเก็บไว้ก่อนและยังไม่นับ · '.$this->countingFrom())
            ->defaultSort('code')
            // มีราว 20–30 ตัว เห็นทั้งสนามในหน้าเดียว
            ->paginated(false)
            ->poll('15s')
            ->columns([
                TextColumn::make('code')->label('Reader ID')->weight('semibold')->fontFamily('mono')->searchable()
                    ->description(fn (RaceReader $r) => $r->note),
                TextColumn::make('checkpoint')->label('จุดในสนาม')
                    ->formatStateUsing(fn (string $state) => RaceCourse::pointLabel($this->race(), $state))
                    ->placeholder('ยังไม่จับคู่'),
                TextColumn::make('state')->label('สถานะ')->badge()
                    ->state(fn (RaceReader $r) => match (true) {
                        $r->last_seen_at === null => 'ยังไม่เคยส่ง',
                        $r->isOnline() => 'ออนไลน์',
                        default => 'ขาดการติดต่อ',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'ออนไลน์' => 'success', 'ขาดการติดต่อ' => 'danger', default => 'gray',
                    }),
                TextColumn::make('last_hit_at')->label('อ่านการ์ดล่าสุด')->since()->placeholder('–'),
            ])
            ->headerActions([
                Action::make('countFromNow')
                    ->label('เริ่มนับเวลาใหม่จากตอนนี้')
                    ->icon('heroicon-o-play')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('ใช้ก่อนซ้อม หรือเช้าวันแข่งหลังทดสอบเครื่องอ่านเสร็จ เวลาที่อ่านไว้ก่อนหน้านี้จะไม่นับในผล แต่ยังเก็บอยู่ กด "กลับไปนับทั้งวัน" เพื่อนำกลับมาได้')
                    ->modalSubmitActionLabel('เริ่มนับใหม่')
                    ->action(function () {
                        $this->race()->update(['timing_from_at' => now()]);
                        Notification::make()->title('เริ่มนับเวลาใหม่ตั้งแต่ '.now()->format('H:i:s').' น.')->success()->send();
                    }),
                Action::make('countWholeDay')
                    ->label('กลับไปนับทั้งวัน')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->visible(fn () => $this->race()->timing_from_at !== null)
                    ->requiresConfirmation()
                    ->modalDescription('นับเวลาตั้งแต่ต้นวันแข่ง รวมเวลาที่อ่านไว้ก่อนกดเริ่มนับใหม่')
                    ->action(function () {
                        $this->race()->update(['timing_from_at' => null]);
                        Notification::make()->title('นับเวลาตั้งแต่ต้นวันแข่ง')->success()->send();
                    }),
                Action::make('timingRules')
                    ->label('กติกาจับเวลา')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->color('gray')
                    ->modalDescription('แก้ได้ตลอด ผลที่ผ่านมาคำนวณใหม่ให้ทันทีทั้งบนเว็บและจอในสนาม')
                    ->modalSubmitActionLabel('บันทึก')
                    ->fillForm(fn () => $this->race()->only(['run_laps', 'finish_laps', 'pair_gap_seconds']))
                    ->schema([
                        TextInput::make('run_laps')->label('วิ่งก่อนเข้าแต่ละสถานี')->suffix('รอบ')->required()->integer()->minValue(1)->maxValue(50)
                            ->helperText('ใช้เมื่อมีเครื่องอ่านที่จุดนับรอบวิ่ง ทางเข้าสถานีนับเมื่อวิ่งครบแล้วเท่านั้น'),
                        TextInput::make('finish_laps')->label('วิ่งหลังสถานีสุดท้าย')->suffix('รอบ')->required()->integer()->minValue(0)->maxValue(50)
                            ->helperText('ครบรอบสุดท้ายที่จุดนับรอบ = เข้าเส้นชัย ใส่ 0 ถ้าจบเมื่อออกจากสถานีสุดท้าย'),
                        TextInput::make('pair_gap_seconds')->label('ทีมคู่ห่างกันได้ไม่เกิน')->suffix('วินาที')->required()->integer()->minValue(5)->maxValue(600)
                            ->helperText('นับว่าผ่านจุดเมื่อเห็นการ์ดทั้งสองใบห่างกันไม่เกินนี้ ใช้เวลาของใบหลัง ส่วนเส้นชัยหยุดเวลาเมื่อคนที่สองเข้าเสมอ'),
                    ])
                    ->action(function (array $data) {
                        $this->race()->update(array_map('intval', $data));
                        Notification::make()->title('บันทึกกติกาจับเวลาแล้ว')->success()->send();
                    }),
                CreateAction::make()->label('เพิ่มเครื่องอ่าน')->createAnother(true),
            ])
            ->recordActions([
                EditAction::make()->label('เลือกจุด'),
                DeleteAction::make()->modalDescription('ลบเฉพาะการจับคู่ เวลาที่เครื่องนี้อ่านไว้ยังอยู่ ถ้าเครื่องส่งข้อมูลมาอีกจะเพิ่มกลับให้เอง'),
            ])
            ->emptyStateHeading('ยังไม่มีเครื่องอ่าน')
            ->emptyStateDescription('เครื่องอ่านจะขึ้นที่นี่เองเมื่อ Race server ส่งข้อมูลหรือสถานะเข้ามา หรือเพิ่มเองล่วงหน้าได้');
    }

    protected function countingFrom(): string
    {
        $race = $this->race();
        $from = $race->timingFrom(rehearsal: true);

        return match (true) {
            $from === null => 'ยังไม่ได้ตั้งวันแข่ง จึงนับทุกเวลาที่ส่งเข้ามา',
            $race->isRehearsing() => 'กำลังซ้อม: ทีมงานเห็นผลที่อ่านได้ตั้งแต่ '.$from->format('d/m H:i').' น. หน้าสาธารณะยังไม่แสดง',
            default => 'นับเวลาตั้งแต่ '.$from->format('d/m/Y H:i').' น.',
        };
    }
}
