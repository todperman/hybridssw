<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use App\Support\SiteInfo;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * ข้อมูลผู้ให้บริการและข้อความนโยบายบนหน้าสาธารณะ (ข้อกำหนดร้านค้าของ Omise)
 * ช่องว่างใช้ค่าจากสาขา นโยบายเว้นว่าง/ไม่แก้ = ใช้ข้อความมาตรฐานที่ดึงตัวเลขจริงจากการตั้งค่า
 */
class SiteSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|\UnitEnum|null $navigationGroup = 'ตั้งค่าระบบ';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'ข้อมูลเว็บไซต์และนโยบาย';

    protected static ?string $title = 'ข้อมูลเว็บไซต์และนโยบาย';

    protected static ?string $slug = 'site-settings';

    protected string $view = 'filament.pages.site-settings';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(): void
    {
        $raw = SiteInfo::raw();
        $fill = [];

        foreach (SiteInfo::FIELDS as $f) {
            $fill[$f] = $raw[$f] ?? '';
        }

        foreach (array_keys(SiteInfo::POLICIES) as $k) {
            $fill['policy_'.$k] = SiteInfo::policySource($k);
        }

        $this->form->fill($fill);
    }

    public function form(Schema $schema): Schema
    {
        $c = SiteInfo::contact();

        return $schema
            ->statePath('data')
            ->components([
                Section::make('ข้อมูลผู้ให้บริการ')
                    ->description('แสดงที่หน้า "ติดต่อเรา" ท้ายทุกหน้าสาธารณะ และในนโยบาย ผู้ตรวจของผู้ให้บริการรับชำระเงินต้องเห็นชื่อ ที่อยู่ เบอร์ และอีเมลครบ ช่องที่เว้นว่างใช้ข้อมูลของสาขา')
                    ->columns(['default' => 1, 'lg' => 2])
                    ->schema([
                        TextInput::make('business_name')->label('ชื่อร้าน/บริการ')->placeholder($c['business_name'])->maxLength(150),
                        TextInput::make('legal_name')->label('ชื่อผู้ประกอบการ/นิติบุคคล (ตามที่จดทะเบียนกับ Omise)')->placeholder('เช่น บริษัท … จำกัด')->maxLength(200),
                        TextInput::make('tax_id')->label('เลขประจำตัวผู้เสียภาษี (ถ้ามี)')->maxLength(20),
                        TextInput::make('phone')->label('เบอร์โทร')->placeholder($c['phone'] ?? '')->helperText('หลายเบอร์คั่นด้วย "หรือ" เช่น 1254 หรือ 056-008-800')->maxLength(80),
                        TextInput::make('email')->label('อีเมลติดต่อ')->email()->placeholder($c['email'] ?? '')->maxLength(150),
                        TextInput::make('line_id')->label('LINE ID (ถ้ามี)')->maxLength(60),
                        Textarea::make('address')->label('ที่อยู่')->rows(2)->placeholder($c['address'] ?? '')->columnSpanFull(),
                        TextInput::make('map_url')->label('ลิงก์แผนที่ (ไม่บังคับ)')->url()->placeholder('https://maps.google.com/…')->maxLength(300),
                        TextInput::make('hours_note')->label('หมายเหตุเวลาเปิด (ไม่บังคับ)')->placeholder('เช่น ปิดวันหยุดนักขัตฤกษ์')->maxLength(200),
                    ]),

                Tabs::make('policies')
                    ->tabs(collect(SiteInfo::POLICIES)->map(fn ($label, $key) => Tab::make($label)->schema([
                        MarkdownEditor::make('policy_'.$key)
                            ->hiddenLabel()
                            ->toolbarButtons(['bold', 'bulletList', 'orderedList', 'heading', 'link', 'undo', 'redo'])
                            ->helperText(SiteInfo::tokenHelp().' · ลบทั้งหมดแล้วบันทึก = กลับไปใช้ข้อความมาตรฐาน'),
                    ]))->values()->all())
                    ->columnSpanFull(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('view')->label('ดูหน้าเว็บ')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')->url(route('public.services'), shouldOpenInNewTab: true),
        ];
    }

    public function save(): void
    {
        $changed = SiteInfo::save($this->form->getState());

        AuditLog::record('site.settings_changed', auth()->user(), null, ['changed' => $changed], null, auth()->user());

        $this->mount();

        $missing = SiteInfo::missing();

        Notification::make()
            ->title('บันทึกแล้ว')
            ->body($missing ? 'ยังขาด: '.implode(', ', $missing).' (ผู้ตรวจต้องเห็นครบ)' : 'ข้อมูลครบสำหรับการตรวจร้านค้า')
            ->{$missing ? 'warning' : 'success'}()
            ->send();
    }

    public function missingItems(): array
    {
        return SiteInfo::missing();
    }
}
