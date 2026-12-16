<?php

namespace App\Filament\Resources\RaceApplications;

use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Filament\Resources\RaceApplications\Pages\ListRaceApplications;
use App\Filament\Resources\RaceApplications\Pages\ViewRaceApplication;
use App\Filament\Resources\RaceApplications\Schemas\RaceApplicationInfolist;
use App\Models\Race;
use App\Models\RaceApplication;
use App\Rules\ThaiPhone;
use App\Support\RaceAthletePhoto;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * ใบสมัครช่างภาพและร้านค้า ทุกใบมาจากหน้าบ้าน ทีมงานพิจารณา (อนุมัติ สำรอง ไม่ผ่าน) กำหนดเลขบูธ/เลขช่างภาพ เช็กอินวันงาน
 * เรื่องเงิน (บันทึกรับเงิน คืนเงิน ยกเลิกใบที่ชำระแล้ว) เฉพาะผู้ดูแลระบบ
 */
class RaceApplicationResource extends Resource
{
    protected static ?string $model = RaceApplication::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCamera;

    protected static string|\UnitEnum|null $navigationGroup = 'งานแข่ง';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'ช่างภาพและร้านค้า';

    protected static ?string $modelLabel = 'ใบสมัครช่างภาพ/ร้านค้า';

    protected static ?string $pluralModelLabel = 'ช่างภาพและร้านค้า';

    protected static ?string $recordTitleAttribute = 'reference';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    /** ตัวเลขที่เมนู = ใบที่รอพิจารณา */
    public static function getNavigationBadge(): ?string
    {
        $count = RaceApplication::where('status', RaceApplicationStatus::Submitted->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'รอพิจารณา';
    }

    public static function infolist(Schema $schema): Schema
    {
        return RaceApplicationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['race', 'payments']))
            ->columns([
                ImageColumn::make('photo')->label('รูป')
                    ->state(fn (RaceApplication $r) => $r->photo ? url($r->photoUrl()) : RaceAthletePhoto::placeholder($r->displayName()))
                    ->circular()->imageHeight(44)
                    ->extraImgAttributes(['loading' => 'lazy', 'class' => 'object-cover']),
                TextColumn::make('reference')->label('เลขใบสมัคร')->fontFamily('mono')->weight('bold')->copyable()->searchable()
                    ->description(fn (RaceApplication $r) => $r->slot_label ? $r->kind->slotName().' '.$r->slot_label : null),
                TextColumn::make('kind')->label('ประเภท')->badge(),
                TextColumn::make('display')->label('ชื่อ')
                    ->state(fn (RaceApplication $r) => $r->displayName())
                    ->weight('bold')
                    ->description(fn (RaceApplication $r) => collect([
                        $r->kind === RaceApplicationKind::Vendor ? $r->fullName() : $r->business_name,
                        ThaiPhone::format($r->phone),
                        $r->kind === RaceApplicationKind::Vendor ? $r->detail('category') : null,
                    ])->filter()->implode(' · '))
                    ->searchable(query: function (Builder $query, string $search) {
                        $digits = preg_replace('/\D+/', '', $search);

                        return $query->where(fn ($q) => $q
                            ->where('business_name', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('nickname', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone', 'like', "%{$digits}%")));
                    }),
                TextColumn::make('package_name')->label('บูธ/รายละเอียด')
                    ->state(fn (RaceApplication $r) => $r->kind === RaceApplicationKind::Vendor
                        ? $r->packageLabel()
                        : (['photo' => 'ภาพนิ่ง', 'video' => 'วิดีโอ', 'both' => 'ภาพนิ่งและวิดีโอ'][$r->detail('role')] ?? '—').($r->detail('drone') ? ' · โดรน' : ''))
                    ->description(fn (RaceApplication $r) => $r->kind === RaceApplicationKind::Vendor
                        ? Str::limit((string) $r->detail('products'), 60)
                        : ['free' => 'แจกฟรี', 'sell' => 'ขายภาพ', 'both' => 'แจกและขาย'][$r->detail('sale_mode')] ?? null),
                TextColumn::make('status')->label('สถานะ')->badge()
                    ->description(fn (RaceApplication $r) => match (true) {
                        $r->payments->contains(fn ($p) => $p->needs_review && ! $p->isRefunded()) => 'ต้องตรวจเงิน',
                        $r->status === RaceApplicationStatus::Approved && $r->pay_by => 'ชำระภายใน '.$r->pay_by->format('d/m H:i'),
                        default => null,
                    }),
                TextColumn::make('amount')->label('ยอด')->money('THB')->sortable()
                    ->description(fn (RaceApplication $r) => $r->paidPayment() ? 'ชำระแล้ว' : null),
                IconColumn::make('checked_in_at')->label('เช็กอิน')->boolean()->state(fn (RaceApplication $r) => $r->checked_in_at !== null)->alignCenter(),
                TextColumn::make('created_at')->label('สมัครเมื่อ')->dateTime('d/m/Y H:i')->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('race_id')->label('งานแข่ง')
                    ->options(fn () => Race::orderByDesc('edition')->get()->mapWithKeys(fn (Race $r) => [$r->id => $r->title()]))
                    ->default(fn () => Race::orderByDesc('edition')->value('id')),
                SelectFilter::make('kind')->label('ประเภท')->options(RaceApplicationKind::class),
                SelectFilter::make('status')->label('สถานะ')->options(RaceApplicationStatus::class),
                SelectFilter::make('package_key')->label('แบบบูธ')
                    ->options(fn () => RaceApplication::query()->whereNotNull('package_key')->distinct()->pluck('package_name', 'package_key')),
            ])
            ->recordActions([
                ActionGroup::make(RaceApplicationActions::review())->label('พิจารณา')->button()->color('primary')->icon('heroicon-o-scale')
                    ->visible(fn (RaceApplication $record) => in_array($record->status, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted, RaceApplicationStatus::Expired], true)),
                ViewAction::make()->label('ดู'),
            ])
            ->recordUrl(fn (RaceApplication $r) => static::getUrl('view', ['record' => $r]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRaceApplications::route('/'),
            'view' => ViewRaceApplication::route('/{record}'),
        ];
    }
}
