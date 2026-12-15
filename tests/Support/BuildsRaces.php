<?php

namespace Tests\Support;

use App\Enums\RaceStatus;
use App\Enums\UserRole;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\User;
use App\Services\Races\RaceConsentService;
use App\Services\Races\RaceEditions;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceDefaults;

/** ตัวช่วยสำหรับเทสต์งานแข่ง: งานที่เปิดรับสมัคร ประเภทตั้งต้น (เดี่ยว/คู่) และบัญชีนักกีฬา */
trait BuildsRaces
{
    protected function makeRace(array $attributes = []): Race
    {
        $race = Race::create(array_merge(RaceDefaults::race(1), [
            'status' => RaceStatus::Published,
            'event_starts_at' => '2027-02-20 07:30',
            'event_ends_at' => '2027-02-20 13:00',
            'venue_name' => 'สนามทดสอบ',
            'registration_opens_at' => now()->subDay(),
        ], $attributes));

        app(RaceEditions::class)->seedCategories($race);

        return $race->fresh();
    }

    protected function category(Race $race, string $name): RaceCategory
    {
        return $race->categories()->where('name', $name)->firstOrFail();
    }

    /** บัญชีที่สร้างจากหน้าสมัครนักกีฬา: บทบาทสมาชิก ไม่มีโปรไฟล์ยิม */
    protected function makeRacer(array $attributes = []): User
    {
        return User::create(array_merge([
            'first_name' => 'นักกีฬา', 'last_name' => fake()->lastName(), 'email' => fake()->unique()->safeEmail(),
            'phone' => '0812345678', 'password' => 'password', 'role' => UserRole::Member,
        ], $attributes))->refresh();
    }

    protected function athlete(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'สมชาย', 'last_name' => 'ใจดี', 'nickname' => 'ชาย', 'gender' => 'male',
            'birth_date' => '1995-05-10', 'email' => fake()->unique()->safeEmail(), 'phone' => '0812345678',
            'shirt_size' => 'M', 'run_5k_minutes' => 28, 'emergency_name' => 'แม่', 'emergency_phone' => '0898765432', 'medical_note' => null,
        ], $overrides);
    }

    /** ลายเซ็น PNG ที่ผ่าน SignatureImage (เส้นหนาพอ) */
    protected function signature(): string
    {
        $img = imagecreatetruecolor(600, 200);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagesetthickness($img, 6);
        $ink = imagecolorallocate($img, 15, 42, 63);
        imageline($img, 40, 150, 200, 50, $ink);
        imageline($img, 200, 50, 320, 140, $ink);
        imageline($img, 320, 140, 540, 60, $ink);
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    /** แบบยินยอมที่กรอกครบตามที่ต้องเซ็น (ผู้แข่ง ผู้ปกครอง หรือทั้งคู่) */
    protected function consentFor(string $athleteName, string $requirement = RaceConsent::SELF, array $overrides = []): array
    {
        $sig = $this->signature();

        return array_merge([
            'read' => true, 'agree' => $requirement !== RaceConsent::GUARDIAN, 'signer_name' => $athleteName, 'signature' => $sig,
            'guardian_name' => $requirement === RaceConsent::SELF ? '' : 'สมศรี ผู้ปกครอง', 'guardian_relationship' => 'mother',
            'guardian_phone' => '0891234567', 'guardian_agree' => $requirement !== RaceConsent::SELF,
            'guardian_signature' => $requirement === RaceConsent::SELF ? null : $sig, 'same_as_first' => false,
        ], $overrides);
    }

    /** ผู้แข่งทุกคนที่ยังไม่เซ็นในใบนี้ เซ็นแบบยินยอม (เหมือนคู่เปิดลิงก์มาเซ็น) */
    protected function signAll(RaceEntry $entry): RaceEntry
    {
        $service = app(RaceConsentService::class);
        $entry->load('race', 'category', 'athletes.consents', 'user');

        foreach ($entry->unsignedAthletes() as $a) {
            /** @var RaceAthlete $a */
            $service->record($entry, $a, $this->consentFor($a->fullName(), $a->consentRequirement($entry)), $a->user ?? $entry->user);
        }

        $service->afterSigned($entry, notifyOwner: false);

        return $entry->fresh(['race', 'category', 'athletes.consents', 'user']);
    }

    /**
     * สมัครด้วย service โดยตรง ผู้แข่งคนแรกเป็นเจ้าของบัญชีและเซ็นแบบยินยอมตอนสมัคร
     * $sign: คู่เซ็นแบบของตัวเองต่อทันที ใบจึงชำระได้เหมือนผู้ใช้ทำครบ (false = ปล่อยให้รอคู่เซ็น)
     */
    protected function enter(RaceCategory $category, ?User $user = null, array $partner = [], ?string $coupon = null, bool $sign = true): RaceEntry
    {
        $user ??= $this->makeRacer();
        $athletes = [$this->athlete(['email' => $user->email, 'gender' => $category->gender_rule->value === 'female' ? 'female' : 'male'])];

        if ($category->isTeam()) {
            $athletes[] = $this->athlete(array_merge([
                'first_name' => 'สมหญิง',
                'gender' => $category->gender_rule->value === 'male' ? 'male' : 'female',
            ], $partner));
        }

        $requirement = RaceAthlete::requirementFor((bool) $category->requiresGuardian(), $athletes[0]['birth_date']);
        $consents = $category->race->consentEnabled() ? [0 => $this->consentFor($athletes[0]['first_name'].' '.$athletes[0]['last_name'], $requirement)] : [];
        $entry = app(RaceRegistrationService::class)->register($category, $user, $athletes, null, $coupon, consents: $consents);

        return $sign && $category->race->consentEnabled() && $entry->isPending() ? $this->signAll($entry) : $entry;
    }
}
