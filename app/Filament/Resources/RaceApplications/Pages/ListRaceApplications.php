<?php

namespace App\Filament\Resources\RaceApplications\Pages;

use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Filament\Concerns\HasFullWidthTable;
use App\Filament\Resources\RaceApplications\RaceApplicationResource;
use App\Models\RaceApplication;
use App\Rules\ThaiPhone;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListRaceApplications extends ListRecords
{
    use HasFullWidthTable;

    protected static string $resource = RaceApplicationResource::class;

    public function getTabs(): array
    {
        // Filament ส่งค่าเข้า closure ตามชื่อพารามิเตอร์ ต้องชื่อ $query เท่านั้น
        return [
            'review' => Tab::make('รอพิจารณา')
                ->badge(fn () => RaceApplication::where('status', RaceApplicationStatus::Submitted->value)->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', [RaceApplicationStatus::Submitted->value, RaceApplicationStatus::Waitlisted->value])),
            'approved' => Tab::make('อนุมัติแล้ว')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', RaceApplicationStatus::holding())),
            'photographers' => Tab::make('ช่างภาพ')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('kind', RaceApplicationKind::Photographer->value)),
            'vendors' => Tab::make('ร้านค้า')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('kind', RaceApplicationKind::Vendor->value)),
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

    /** หนึ่งใบต่อหนึ่งแถว ตามตัวกรองและแท็บที่เลือก เปิดใน Excel ภาษาไทยได้ (UTF-8 BOM) */
    protected function export()
    {
        $rows = $this->getFilteredSortedTableQuery()->with(['race', 'payments'])->get();
        $filename = 'race-applications-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['งาน', 'เลขใบสมัคร', 'ประเภท', 'สถานะ', 'ชื่อร้าน/เพจ', 'ชื่อ', 'นามสกุล', 'ชื่อเล่น', 'มือถือ', 'อีเมล', 'LINE',
                'แบบบูธ', 'จำนวน', 'ยอด', 'ชำระเมื่อ', 'ช่องทาง', 'เลขบูธ/ช่างภาพ', 'ประเภทสินค้า', 'สินค้า', 'คนในร้าน', 'ไฟฟ้า', 'ใช้แก๊ส/เตา', 'ใบเสร็จในนาม',
                'ถ่าย', 'โดรน', 'ทะเบียนโดรน', 'ผลงาน', 'การขายภาพ', 'ช่องทางขาย', 'เพจ', 'ข้อความถึงผู้สมัคร', 'หมายเหตุทีมงาน', 'สมัครเมื่อ', 'เช็กอิน']);

            foreach ($rows as $a) {
                /** @var RaceApplication $a */
                $paid = $a->paidPayment();
                fputcsv($out, [
                    $a->race->title(), $a->reference, $a->kind->label(), $a->status->label(), $a->business_name, $a->first_name, $a->last_name, $a->nickname,
                    ThaiPhone::format($a->phone), $a->email, $a->line_id, $a->package_name, $a->units, $a->amount,
                    $paid?->paid_at?->format('Y-m-d H:i'), $paid?->methodLabel(), $a->slot_label,
                    $a->detail('category'), $a->detail('products'), $a->detail('staff_count'), $a->detail('power_note'), $a->detail('cooking') ? 'ใช่' : '', $a->detail('invoice_to'),
                    $a->detail('role'), $a->detail('drone') ? 'ใช่' : '', $a->detail('drone_reg'), $a->detail('portfolio_url'), $a->detail('sale_mode'), $a->detail('sale_platform'), $a->detail('social_url'),
                    $a->message, $a->admin_note, $a->created_at->format('Y-m-d H:i'), $a->checked_in_at?->format('Y-m-d H:i'),
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
