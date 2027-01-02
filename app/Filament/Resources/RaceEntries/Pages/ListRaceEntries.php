<?php

namespace App\Filament\Resources\RaceEntries\Pages;

use App\Enums\RaceEntryStatus;
use App\Filament\Concerns\HasFullWidthTable;
use App\Filament\Resources\RaceEntries\RaceEntryResource;
use App\Models\RaceEntry;
use App\Rules\ThaiPhone;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListRaceEntries extends ListRecords
{
    use HasFullWidthTable;

    protected static string $resource = RaceEntryResource::class;

    public function getTabs(): array
    {
        // Filament ส่งค่าเข้า closure ตามชื่อพารามิเตอร์ ต้องชื่อ $query เท่านั้น
        return [
            'active' => Tab::make('ยืนยันแล้วและรอชำระ')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', RaceEntryStatus::holding())),
            'confirmed' => Tab::make('ยืนยันแล้ว')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', RaceEntryStatus::Confirmed->value)),
            'review' => Tab::make('ต้องตรวจเงิน')
                ->modifyQueryUsing(fn (Builder $query) => $query->where(fn (Builder $q) => $q
                    ->whereHas('payments', fn ($p) => $p->where('needs_review', true)->whereNull('refunded_at'))
                    ->orWhere(fn (Builder $o) => $o->owedRefund()))),
            'all' => Tab::make('ทั้งหมด'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('ส่งออก CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn () => (bool) auth()->user()?->isAdmin())
                ->action(fn () => $this->export()),
        ];
    }

    /**
     * ผู้แข่งหนึ่งคนต่อหนึ่งแถว ตามตัวกรองและแท็บที่เลือกอยู่ เปิดใน Excel ภาษาไทยได้ (UTF-8 BOM)
     * มีข้อมูลสุขภาพและผู้ติดต่อฉุกเฉิน จึงให้ผู้ดูแลระบบส่งออกเท่านั้น
     */
    protected function export()
    {
        $entries = $this->getFilteredSortedTableQuery()->with(['race', 'category', 'athletes.consents', 'payments', 'user'])->get();
        $filename = 'race-entries-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($entries) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['งาน', 'เลขใบสมัคร', 'BIB', 'ประเภท', 'กลุ่มอายุ', 'ทีม', 'สถานะ', 'ยอด', 'ขั้นราคา', 'คนที่', 'ชื่อ', 'นามสกุล', 'ชื่อเล่น',
                'เพศ', 'วันเกิด', 'อายุ ณ วันแข่ง', 'อีเมล', 'มือถือ', 'วิ่ง 5 กม. (นาที)', 'ไซซ์เสื้อ', 'ผู้ติดต่อฉุกเฉิน', 'เบอร์ฉุกเฉิน', 'ข้อมูลสุขภาพ',
                'ยอมรับกติกา', 'แบบยินยอม', 'ผู้ปกครองที่เซ็น', 'รูปโปรไฟล์', 'ผู้สมัคร (บัญชีที่ชำระ)', 'อีเมลผู้สมัคร', 'เบอร์ผู้สมัคร', 'ชำระเมื่อ', 'ช่องทาง', 'เช็กอิน']);

            foreach ($entries as $e) {
                /** @var RaceEntry $e */
                $paid = $e->paidPayment();

                foreach ($e->athletes as $a) {
                    fputcsv($out, [
                        $e->race->title(), $e->reference, $e->bib, $e->category->name, $e->age_group, $e->team_name, $e->status->label(),
                        $e->amount, $e->price_tier, $a->position, $a->first_name, $a->last_name, $a->nickname,
                        $a->genderLabel(), $a->birth_date?->format('Y-m-d'), $a->ageOn($e->race->event_starts_at ?? now()),
                        $a->email, ThaiPhone::format($a->phone), $a->run_5k_minutes, $a->shirt_size, $a->emergency_name, ThaiPhone::format($a->emergency_phone), $a->medical_note,
                        $a->accepted_at ? 'ฉบับที่ '.$a->rules_version.' · '.$a->accepted_at->format('Y-m-d H:i').($a->acceptedByGuardian() ? ' (ผู้ปกครอง)' : '') : 'ยังไม่ยืนยัน',
                        ($c = $a->currentConsent()) ? $c->reference.' · '.$c->signed_at->format('Y-m-d H:i').($c->isPaper() ? ' (กระดาษ)' : '').($c->isInPerson() ? ' ('.$c->methodLabel().')' : '').($a->hasValidConsent($e) ? '' : ' · ต้องเซ็นใหม่') : 'ยังไม่เซ็น',
                        $c?->guardian_name ? $c->guardian_name.($c->relationshipLabel() ? ' ('.$c->relationshipLabel().')' : '') : '',
                        $a->photoUrl() ? url($a->photoUrl()) : '',
                        $e->user?->displayName(), $e->user?->email, ThaiPhone::format($e->user?->phone),
                        $paid?->paid_at?->format('Y-m-d H:i'), $paid?->methodLabel(), $e->checked_in_at?->format('Y-m-d H:i'),
                    ]);
                }
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
