<?php

namespace App\Filament\Resources\RaceEntries;

use App\Enums\RaceEntryStatus;
use App\Filament\Resources\RaceEntries\Pages\ListRaceEntries;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Filament\Resources\RaceEntries\Schemas\RaceEntryInfolist;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Support\RaceAthletePhoto;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * ใบสมัครแข่ง ทุกใบเกิดจากหน้าบ้าน แอดมินดู ค้นหา เช็กอิน บันทึกรับเงิน ยกเลิก คืนเงิน และส่งออก
 * เจ้าหน้าที่ทุกคนเข้าได้เพราะต้องใช้เช็กอินหน้างาน ปุ่มเรื่องเงินเห็นเฉพาะผู้ดูแลระบบ
 */
class RaceEntryResource extends Resource
{
    protected static ?string $model = RaceEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|\UnitEnum|null $navigationGroup = 'งานแข่ง';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'ใบสมัคร';

    protected static ?string $modelLabel = 'ใบสมัคร';

    protected static ?string $pluralModelLabel = 'ใบสมัครแข่ง';

    protected static ?string $recordTitleAttribute = 'reference';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    /** ตัวเลขที่เมนู = รายการที่ได้รับเงินแต่ยืนยันไม่ได้ ต้องตรวจและคืนเงิน รวมใบที่ค้างคืนส่วนต่างหลังเปลี่ยนประเภท */
    public static function getNavigationBadge(): ?string
    {
        $count = RacePayment::where('needs_review', true)->whereNull('refunded_at')->count() + RaceEntry::owedRefund()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'ได้รับเงินแต่ยืนยันไม่ได้ หรือค้างคืนส่วนต่าง';
    }

    public static function infolist(Schema $schema): Schema
    {
        return RaceEntryInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['race', 'category', 'athletes.consents', 'payments', 'user']))
            ->columns([
                TextColumn::make('reference')->label('เลขใบสมัคร')->fontFamily('mono')->weight('bold')->copyable()
                    ->searchable()
                    ->description(fn (RaceEntry $r) => $r->bib ? 'BIB '.$r->bibLabel() : null),
                // รูปโปรไฟล์ของผู้แข่งทุกคนในใบ (คนที่ยังไม่อัปโหลดเป็นวงกลมอักษรแรกของชื่อ) รูปนี้ขึ้นจอในสนามวันแข่ง
                ImageColumn::make('photos')->label('รูป')
                    ->state(fn (RaceEntry $r) => $r->athletes->sortBy('position')
                        ->map(fn ($a) => $a->photo ? url($a->photoUrl()) : RaceAthletePhoto::placeholder($a->first_name))->values()->all())
                    ->circular()->stacked()->imageHeight(44)->ring(2)->overlap(3)
                    ->extraImgAttributes(['loading' => 'lazy', 'class' => 'object-cover']),
                TextColumn::make('athletes_list')->label('ผู้แข่ง')
                    ->state(fn (RaceEntry $r) => $r->athletes->sortBy('position')->map(fn ($a) => $a->fullName().match (true) {
                        $r->race->consentEnabled() && $r->holdsPlace() => $a->hasValidConsent($r) ? '' : ' (รอเซ็น)',
                        default => $a->hasConfirmed() ? '' : ' (รอยืนยัน)',
                    })->values()->all())
                    ->listWithLineBreaks()
                    ->description(fn (RaceEntry $r) => collect([
                        $r->team_name ? 'ทีม '.$r->team_name : null,
                        $r->registrantRaces() ? null : ($r->category->requiresGuardian() ? 'ผู้ปกครอง ' : 'สมัครโดย ').$r->user?->displayName(),
                    ])->filter()->implode(' · ') ?: null)
                    ->searchable(query: function (Builder $query, string $search) {
                        $digits = preg_replace('/\D+/', '', $search);

                        return $query->where(fn ($q) => $q
                            ->where('team_name', 'like', "%{$search}%")
                            ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                            ->orWhereHas('athletes', fn ($a) => $a->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('nickname', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%")
                                // ค้นเบอร์เฉพาะเมื่อพิมพ์ตัวเลข ไม่งั้น '%%' จะเจอทุกคนที่มีเบอร์
                                ->when(strlen($digits) >= 3, fn ($a) => $a->orWhere('phone', 'like', "%{$digits}%"))));
                    }),
                TextColumn::make('category.name')->label('ประเภท')
                    ->description(fn (RaceEntry $r) => 'ครั้งที่ '.$r->race->edition),
                TextColumn::make('age_group')->label('กลุ่มอายุ')->placeholder('—')->sortable()
                    ->formatStateUsing(fn (?string $state) => Race::ageGroupText($state)),
                TextColumn::make('status')->label('สถานะ')->badge()
                    ->description(fn (RaceEntry $r) => match (true) {
                        $r->payments->contains(fn ($p) => $p->needs_review && ! $p->isRefunded()) => 'ต้องตรวจเงิน',
                        $r->refundDue() > 0 => 'ค้างคืนส่วนต่าง ฿'.number_format($r->refundDue(), 2),
                        (bool) $r->paidPayment()?->isRefunded() => $r->isConfirmed() && $r->paidPayment()->refunded_amount < $r->paidPayment()->amount ? 'คืนเงินบางส่วนแล้ว' : 'คืนเงินแล้ว',
                        $r->isPending() && $r->race->consentEnabled() && $r->awaitingConsent() => 'รอเซ็นแบบยินยอม',
                        default => null,
                    }),
                TextColumn::make('amount')->label('ยอด')->money('THB')->sortable()
                    ->description(fn (RaceEntry $r) => $r->price_tier ?: null),
                IconColumn::make('checked_in_at')->label('เช็กอิน')->boolean()->state(fn (RaceEntry $r) => $r->checked_in_at !== null)->alignCenter(),
                TextColumn::make('created_at')->label('สมัครเมื่อ')->dateTime('d/m/Y H:i')->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('race_id')->label('งานแข่ง')
                    ->options(fn () => Race::orderByDesc('edition')->get()->mapWithKeys(fn (Race $r) => [$r->id => $r->title()]))
                    ->default(fn () => Race::orderByDesc('edition')->value('id')),
                SelectFilter::make('race_category_id')->label('ประเภท')
                    ->options(fn () => RaceCategory::with('race')->orderBy('race_id', 'desc')->orderBy('sort_order')->get()
                        ->mapWithKeys(fn (RaceCategory $c) => [$c->id => $c->name.' · ครั้งที่ '.$c->race->edition])),
                SelectFilter::make('age_group')->label('กลุ่มอายุ')
                    ->options(fn () => RaceEntry::query()->whereNotNull('age_group')->distinct()->orderBy('age_group')->pluck('age_group')
                        ->mapWithKeys(fn (string $g) => [$g => Race::ageGroupText($g)])),
                SelectFilter::make('status')->label('สถานะ')->options(RaceEntryStatus::class),
                TernaryFilter::make('checked_in_at')->label('เช็กอิน')->nullable(),
            ])
            ->recordActions([ViewAction::make()->label('ดู')])
            ->recordUrl(fn (RaceEntry $r) => static::getUrl('view', ['record' => $r]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRaceEntries::route('/'),
            'view' => ViewRaceEntry::route('/{record}'),
        ];
    }
}
