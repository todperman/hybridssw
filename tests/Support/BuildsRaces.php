<?php

namespace Tests\Support;

use App\Enums\RaceStatus;
use App\Enums\UserRole;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\User;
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

    /** สมัครด้วย service โดยตรง ผู้แข่งคนแรกเป็นเจ้าของบัญชี */
    protected function enter(RaceCategory $category, ?User $user = null, array $partner = [], ?string $coupon = null): RaceEntry
    {
        $user ??= $this->makeRacer();
        $athletes = [$this->athlete(['email' => $user->email, 'gender' => $category->gender_rule->value === 'female' ? 'female' : 'male'])];

        if ($category->isTeam()) {
            $athletes[] = $this->athlete(array_merge([
                'first_name' => 'สมหญิง',
                'gender' => $category->gender_rule->value === 'male' ? 'male' : 'female',
            ], $partner));
        }

        return app(RaceRegistrationService::class)->register($category, $user, $athletes, null, $coupon);
    }
}
