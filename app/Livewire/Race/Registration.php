<?php

namespace App\Livewire\Race;

use App\Enums\RaceStatus;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceAthleteForm;
use App\Support\RaceAthletePhoto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * สมัครแข่ง 3 ขั้น: เลือกประเภท → ข้อมูลผู้แข่ง → ตรวจ ยอมรับกติกา แล้วไปหน้าชำระเงิน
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

    public ?string $appliedCoupon = null;

    public ?string $couponError = null;

    public bool $acceptRules = false;

    public bool $acceptWaiver = false;

    /** ผู้ปกครองยืนยันว่ามีอำนาจปกครองและยินยอมแทนเด็ก (เฉพาะประเภทเด็ก) */
    public bool $acceptGuardian = false;

    /** ผู้สมัครลงแข่งเองเป็นคนที่ 1 (false = สมัครให้คนอื่นทั้งหมด) */
    public bool $forMe = true;

    public ?string $error = null;

    public function mount(string $slug): void
    {
        $this->slug = $slug;
        $race = $this->race;

        // ค้างชำระได้ทีละใบ พากลับไปชำระใบเดิมก่อน
        if ($unpaid = $race->unpaidEntryBy(Auth::user())) {
            session()->flash('race_info', 'ชำระใบสมัครนี้ให้เรียบร้อยก่อน แล้วค่อยสมัครใบถัดไป');
            $this->redirectRoute('race.entry', $unpaid->reference);

            return;
        }

        $this->forMe = ! $this->alreadyRacing;
        $this->athletes = [$this->forMe ? $this->prefill() : $this->blankAthlete(), $this->blankAthlete()];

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

    /** ใบที่บัญชีนี้มีชื่อลงแข่งอยู่แล้ว (ลงแข่งได้ใบเดียว แต่ยังสมัครให้คนอื่นได้) */
    #[Computed]
    public function alreadyRacing(): ?RaceEntry
    {
        return $this->race->athleteEntryFor(Auth::user());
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
        unset($this->category, $this->quote);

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
        } elseif ($this->forMe && ! $this->alreadyRacing && $this->isBlank($this->athletes[0])) {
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

        try {
            app(RaceRegistrationService::class)->assertTeam($this->race, $this->category, $this->team());
        } catch (RaceException $e) {
            $this->error = $e->getMessage();
            $this->toTop();

            return;
        }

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

    public function applyCoupon(): void
    {
        $this->couponError = null;
        $code = trim($this->couponCode);

        if ($code === '' || ! $this->category) {
            return;
        }

        try {
            app(RaceRegistrationService::class)->quote($this->category, $code);
            $this->appliedCoupon = $code;
        } catch (RaceException $e) {
            $this->couponError = $e->getMessage();
        }

        unset($this->quote);
    }

    public function removeCoupon(): void
    {
        $this->appliedCoupon = null;
        $this->couponCode = '';
        $this->couponError = null;
        unset($this->quote);
    }

    public function submit(RaceRegistrationService $service): void
    {
        $this->error = null;

        // สมัครให้ผู้ใหญ่คนอื่นทั้งหมด: ผู้แข่งรับรองสุขภาพของตัวเองผ่านลิงก์ ผู้สมัครยอมรับแค่กติกาและนโยบาย
        $waiver = $this->registrantRaces() || $this->guardianMode();

        $this->validate(['acceptRules' => ['accepted']]
            + ($waiver ? ['acceptWaiver' => ['accepted']] : [])
            + ($this->guardianMode() ? ['acceptGuardian' => ['accepted']] : []), [
                'acceptRules.accepted' => 'กรุณาอ่านและยอมรับกติกาการแข่งขัน',
                'acceptWaiver.accepted' => 'กรุณายืนยันการรับรองสุขภาพและความเสี่ยง',
                'acceptGuardian.accepted' => 'ประเภทเด็กต้องสมัครโดยบิดา มารดา หรือผู้ปกครองตามกฎหมาย',
            ]);

        $this->validate($this->rules(), $this->photoMessages(), $this->attributeNames());

        $team = $this->team();
        $stored = [];

        try {
            foreach ($team as $i => $a) {
                if (($file = $this->photos[$i] ?? null) instanceof TemporaryUploadedFile) {
                    $team[$i]['photo'] = $stored[] = RaceAthletePhoto::store($file, $this->race->id);
                }
            }

            $entry = $service->register($this->category, Auth::user(), $team, $this->teamName, $this->appliedCoupon, $this->registrantRaces());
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
