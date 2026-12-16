<?php

namespace App\Livewire\Race;

use App\Enums\RaceApplicationKind;
use App\Enums\UserRole;
use App\Models\Race;
use App\Models\User;
use App\Rules\ThaiPhone;
use App\Services\Races\RaceNotifier;
use App\Support\RaceInvite;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Livewire\Component;

/**
 * สร้างบัญชีเพื่อสมัครงานแข่ง ไม่ต้องรอแอดมินอนุมัติ (ต่างจากสมาชิกยิม)
 *
 * เป็นบัญชีเดียวกับระบบจองยิม (users) แต่ไม่มีโปรไฟล์สมาชิกหรือเทรนเนอร์
 * เข้าสู่ระบบแล้วพากลับหน้าที่ตั้งใจไว้ (ปกติคือหน้าสมัครของงานแข่ง)
 */
class RacerSignup extends Component
{
    public string $first_name = '';

    public string $last_name = '';

    public string $nickname = '';

    public string $email = '';

    public string $phone = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $accept = false;

    /** มาจากลิงก์ชวนของคู่หรือคนที่สมัครให้: บอกว่าใครสมัครให้ และเติมชื่อ อีเมล เบอร์ที่ผู้สมัครกรอกไว้ให้ */
    public ?string $inviteNote = null;

    public function mount(): void
    {
        if (! $athlete = RaceInvite::pending()) {
            return;
        }

        $this->inviteNote = RaceInvite::note($athlete, 'สร้างบัญชี');
        $this->first_name = (string) $athlete->first_name;
        $this->last_name = (string) $athlete->last_name;
        $this->nickname = (string) $athlete->nickname;
        $this->email = strtolower(trim((string) $athlete->email));
        $this->phone = (string) $athlete->phone;
    }

    public function register(): void
    {
        $data = $this->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'nickname' => ['nullable', 'string', 'max:60'],
            'email' => ['required', 'string', 'email:rfc,filter', 'max:255', Rule::unique(User::class, 'email')],
            'phone' => ['required', 'string', 'max:30', new ThaiPhone],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'accept' => ['accepted'],
        ], [
            'email.unique' => 'อีเมลนี้มีบัญชีอยู่แล้ว เข้าสู่ระบบด้วยอีเมลนี้ได้เลย',
            'accept.accepted' => 'กรุณายอมรับข้อกำหนดและนโยบายความเป็นส่วนตัว',
        ]);

        $user = User::create([
            'first_name' => trim($data['first_name']),
            'last_name' => trim($data['last_name']),
            'nickname' => filled($data['nickname']) ? trim($data['nickname']) : null,
            'email' => strtolower(trim($data['email'])),
            'phone' => ThaiPhone::digits($data['phone']),
            'password' => $data['password'],
            'role' => UserRole::Member,
        ]);

        auth()->login($user);
        session()->regenerate();

        $race = Race::current();
        app(RaceNotifier::class)->accountCreated($user, $race, $this->applyingAs());

        $fallback = $race && $race->isOpen() ? route('race.register', $race->slug) : route('race.my');

        $this->redirectIntended($fallback);
    }

    /** มาจากหน้ารับสมัครช่างภาพหรือร้านค้า (จำหน้าเดิมไว้ใน url.intended) */
    public function applyingAs(): ?RaceApplicationKind
    {
        return RaceApplicationKind::fromIntended();
    }

    public function render()
    {
        $kind = $this->applyingAs();

        return view('livewire.race.racer-signup')->layout('layouts.auth', [
            'eyebrow' => 'Srisawan Hybrid Race',
            'heading' => 'สร้างบัญชี',
            'headingAccent' => $kind ? 'แล้วสมัคร'.$kind->label() : 'แล้วลงสนามกัน',
            'lead' => $kind
                ? 'บัญชีเดียวใช้ติดตามผลพิจารณา ชำระ'.$kind->feeName().' และเปิด'.$kind->passName().'ในวันงาน'
                : 'บัญชีเดียวใช้สมัครได้ทุกครั้งของงานแข่ง ดูใบสมัคร E-ticket และแก้ข้อมูลได้เอง',
            'altHref' => route('login'),
            'altLabel' => 'มีบัญชีอยู่แล้ว',
            'altCta' => 'เข้าสู่ระบบ',
            'wide' => true,
        ]);
    }
}
