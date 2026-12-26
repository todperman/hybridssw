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
                ->helperText('เลน A และ B ของประตูเดียวกันเลือกจุดเดียวกัน แก้ทีหลังได้ ผลที่ผ่านมาจะคำนวณใหม่ให้'),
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
