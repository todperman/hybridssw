<?php

namespace App\Livewire\Race;

use App\Enums\RaceApplicationKind;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceApplication;
use App\Rules\ThaiPhone;
use App\Services\Races\RaceApplicationService;
use App\Support\RaceAthletePhoto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * หน้ารับสมัครช่างภาพ / ร้านค้าในงาน (เจ้าของงานขอ 16 ธ.ค. 2569)
 *
 * ทุกคนเปิดอ่านได้: สิ่งที่ได้ ค่าธรรมเนียม แบบบูธ ขั้นตอน และข้อตกลง
 * กรอกใบสมัครต้องมีบัญชี (บัญชีเดียวกับผู้แข่ง) ยังไม่ได้เข้าสู่ระบบ สร้างบัญชีหรือเข้าสู่ระบบแล้วกลับมาหน้านี้
 */
class ApplicationForm extends Component
{
    use WithFileUploads;

    public string $slug;

    public string $kind;

    public array $form = [];

    /** ช่างภาพ: รูปหน้าตรงสำหรับบัตร (บังคับ) · ร้านค้า: โลโก้หรือรูปหน้าร้าน (ไม่บังคับ) */
    public $photo = null;

    /** ร้านค้า: รูปสินค้าไม่เกิน 3 รูป */
    public array $gallery = [];

    public bool $acceptTerms = false;

    public ?string $error = null;

    public function mount(string $slug, string $kind): void
    {
        $this->slug = $slug;
        $this->kind = RaceApplicationKind::fromSlug($kind)->value;
        $race = $this->race;
        $user = Auth::user();

        if (! $user) {
            // สร้างบัญชีหรือเข้าสู่ระบบแล้วกลับมาหน้านี้
            session()->put('url.intended', $race->applicationUrl($this->kindEnum()));
        }

        $packages = $race->vendorPackages();
        $firstOpen = collect($packages)->first(fn ($p) => $race->packageRemaining($p['key']) !== 0);

        $this->form = [
            'first_name' => (string) $user?->first_name,
            'last_name' => (string) $user?->last_name,
            'nickname' => (string) $user?->nickname,
            'phone' => ThaiPhone::format($user?->phone) ?? '',
            'email' => (string) $user?->email,
            'line_id' => '',
            'business_name' => '',
            // ช่างภาพ
            'role' => 'photo',
            'drone' => false,
            'drone_reg' => '',
            'portfolio_url' => '',
            'social_url' => '',
            'sale_mode' => 'free',
            'sale_platform' => '',
            'equipment' => '',
            'experience' => '',
            // ร้านค้า
            'category' => '',
            'products' => '',
            'price_range' => '',
            'package_key' => $firstOpen['key'] ?? '',
            'units' => 1,
            'power_note' => '',
            'cooking' => false,
            'staff_count' => 2,
            'invoice_to' => '',
        ];
    }

    #[Computed]
    public function race(): Race
    {
        return Race::visible()->where('slug', $this->slug)->firstOrFail();
    }

    public function kindEnum(): RaceApplicationKind
    {
        return RaceApplicationKind::from($this->kind);
    }

    public function isVendor(): bool
    {
        return $this->kindEnum() === RaceApplicationKind::Vendor;
    }

    /** ใบที่ยังไม่จบของบัญชีนี้ (มีแล้วไม่ต้องกรอกซ้ำ) */
    #[Computed]
    public function existing(): ?RaceApplication
    {
        return Auth::check() ? app(RaceApplicationService::class)->openFor($this->race, $this->kindEnum(), Auth::user()) : null;
    }

    public function selectedPackage(): ?array
    {
        return $this->isVendor() ? $this->race->vendorPackage($this->form['package_key'] ?? null) : null;
    }

    /** ยอดที่ต้องชำระเมื่อผ่านการพิจารณา */
    public function total(): float
    {
        if (! $this->isVendor()) {
            return (float) $this->race->applicationSetting($this->kindEnum(), 'fee', 0);
        }

        $package = $this->selectedPackage();

        return $package ? $package['price'] * max(1, (int) ($this->form['units'] ?? 1)) : 0;
    }

    public function choosePackage(string $key): void
    {
        $package = $this->race->vendorPackage($key);

        if ($package && $this->race->packageRemaining($key) !== 0) {
            $this->form['package_key'] = $key;
            $this->form['units'] = min(max(1, (int) $this->form['units']), $package['max_units']);
            $this->resetValidation('form.package_key');
        }
    }

    public function updatedPhoto(): void
    {
        $this->validateOnly('photo', ['photo' => RaceAthletePhoto::rules()], RaceAthletePhoto::messages('photo'));
    }

    public function updatedGallery(): void
    {
        $this->gallery = array_values(array_slice($this->gallery, 0, 3));
        $this->validate(['gallery.*' => RaceAthletePhoto::rules()], $this->galleryMessages());
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->resetValidation('photo');
    }

    public function removeGallery(int $index): void
    {
        unset($this->gallery[$index]);
        $this->gallery = array_values($this->gallery);
    }

    public function submit(RaceApplicationService $applications): void
    {
        $this->error = null;

        if (! Auth::check()) {
            $this->redirectRoute('race.signup');

            return;
        }

        foreach (['portfolio_url', 'social_url'] as $key) {
            $this->form[$key] = $this->normalizeUrl($this->form[$key] ?? '');
        }

        $this->validate($this->rules(), $this->messages(), $this->attributes());

        try {
            $application = $applications->submit($this->race, $this->kindEnum(), Auth::user(), $this->form, $this->photo, $this->isVendor() ? $this->gallery : []);
        } catch (RaceException|\RuntimeException $e) {
            $this->error = $e->getMessage();
            $this->js('document.getElementById("apply-form")?.scrollIntoView({ behavior: "smooth" })');

            return;
        }

        session()->flash('race_success', 'ส่งใบสมัครแล้ว เราส่งอีเมลยืนยันไปที่ '.$application->email.' ทีมงานจะแจ้งผลการพิจารณาทางอีเมล');
        $this->redirectRoute('race.application', $application->reference);
    }

    protected function rules(): array
    {
        $common = [
            'form.first_name' => ['required', 'string', 'max:120'],
            'form.last_name' => ['required', 'string', 'max:120'],
            'form.nickname' => ['nullable', 'string', 'max:60'],
            'form.phone' => ['required', 'string', 'max:30', new ThaiPhone],
            'form.email' => ['required', 'email:rfc,filter', 'max:255'],
            'form.line_id' => ['nullable', 'string', 'max:60'],
            'form.social_url' => ['nullable', 'url', 'max:255'],
            'acceptTerms' => ['accepted'],
        ];

        if (! $this->isVendor()) {
            return $common + [
                'form.business_name' => ['nullable', 'string', 'max:160'],
                'form.role' => ['required', Rule::in(['photo', 'video', 'both'])],
                'form.drone' => ['boolean'],
                'form.drone_reg' => ['nullable', 'required_if:form.drone,true', 'string', 'max:60'],
                'form.portfolio_url' => ['required', 'url', 'max:255'],
                'form.sale_mode' => ['required', Rule::in(['free', 'sell', 'both'])],
                'form.sale_platform' => ['nullable', Rule::requiredIf(fn () => in_array($this->form['sale_mode'] ?? null, ['sell', 'both'], true)), 'string', 'max:160'],
                'form.equipment' => ['nullable', 'string', 'max:300'],
                'form.experience' => ['nullable', 'string', 'max:600'],
                'photo' => array_merge(['required'], array_slice(RaceAthletePhoto::rules(), 1)),
            ];
        }

        $package = $this->selectedPackage();

        return $common + [
            'form.business_name' => ['required', 'string', 'max:160'],
            'form.category' => ['required', Rule::in($this->race->vendorCategories())],
            'form.products' => ['required', 'string', 'max:600'],
            'form.price_range' => ['nullable', 'string', 'max:120'],
            'form.package_key' => ['required', Rule::in(array_column($this->race->vendorPackages(), 'key'))],
            'form.units' => ['required', 'integer', 'min:1', 'max:'.($package['max_units'] ?? 1)],
            'form.power_note' => ['nullable', 'string', 'max:300'],
            'form.cooking' => ['boolean'],
            'form.staff_count' => ['required', 'integer', 'min:1', 'max:20'],
            'form.invoice_to' => ['nullable', 'string', 'max:400'],
            'photo' => RaceAthletePhoto::rules(),
            'gallery' => ['array', 'max:3'],
            'gallery.*' => RaceAthletePhoto::rules(),
        ];
    }

    protected function messages(): array
    {
        return RaceAthletePhoto::messages('photo') + $this->galleryMessages() + [
            'photo.required' => 'ใส่รูปหน้าตรงของคุณ ใช้ทำบัตรช่างภาพ',
            'acceptTerms.accepted' => 'อ่านและยอมรับข้อตกลงก่อนส่งใบสมัคร',
            'form.drone_reg.required_if' => 'บินโดรนต้องใส่เลขทะเบียนโดรน',
            'form.sale_platform.required' => 'บอกช่องทางที่จะขายภาพ',
            'form.portfolio_url.required' => 'ใส่ลิงก์ผลงาน เช่น อัลบั้มงานวิ่งที่เคยถ่าย',
            'form.portfolio_url.url' => 'ลิงก์ไม่ถูกต้อง',
            'form.social_url.url' => 'ลิงก์ไม่ถูกต้อง',
            'form.business_name.required' => 'ใส่ชื่อร้าน',
            'form.category.required' => 'เลือกประเภทสินค้า',
            'form.products.required' => 'บอกสินค้าที่จะขาย',
            'form.package_key.required' => 'เลือกแบบบูธ',
            'form.units.max' => 'แบบบูธนี้ขอได้ไม่เกิน :max บูธต่อร้าน',
        ];
    }

    protected function galleryMessages(): array
    {
        return collect(RaceAthletePhoto::messages('gallery.*'))->all() + ['gallery.max' => 'รูปสินค้าไม่เกิน 3 รูป'];
    }

    protected function attributes(): array
    {
        return [
            'form.first_name' => 'ชื่อ', 'form.last_name' => 'นามสกุล', 'form.phone' => 'เบอร์มือถือ', 'form.email' => 'อีเมล',
            'form.staff_count' => 'จำนวนคนในร้าน', 'form.units' => 'จำนวนบูธ', 'form.products' => 'สินค้า',
        ];
    }

    /** ผู้ใช้มักพิมพ์ facebook.com/... ไม่มี https:// */
    protected function normalizeUrl(?string $url): string
    {
        $url = trim((string) $url);

        return $url !== '' && ! preg_match('~^https?://~i', $url) ? 'https://'.ltrim($url, '/') : $url;
    }

    public function render()
    {
        $race = $this->race;
        $kind = $this->kindEnum();

        return view('livewire.race.application-form', [
            'race' => $race,
            'kindEnum' => $kind,
            'state' => $race->applicationState($kind),
            'settings' => $race->applicationSettings($kind),
            'closesAt' => $race->applicationsCloseAt($kind),
        ])->layout('layouts.race', [
            'race' => $race,
            'title' => 'สมัคร'.$kind->label().' · '.$race->title(),
            'description' => $race->applicationSetting($kind, 'intro'),
        ]);
    }
}
