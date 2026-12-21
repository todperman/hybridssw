<?php

namespace App\Livewire\Race;

use App\Enums\RaceStatus;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceConsent;
use App\Models\RaceCoupon;
use App\Models\RaceEntry;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceAthleteForm;
use App\Support\RaceAthletePhoto;
use App\Support\RaceConsentForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * สมัครแข่ง 3 ขั้น: เลือกประเภท → ข้อมูลผู้แข่ง → อ่านกติกา เซ็นแบบรับทราบความเสี่ยง แล้วไปหน้าชำระเงิน
 *
 * แบบรับทราบความเสี่ยง (ถ้างานตั้งไว้): ผู้สมัครที่ลงแข่งเองเซ็นของตัวเองที่นี่ ประเภทเด็กผู้ปกครองเซ็นแทนเด็กทุกคน
 * คู่หรือคนที่ถูกสมัครให้เซ็นเองผ่านลิงก์ (ระบบส่งให้ทันทีหลังยืนยัน) ทุกคนต้องอ่านจนจบก่อนเซ็น
 *
 * ผู้สมัครเลือกได้ว่าลงแข่งเอง หรือสมัครให้คนอื่น (เพื่อน ครอบครัว ลูกทีม) ประเภทคู่ต้องกรอกครบทั้งสองคน
 * ประเภทเด็ก ผู้สมัครคือผู้ปกครอง ยอมรับกติกาแทนเด็ก
 * ข้อมูลของผู้สมัครเติมให้จากบัญชีและใบสมัครครั้งก่อน งานครั้งถัดไปจึงกรอกน้อยลงมาก
 * ราคา ที่ว่าง และส่วนลดในหน้านี้เป็นแค่ตัวแสดง ของจริงคำนวณใหม่ใน RaceRegistrationService ตอนบันทึก
 */
class Registration extends Component
{
    use WithFileUploads;

    public string $slug;

    #[Url(as: 'category')]
    public ?int $categoryId = null;

    public int $step = 1;

    /** @var array<int, array<string, mixed>> */
    public array $athletes = [];

    /** รูปโปรไฟล์ของผู้แข่งแต่ละคน (ไม่บังคับ) ใช้แสดงบนจอในสนามวันแข่ง */
    public array $photos = [];

    public string $teamName = '';

    public string $couponCode = '';

    /** โค้ดจากลิงก์หรือ QR บนบัตร (?code=) ใส่ให้ในช่องโค้ดตั้งแต่เปิดหน้า */
    #[Url(as: 'code')]
    public ?string $linkCode = null;

    public ?string $appliedCoupon = null;

    public ?string $couponError = null;

    public bool $acceptRules = false;

    public bool $acceptWaiver = false;

    /** ผู้ปกครองยืนยันว่ามีอำนาจปกครองและยินยอมแทนเด็ก (เฉพาะประเภทเด็ก) */
    public bool $acceptGuardian = false;

    /** เลื่อนอ่านกติกาจนจบแล้ว (ต้องอ่านก่อนติ๊กยอมรับ) */
    public bool $rulesRead = false;

    /** แบบรับทราบความเสี่ยงที่เซ็นในหน้านี้ ตามลำดับผู้แข่ง (เฉพาะคนที่เซ็นที่นี่ ดู signers()) */
    public array $consents = [];

    /** ลำดับผู้แข่งที่อยู่ด้วยกันและเซ็นเองบนเครื่องนี้เลย แทนการเปิดลิงก์บนมือถือของตัวเอง (ไม่ต้องมีบัญชี) */
    public array $inPerson = [];

    /** ผู้สมัครลงแข่งเองเป็นคนที่ 1 (false = สมัครให้คนอื่นทั้งหมด) */
    public bool $forMe = true;

    public ?string $error = null;

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $race = $this->race;

        $this->forMe = true;
        $this->athletes = [$this->prefill(), $this->blankAthlete()];

        if (filled($this->linkCode)) {
            $this->linkCode = RaceCoupon::normalize($this->linkCode);
            $this->couponCode = $this->linkCode;
            $this->appliedCoupon = $this->linkCode;
        }

        if ($this->categoryId && ($c = $this->categories->firstWhere('id', $this->categoryId)) && ! $c->isFull()) {
            $this->step = 2;
            $this->applyCategoryDefaults($c);
        } else {
            $this->categoryId = null;
        }
    }

    #[Computed]
    public function race(): Race
    {
        $race = Race::where('slug', $this->slug)->firstOrFail();

        if ($race->status === RaceStatus::Draft) {
            abort_unless(Auth::user()?->role?->canAccessAdminPanel(), 404);
        }

        return $race;
    }

    /** ใบที่สมัครไว้แต่ยังไม่เสร็จ (รอเซ็นหรือรอชำระ) แสดงเตือนด้านบน สมัครใบใหม่ต่อได้ถึงจำนวนที่กำหนด */
    #[Computed]
    public function unpaidEntries()
    {
        return $this->race->unpaidEntriesBy(Auth::user());
    }

    /**
     * ใบที่บัญชีนี้ลงแข่งแบบเดียวกับประเภทที่เลือกอยู่แล้ว (ลงได้อย่างละหนึ่งใบ: เดี่ยวหนึ่ง คู่หนึ่ง)
     * ลงแบบนี้ไว้แล้วยังสมัครให้คนอื่นได้ ยังไม่เลือกประเภท = null
     */
    #[Computed]
    public function alreadyRacing(): ?RaceEntry
    {
        return $this->category && ! $this->category->requiresGuardian()
            ? $this->race->athleteEntryFor(Auth::user(), team: $this->category->isTeam())
            : null;
    }

    /** ผู้สมัครลงแข่งเองในใบนี้จริงหรือไม่ หลังหักเงื่อนไขประเภทเด็กและการมีใบอยู่แล้ว */
    public function registrantRaces(): bool
    {
        return $this->forMe && ! $this->alreadyRacing && ! $this->category?->requiresGuardian();
    }

    public function guardianMode(): bool
    {
        return (bool) $this->category?->requiresGuardian();
    }

    /**
     * ผู้แข่งที่เซ็นแบบยินยอมในหน้านี้ [ลำดับ => ใครต้องเซ็น] ผู้สมัครเอง หรือเด็กทุกคน (ผู้ปกครองเซ็นแทน)
     * คนอื่นเซ็นเองผ่านลิงก์
     *
     * @return array<int, string>
     */
    public function signers(): array
    {
        if (! $this->race->consentEnabled() || ! $this->category) {
            return [];
        }

        $signers = [];

        foreach (array_slice($this->athletes, 0, $this->teamSize()) as $i => $a) {
            if ($this->guardianMode() || ($this->registrantRaces() && $i === 0) || $this->signsHere($i)) {
                $signers[$i] = RaceAthlete::requirementFor($this->guardianMode(), $this->birthDate($a));
            }
        }

        return $signers;
    }

    /** ผู้แข่งคนนี้ (ไม่ใช่ผู้สมัคร) เลือกเซ็นเองบนเครื่องนี้ */
    public function signsHere(int $i): bool
    {
        return in_array($i, $this->inPerson, true)
            && $i < $this->teamSize()
            && ! $this->guardianMode()
            && ! ($this->registrantRaces() && $i === 0);
    }

    /** คู่หรือคนที่สมัครให้อยู่ด้วยกัน: เซ็นบนเครื่องนี้เลย ไม่ต้องสร้างบัญชีหรือเปิดลิงก์ */
    public function signHere(int $i): void
    {
        if (! in_array($i, $this->linkSigners(), true)) {
            return;
        }

        $this->inPerson[] = $i;
        $this->prepareConsents();
        $this->js('document.getElementById("consent-consents-'.$i.'")?.scrollIntoView({ behavior: "smooth", block: "start" })');
    }

    /** เปลี่ยนใจ: ให้คนนี้เซ็นเองผ่านลิงก์บนมือถือของตัวเองแทน */
    public function signByLink(int $i): void
    {
        $this->inPerson = array_values(array_diff($this->inPerson, [$i]));
        unset($this->consents[$i]);
        $this->resetValidation('consents.'.$i.'.*');
    }

    /** @return array<int, int> ผู้แข่งที่ต้องเซ็นเองผ่านลิงก์ (ลำดับ) */
    public function linkSigners(): array
    {
        if (! $this->race->consentEnabled() || ! $this->category) {
            return [];
        }

        return array_values(array_diff(range(0, $this->teamSize() - 1), array_keys($this->signers())));
    }

    /** ใบที่ 2 ของประเภทเด็กใช้ผู้ปกครองคนเดียวกับใบแรกได้ */
    public function sharesGuardian(int $i): bool
    {
        return $i > 0 && $this->guardianMode() && ! empty($this->consents[$i]['same_as_first']);
    }

    /** เตรียมฟอร์มแบบยินยอมของคนที่เซ็นที่นี่ (เก็บค่าที่กรอกไว้แล้ว ประเภทเด็กเติมชื่อผู้ปกครองจากบัญชี) */
    protected function prepareConsents(): void
    {
        $user = Auth::user();
        $prepared = [];

        foreach ($this->signers() as $i => $requirement) {
            $form = array_merge(RaceConsentForm::blank(), $this->consents[$i] ?? []);

            if ($requirement === RaceConsent::GUARDIAN && blank($form['guardian_name'])) {
                $form['guardian_name'] = trim($user->first_name.' '.$user->last_name);
                $form['guardian_phone'] = (string) $user->phone;
            }

            $prepared[$i] = $form;
        }

        $this->consents = $prepared;
    }

    /** ค่าที่ส่งเข้า service: ใบที่ใช้ผู้ปกครองคนเดียวกับใบแรก คัดลอกข้อมูลและลายเซ็นผู้ปกครองมา */
    protected function consentPayload(): array
    {
        $payload = [];

        foreach ($this->signers() as $i => $requirement) {
            $form = $this->consents[$i] ?? [];

            if ($this->sharesGuardian($i)) {
                $first = $this->consents[0] ?? [];
                $form = array_merge($form, array_intersect_key($first, array_flip(['guardian_name', 'guardian_relationship', 'guardian_phone', 'guardian_agree', 'guardian_signature'])));
            }

            $payload[$i] = $form;
        }

        return $payload;
    }

    /** กฎตรวจแบบยินยอมทุกใบในหน้านี้ */
    protected function consentRules(): array
    {
        $rules = [];

        foreach ($this->signers() as $i => $requirement) {
            $a = $this->athletes[$i];
            $name = trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? ''));
            $set = RaceConsentForm::rules('consents.'.$i, $requirement, $name);

            if ($this->sharesGuardian($i)) {
                $set = array_filter($set, fn ($key) => ! str_contains($key, '.guardian_'), ARRAY_FILTER_USE_KEY);
            }

            $rules += $set + ($this->signsHere($i) ? RaceConsentForm::inPersonRules('consents.'.$i) : []);
        }

        return $rules;
    }

    protected function consentMessages(): array
    {
        return RaceConsentForm::messages('consents.0') + RaceConsentForm::messages('consents.1')
            + RaceConsentForm::inPersonMessages('consents.0', (string) ($this->athletes[0]['first_name'] ?? ''))
            + RaceConsentForm::inPersonMessages('consents.1', (string) ($this->athletes[1]['first_name'] ?? ''));
    }

    /** เลือกว่าลงแข่งเองหรือสมัครให้คนอื่น สลับแล้วเติม/ล้างข้อมูลคนที่ 1 ให้ แต่ไม่ลบสิ่งที่พิมพ์ไว้เอง */
    public function setForMe(bool $forMe): void
    {
        if ($forMe && $this->alreadyRacing) {
            return;
        }

        $mine = $this->prefill();
        $first = $this->athletes[0] ?? $this->blankAthlete();

        if ($forMe && ! $this->forMe) {
            $this->athletes[0] = $this->isBlank($first) ? $mine : array_merge($first, array_intersect_key($mine, array_flip(['first_name', 'last_name', 'email', 'phone'])));
        } elseif (! $forMe && $this->forMe && $this->isMine($first)) {
            $this->athletes[0] = $this->blankAthlete();
        }

        $this->forMe = $forMe;
        $this->resetValidation();
    }

    protected function isBlank(array $a): bool
    {
        return blank($a['first_name'] ?? null) && blank($a['last_name'] ?? null) && blank($a['email'] ?? null);
    }

    /** ข้อมูลคนที่ 1 ยังเป็นของเจ้าของบัญชี (ยังไม่ได้แก้ชื่อหรืออีเมลเป็นคนอื่น) */
    protected function isMine(array $a): bool
    {
        return strcasecmp((string) ($a['email'] ?? ''), (string) Auth::user()->email) === 0;
    }

    #[Computed]
    public function categories()
    {
        return $this->race->categories()->where('is_active', true)->get();
    }

    #[Computed]
    public function category(): ?RaceCategory
    {
        return $this->categoryId ? $this->categories->firstWhere('id', $this->categoryId) : null;
    }

    /** กลุ่มอายุที่จะได้ จากวันเกิดที่กรอก ณ วันแข่ง (แสดงในขั้นยืนยัน) เช่น "30–39 ปี" */
    public function ageGroupPreview(): ?string
    {
        if (! $this->category?->age_grouped || ! $this->race->ageGroupList()) {
            return null;
        }

        $day = ($this->race->event_starts_at ?? now())->copy()->startOfDay();
        $ages = collect($this->athletes)->take($this->category->team_size)->map(function (array $a) use ($day) {
            $date = RaceAthleteForm::birthDate($a);

            return $date ? (int) floor(Carbon::parse($date)->diffInYears($day, false)) : null;
        })->all();

        return Race::ageGroupText($this->race->ageGroupFor($this->race->teamAgeFor($ages)));
    }

    /** ราคาที่แสดงในขั้นยืนยัน (โค้ดที่ใช้ไม่ได้แล้วจะถูกถอดออกพร้อมบอกเหตุผล) */
    #[Computed]
    public function quote(): ?array
    {
        if (! $this->category) {
            return null;
        }

        try {
            return app(RaceRegistrationService::class)->quote($this->category, $this->appliedCoupon);
        } catch (RaceException $e) {
            $this->couponError = $e->getMessage();
            $this->appliedCoupon = null;

            return app(RaceRegistrationService::class)->quote($this->category);
        }
    }

    public function teamSize(): int
    {
        return $this->category?->team_size ?? 1;
    }

    public function chooseCategory(int $id): void
    {
        $this->error = null;
        $category = $this->categories->firstWhere('id', $id);

        if (! $category) {
            return;
        }

        if ($category->isFull()) {
            $this->error = 'ประเภท '.$category->name.' เต็มแล้ว';

            return;
        }

        $this->categoryId = $id;
        $this->step = 2;
        unset($this->category, $this->quote, $this->alreadyRacing);

        $this->applyCategoryDefaults($category);
        $this->toTop();
    }

    /** ประเภทเด็ก: ผู้สมัครเป็นผู้ปกครอง ล้างข้อมูลของผู้สมัครออกจากช่องผู้แข่ง และเติมผู้ปกครองเป็นผู้ติดต่อ */
    protected function applyCategoryDefaults(RaceCategory $category): void
    {
        if ($category->requiresGuardian()) {
            $user = Auth::user();

            foreach ([0, 1] as $i) {
                if ($this->isMine($this->athletes[$i])) {
                    $this->athletes[$i] = $this->blankAthlete();
                }

                if (blank($this->athletes[$i]['emergency_name'])) {
                    $this->athletes[$i]['emergency_name'] = trim($user->first_name.' '.$user->last_name);
                    $this->athletes[$i]['emergency_phone'] = (string) $user->phone;
                }
            }
        } elseif ($this->alreadyRacing) {
            // ลงแบบนี้ไว้แล้ว: ใบนี้สมัครให้คนอื่น ล้างข้อมูลของตัวเองออกจากคนที่ 1
            if ($this->isMine($this->athletes[0])) {
                $this->athletes[0] = $this->blankAthlete();
            }

            $this->forMe = false;
        } elseif ($this->isBlank($this->athletes[0])) {
            // ยังไม่ได้ลงแบบนี้: เริ่มจากลงแข่งเอง (เช่น ลงเดี่ยวไว้แล้ว มาสมัครคู่ของตัวเอง)
            $this->forMe = true;
            $this->athletes[0] = $this->prefill();
        }
    }

    public function updatedPhotos(mixed $value, string $key): void
    {
        $this->validate(['photos.'.$key => RaceAthletePhoto::rules()], RaceAthletePhoto::messages('photos.'.$key));
    }

    public function removePhoto(int $i): void
    {
        unset($this->photos[$i]);
        $this->resetValidation('photos.'.$i);
    }

    public function toConfirm(): void
    {
        $this->error = null;

        if (! $this->category) {
            $this->step = 1;

            return;
        }

        $this->validate($this->rules(), $this->photoMessages(), $this->attributeNames());

        // ผู้แข่งที่ลงแบบเดียวกันในใบอื่นของงานนี้แล้ว บอกที่ช่องอีเมลตั้งแต่ขั้นนี้ ไม่ใช่หลังอ่านและเซ็นจนจบในขั้นถัดไป
        $service = app(RaceRegistrationService::class);
        $format = RaceRegistrationService::formatName($this->category);
        $clashes = $service->emailClashes($this->race, array_slice($this->athletes, 0, $this->teamSize()), category: $this->category);

        foreach ($clashes as $i => $email) {
            $this->addError('athletes.'.$i.'.email', 'อีเมลนี้ลงแข่ง'.$format.'ของงานนี้ไว้แล้ว ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง)');
        }

        if ($clashes) {
            $this->error = (count($clashes) > 1 ? 'ผู้แข่ง '.count($clashes).' คน' : 'ผู้แข่ง '.$this->nameOf(array_key_first($clashes))).' ลงแข่ง'.$format.'ของงานนี้ไว้แล้ว '
                .'คนหนึ่งลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง) เปลี่ยนเป็นคนอื่น หรือเลือกประเภทอีกแบบ';
            $this->toTop();

            return;
        }

        try {
            $service->assertTeam($this->race, $this->category, $this->team());
        } catch (RaceException $e) {
            $this->error = $e->getMessage();
            $this->toTop();

            return;
        }

        $this->prepareConsents();
        $this->step = 3;
        $this->toTop();
    }

    public function back(int $step): void
    {
        $this->error = null;
        $this->step = max(1, min($step, $this->step));
        $this->toTop();
    }

    /** เปลี่ยนขั้นแล้วเลื่อนกลับขึ้นบนสุด ไม่งั้นผู้สมัครจะค้างอยู่ท้ายหน้าของขั้นใหม่ */
    protected function toTop(): void
    {
        $this->js('window.scrollTo({ top: 0, behavior: "smooth" })');
    }

    /** ลองโค้ดผิดได้กี่ครั้งต่อ 10 นาที กันการสุ่มเดาโค้ดฟรี */
    public const COUPON_ATTEMPTS = 10;

    public function applyCoupon(): void
    {
        $this->couponError = null;
        $code = trim($this->couponCode);

        if ($code === '' || ! $this->category) {
            return;
        }

        $key = 'race-coupon:'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, self::COUPON_ATTEMPTS)) {
            $this->couponError = 'ลองโค้ดไม่ถูกหลายครั้งเกินไป รออีก '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' นาทีแล้วลองใหม่';

            return;
        }

        try {
            app(RaceRegistrationService::class)->quote($this->category, $code);
            $this->appliedCoupon = $code;
        } catch (RaceException $e) {
            RateLimiter::hit($key, 600);
            $this->couponError = $e->getMessage();
        }

        unset($this->quote);
    }

    public function removeCoupon(): void
    {
        $this->appliedCoupon = null;
        $this->couponCode = '';
        $this->couponError = null;
        $this->linkCode = null;
        unset($this->quote, $this->linkCoupon);
    }

    /**
     * โค้ดที่มากับลิงก์ บอกตั้งแต่ขั้นเลือกประเภทว่าใช้ได้หรือไม่ (ตรวจกับประเภทจริงอีกครั้งในขั้นยืนยัน)
     *
     * @return array{code: string, ok: bool, text: string}|null
     */
    #[Computed]
    public function linkCoupon(): ?array
    {
        if (blank($this->linkCode)) {
            return null;
        }

        $coupon = RaceCoupon::findByCode($this->linkCode);
        $code = $coupon?->code ?? $this->linkCode;

        return match (true) {
            ! $coupon => ['code' => $code, 'ok' => false, 'text' => 'ไม่พบโค้ดนี้ ตรวจโค้ดบนบัตรอีกครั้ง หรือสมัครแบบไม่ใช้โค้ด'],
            $coupon->race_id !== null && $coupon->race_id !== $this->race->id => ['code' => $code, 'ok' => false, 'text' => 'โค้ดนี้ใช้กับงานแข่งครั้งนี้ไม่ได้'],
            ! $coupon->isLive() => ['code' => $code, 'ok' => false, 'text' => 'โค้ดนี้หมดอายุหรือยังไม่เปิดใช้'],
            $coupon->max_uses !== null && $coupon->usedCount() >= $coupon->max_uses => ['code' => $code, 'ok' => false, 'text' => 'โค้ดนี้ถูกใช้ไปแล้ว'],
            default => ['code' => $code, 'ok' => true, 'text' => ($coupon->type === RaceCoupon::TYPE_PERCENT && (float) $coupon->value >= 100
                ? 'สมัครฟรี 1 ใบ ระบบใส่โค้ดให้แล้ว เลือกประเภทแล้วกรอกข้อมูลได้เลย'
                : $coupon->discountLabel().' ระบบใส่โค้ดให้แล้ว หักในขั้นยืนยัน')
                .(filled($coupon->category_ids) ? ' · ใช้ได้กับ '.RaceCategory::whereIn('id', $coupon->category_ids)->orderBy('sort_order')->pluck('name')->implode(', ') : '')],
        };
    }

    public function submit(RaceRegistrationService $service): void
    {
        $this->error = null;
        $consent = $this->race->consentEnabled();

        if ($consent) {
            // ต้องอ่านกติกาจนจบ และทุกคนที่เซ็นที่นี่ต้องอ่านแบบจนจบ ติ๊กยอมรับ และเซ็นครบ
            $this->prepareConsents();

            // ปุ่มอยู่ท้ายหน้า ช่องที่ยังไม่ครบอาจอยู่สูงขึ้นไป ปุ่มเลื่อนไปหาข้อความผิดพลาดแรกให้เอง (ดู registration-consent)
            $this->validate(['rulesRead' => ['accepted'], 'acceptRules' => ['accepted']] + $this->consentRules(), [
                'rulesRead.accepted' => 'เลื่อนอ่านกติกาให้จบก่อน แล้วติ๊กยอมรับ',
                'acceptRules.accepted' => 'กรุณาอ่านและยอมรับกติกาการแข่งขัน',
            ] + $this->consentMessages(), RaceConsentForm::names('consents.0') + RaceConsentForm::names('consents.1'));
        } else {
            // สมัครให้ผู้ใหญ่คนอื่นทั้งหมด: ผู้แข่งรับรองสุขภาพของตัวเองผ่านลิงก์ ผู้สมัครยอมรับแค่กติกาและนโยบาย
            $waiver = $this->registrantRaces() || $this->guardianMode();

            $this->validate(['acceptRules' => ['accepted']]
                + ($waiver ? ['acceptWaiver' => ['accepted']] : [])
                + ($this->guardianMode() ? ['acceptGuardian' => ['accepted']] : []), [
                    'acceptRules.accepted' => 'กรุณาอ่านและยอมรับกติกาการแข่งขัน',
                    'acceptWaiver.accepted' => 'กรุณายืนยันการรับรองสุขภาพและความเสี่ยง',
                    'acceptGuardian.accepted' => 'ประเภทเด็กต้องสมัครโดยบิดา มารดา หรือผู้ปกครองตามกฎหมาย',
                ]);
        }

        $this->validate($this->rules(), $this->photoMessages(), $this->attributeNames());

        $team = $this->team();
        $stored = [];

        try {
            foreach ($team as $i => $a) {
                if (($file = $this->photos[$i] ?? null) instanceof TemporaryUploadedFile) {
                    $team[$i]['photo'] = $stored[] = RaceAthletePhoto::store($file, $this->race->id);
                }
            }

            $entry = $service->register($this->category, Auth::user(), $team, $this->teamName, $this->appliedCoupon, $this->registrantRaces(),
                $consent ? $this->consentPayload() : [], ['ip' => request()->ip(), 'user_agent' => request()->userAgent()]);
        } catch (RaceException|\RuntimeException $e) {
            array_map([RaceAthletePhoto::class, 'delete'], $stored);
            $this->error = $e->getMessage();
            unset($this->categories, $this->category, $this->quote);
            $this->toTop();

            return;
        }

        $this->redirectRoute('race.entry', $entry->reference);
    }

    /** @return array<int, array<string, mixed>> ข้อมูลผู้แข่งตามจำนวนคนของประเภท พร้อมวันเกิดที่ประกอบแล้ว */
    protected function team(): array
    {
        return collect(array_slice($this->athletes, 0, $this->teamSize()))
            ->map(fn (array $a) => array_merge($a, ['birth_date' => $this->birthDate($a)]))
            ->all();
    }

    protected function nameOf(int $i): string
    {
        return trim(($this->athletes[$i]['first_name'] ?? '').' '.($this->athletes[$i]['last_name'] ?? '')) ?: 'คนที่ '.($i + 1);
    }

    protected function birthDate(array $a): ?string
    {
        return RaceAthleteForm::birthDate($a);
    }

    protected function rules(): array
    {
        $rules = [];

        for ($i = 0; $i < $this->teamSize(); $i++) {
            $rules += RaceAthleteForm::rules('athletes.'.$i, $this->race->shirtOptions(), $this->athletes[$i] ?? [], $this->guardianMode());
            $rules['photos.'.$i] = RaceAthletePhoto::rules();
        }

        if ($this->teamSize() > 1) {
            $rules['teamName'] = ['nullable', 'string', 'max:40'];
        }

        return $rules;
    }

    protected function photoMessages(): array
    {
        return RaceAthletePhoto::messages('photos.0') + RaceAthletePhoto::messages('photos.1')
            + RaceAthleteForm::messages('athletes.0') + RaceAthleteForm::messages('athletes.1');
    }

    protected function attributeNames(): array
    {
        return ['teamName' => 'ชื่อทีม'] + RaceAthleteForm::names('athletes.0') + RaceAthleteForm::names('athletes.1');
    }

    /** ข้อมูลผู้สมัครจากบัญชี และจากใบสมัครครั้งล่าสุดของบัญชีนี้ (ถ้ามี) */
    protected function prefill(): array
    {
        $user = Auth::user();
        $last = RaceAthlete::where('user_id', $user->id)->latest('id')->first();
        $gender = $last?->gender ?? $user->member?->gender ?? $user->trainer?->gender ?? '';

        return array_merge($this->blankAthlete(), array_filter([
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'nickname' => $user->nickname,
            'email' => $user->email,
            'phone' => $user->phone,
            'gender' => in_array($gender instanceof \BackedEnum ? $gender->value : $gender, ['male', 'female'], true) ? ($gender instanceof \BackedEnum ? $gender->value : $gender) : '',
            'bd_day' => $last?->birth_date?->day,
            'bd_month' => $last?->birth_date?->month,
            'bd_year' => $last?->birth_date ? $last->birth_date->year + 543 : null,
            'shirt_size' => $last?->shirt_size,
            'run_5k_minutes' => $last?->run_5k_minutes,
            'emergency_name' => $last?->emergency_name ?? $user->member?->emergency_contact_name,
            'emergency_phone' => $last?->emergency_phone ?? $user->member?->emergency_contact_phone,
            'medical_note' => $last?->medical_note,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    protected function blankAthlete(): array
    {
        return RaceAthleteForm::fromAthlete(null);
    }

    public function render()
    {
        return view('livewire.race.registration')->layout('layouts.race', [
            'race' => $this->race,
            'title' => 'สมัคร · '.$this->race->title(),
            'noindex' => true,
        ]);
    }
}
