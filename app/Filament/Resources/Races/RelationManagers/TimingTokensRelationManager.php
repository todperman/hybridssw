<?php

namespace App\Filament\Resources\Races\RelationManagers;

use App\Models\Race;
use App\Models\RaceTimingToken;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * โทเคนของ Race server (ระบบจับเวลาวันแข่ง) ของงานนี้
 * โทเคนจริงแสดงครั้งเดียวตอนสร้าง ระบบเก็บแค่ hash ทำหายต้องสร้างใหม่แล้วยกเลิกใบเก่า
 */
class TimingTokensRelationManager extends RelationManager
{
    protected static string $relationship = 'timingTokens';

    protected static ?string $title = 'ระบบจับเวลา';

    protected static ?string $modelLabel = 'โทเคน';

    protected static ?string $pluralModelLabel = 'โทเคน';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('Race server ใช้โทเคนนี้ดึงทะเบียนการ์ดและส่งเวลาที่อ่านได้กับผลทางการเข้ามา วิธีเชื่อมอยู่ในเอกสาร docs/race-timing-api.md')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('ชื่อเครื่อง')->weight('semibold'),
                TextColumn::make('token_hint')->label('โทเคน')->formatStateUsing(fn (string $state) => RaceTimingToken::PREFIX.'…'.$state)->fontFamily('mono'),
                TextColumn::make('last_used_at')->label('ใช้ล่าสุด')->since()->placeholder('ยังไม่เคยใช้')
                    ->description(fn (RaceTimingToken $r) => $r->last_ip),
                TextColumn::make('last_status_at')->label('สถานะเครื่องล่าสุด')->since()->placeholder('–')
                    ->description(fn (RaceTimingToken $r) => $r->last_status && isset($r->last_status['readers_online'])
                        ? 'เครื่องอ่านออนไลน์ '.$r->last_status['readers_online'].(isset($r->last_status['readers_total']) ? '/'.$r->last_status['readers_total'] : '')
                        : null),
                TextColumn::make('registry_pulled_at')->label('ดึงทะเบียนล่าสุด')->since()->placeholder('ยังไม่เคยดึง'),
                TextColumn::make('revoked_at')->label('สถานะ')
                    ->state(fn (RaceTimingToken $r) => $r->isActive() ? 'ใช้งานได้' : 'ยกเลิกแล้ว')
                    ->badge()
                    ->color(fn (RaceTimingToken $r) => $r->isActive() ? 'success' : 'gray'),
            ])
            ->headerActions([
                Action::make('issue')
                    ->label('สร้างโทเคน')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('name')->label('ชื่อเครื่อง')->required()->maxLength(80)
                            ->default('Race server 192.168.50.10')
                            ->helperText('ไว้แยกว่าโทเคนนี้ใช้กับเครื่องไหน เช่นเครื่องหลักหรือเครื่องสำรอง'),
                    ])
                    ->action(function (array $data) {
                        /** @var Race $race */
                        $race = $this->getOwnerRecord();
                        [, $plain] = RaceTimingToken::issue($race, $data['name'], Auth::user());

                        Notification::make()
                            ->title('คัดลอกโทเคนเก็บไว้ตอนนี้ ระบบจะไม่แสดงอีก')
                            ->body($plain)
                            ->success()
                            ->persistent()
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('ยกเลิก')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (RaceTimingToken $r) => $r->isActive())
                    ->requiresConfirmation()
                    ->modalDescription('Race server ที่ใช้โทเคนนี้จะส่งข้อมูลเข้ามาไม่ได้ทันที ข้อมูลที่ส่งมาแล้วยังอยู่ครบ')
                    ->action(fn (RaceTimingToken $r) => $r->update(['revoked_at' => now()])),
            ])
            ->emptyStateHeading('ยังไม่มีโทเคน')
            ->emptyStateDescription('สร้างโทเคนแล้วนำไปตั้งใน Race server ก่อนวันแข่ง');
    }
}
