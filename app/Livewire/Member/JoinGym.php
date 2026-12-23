<?php

namespace App\Livewire\Member;

use App\Enums\Gender;
use App\Enums\MemberStatus;
use App\Models\Branch;
use App\Models\Member;
use App\Models\RaceAthlete;
use App\Models\User;
use App\Rules\ThaiPhone;
use App\Services\Notify\AccountNotifier;
use App\Support\RegistrationRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * บัญชีที่สมัครแข่งไว้แล้ว (ยังไม่มีโปรไฟล์สมาชิกยิม) ใช้บัญชีเดิมจองยิมได้ ไม่ต้องสมัครใหม่
 *
 * ชื่อ อีเมล เบอร์ และรหัสผ่านมีอยู่แล้ว ถามเฉพาะที่สมาชิกยิมต้องมีเพิ่ม เติมให้จากใบสมัครแข่งล่าสุด
 * กติกาเดียวกับสมัครสมาชิกที่ /register: เปิดรับหรือไม่ และต้องรอแอดมินอนุมัติหรือไม่ ตาม config/gym.php
 */
class JoinGym extends Component
{
    public ?int $branch_id = null;

    public string $phone = '';

    #[Locked]
    public bool $asksPhone = false;

    public string $gender = '';

    public string $emergency_contact_name = '';

    public string $emergency_contact_phone = '';

    public bool $hospital_staff = false;

    public string $staff_reference = '';

    public bool $accept = false;

    public function mount()
    {
        $user = Auth::user();

        if ($redirect = $this->redirectFor($user)) {
            return $redirect;
        }

        $this->branch_id = $user->branch_id && Branch::active()->whereKey($user->branch_id)->exists()
            ? $user->branch_id
            : Branch::active()->value('id');
        $this->phone = (string) $user->phone;
        $this->asksPhone = blank($user->phone);

        // ข้อมูลของตัวเองจากใบสมัครแข่งล่าสุด (เพศ ผู้ติดต่อฉุกเฉิน)
        $athlete = RaceAthlete::where('user_id', $user->id)->latest('id')->first();

        if ($athlete) {
            $this->gender = Gender::tryFrom((string) $athlete->gender)?->value ?? '';
            $this->emergency_contact_name = (string) $athlete->emergency_name;
            $this->emergency_contact_phone = (string) $athlete->emergency_phone;
        }
    }

    /** มีโปรไฟล์ยิมแล้ว หรือเป็นเทรนเนอร์/เจ้าหน้าที่ ไม่ต้องใช้หน้านี้ */
    protected function redirectFor(User $user)
    {
        if ($user->member) {
            return redirect()->route($user->member->awaitsApproval() ? 'member.pending' : 'member.book');
        }

        if ($user->trainer || $user->role?->canAccessAdminPanel()) {
            return redirect()->route('dashboard');
        }

        return null;
    }

    public function open(): bool
    {
        return RegistrationRules::publicRegistrationOpen();
    }

    public function showsBranchSelector(): bool
    {
        return (bool) config('gym.registration.show_branch_selector', true) && Branch::active()->count() > 1;
    }

    public function branches()
    {
        return Branch::active()->orderBy('name')->pluck('name', 'id');
    }

    public function join()
    {
        $user = Auth::user();

        if ($redirect = $this->redirectFor($user)) {
            return $redirect;
        }

        abort_unless($this->open(), 404);

        $data = $this->validate([
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('is_active', true)],
            // บัญชีงานแข่งมีเบอร์อยู่แล้ว ถามเฉพาะบัญชีที่ยังไม่มี
            'phone' => ['required', 'string', 'max:30', new ThaiPhone],
            'gender' => ['nullable', Rule::in(array_keys(Gender::options()))],
            'emergency_contact_name' => ['required', 'string', 'max:255'],
            'emergency_contact_phone' => ['required', 'string', 'max:30', new ThaiPhone],
            'accept' => ['accepted'],
            'hospital_staff' => ['boolean'],
            'staff_reference' => ['exclude_unless:hospital_staff,true', 'required', 'string', 'max:120'],
        ], [
            'staff_reference.required' => 'กรุณาระบุรหัสพนักงานหรือเลขใบประกอบวิชาชีพ',
            'branch_id.required' => 'กรุณาเลือกสาขา',
            'accept.accepted' => 'กรุณายืนยันว่าข้อมูลที่กรอกเป็นความจริง',
        ]);

        $approval = RegistrationRules::memberRegistrationNeedsApproval();

        DB::transaction(function () use ($user, $data, $approval) {
            $user->forceFill([
                'branch_id' => $data['branch_id'],
                'phone' => ThaiPhone::digits($data['phone']),
            ])->save();

            Member::create([
                'user_id' => $user->id,
                'branch_id' => $data['branch_id'],
                'primary_trainer_id' => null,
                'status' => $approval ? MemberStatus::Pending : MemberStatus::Active,
                'approved_at' => $approval ? null : now(),
                'emergency_contact_name' => $data['emergency_contact_name'],
                'emergency_contact_phone' => ThaiPhone::digits($data['emergency_contact_phone']),
                'gender' => $data['gender'] ?: null,
                'benefit_claim' => $data['hospital_staff'] ? 'บุคลากร/แพทย์ รพ. · '.trim($data['staff_reference']) : null,
            ]);
        });

        // อีเมลต้อนรับและแจ้งแอดมินแบบเดียวกับคนที่สมัครสมาชิกใหม่ ส่งไม่ได้ก็ไม่กระทบ
        app(AccountNotifier::class)->memberRegistered($user->fresh());

        return $this->redirect(route($approval ? 'member.pending' : 'member.book'), navigate: true);
    }

    public function render()
    {
        return view('livewire.member.join-gym', ['user' => Auth::user()])->layout('layouts.auth', [
            'eyebrow' => 'ใช้บัญชีเดิม',
            'heading' => 'เทรนที่ยิม',
            'headingAccent' => 'ด้วยบัญชีงานแข่ง',
            'lead' => 'บัญชีที่ใช้สมัครแข่งจองยิมทั้งยิมเป็นรายชั่วโมงได้ ไม่ต้องสมัครใหม่',
            'altHref' => route('race.my'),
            'altLabel' => 'กลับไปหน้า',
            'altCta' => 'งานแข่งของฉัน',
            'wide' => true,
        ]);
    }
}
