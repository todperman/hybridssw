<?php

namespace App\Livewire\Race;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Livewire\Actions\Logout;
use App\Models\Payment;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Services\Payments\Omise\OmiseException;
use App\Services\Races\RaceConsentService;
use App\Services\Races\RaceNotifier;
use App\Services\Races\RacePaymentService;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceAthleteForm;
use App\Support\RaceAthletePhoto;
use App\Support\RaceConsentForm;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * หน้าใบสมัครหนึ่งใบ: รอเซ็นแบบยินยอม · ชำระเงิน (รอชำระ) · E-ticket (ยืนยันแล้ว) · สถานะคู่ · แก้ข้อมูลผู้แข่ง
 *
 * แบบรับทราบความเสี่ยง: ผู้แข่งเซ็นของตัวเองในหน้านี้ได้ (เช่น เปลี่ยนชื่อแล้วต้องเซ็นใหม่) ประเภทเด็กผู้สมัครเซ็นแทน
 * ผู้สมัครส่งลิงก์ให้คู่เซ็นได้ทั้งคัดลอก LINE QR และอีเมล ช่องชำระเงินเปิดเมื่อทุกคนเซ็นครบ
 *
 * ช่องทางชำระและการกันกดซ้ำเหมือนหน้าการจองยิมทุกอย่าง แต่บันทึกผ่าน RacePaymentService
 */
class EntryPage extends Component
{
    use WithFileUploads;

    public string $reference;

    public string $method = '';

    public string $walletPhone = '';

    public ?string $error = null;

    public ?string $flash = null;

    public int $lastSyncAt = 0;

    /** ผู้แข่งที่กำลังแก้ข้อมูล (id) และค่าในฟอร์ม */
    public ?int $editing = null;

    public array $form = [];

    /** รูปโปรไฟล์ใหม่ที่เลือกตอนแก้ข้อมูล */
    public $photo = null;

    /** กดเอารูปเดิมออก */
    public bool $dropPhoto = false;

    /** กำลังแก้ชื่อทีม และค่าในช่อง */
    public bool $editingTeam = false;

    public string $teamName = '';

    /** ผู้แข่งที่กำลังเซ็นแบบยินยอมในหน้านี้ (id) และค่าในฟอร์ม */
    public ?int $signing = null;

    public array $consent = [];

    public function mount(string $reference): void
    {
        $this->reference = $reference;
        abort_unless($this->entry->isVisibleTo(Auth::user()), 404);

        $this->method = array_key_first($this->omiseMethods) ?? '';
        $this->flash = session('race_success') ?? session('race_info');
        $this->error = session('race_error');

        // มาจากลิงก์ของผู้แข่งบนเครื่องของผู้สมัคร (?sign=) เปิดฟอร์มให้ผู้แข่งคนนั้นเซ็นบนเครื่องนี้เลย
        if ($sign = (int) request()->query('sign')) {
            $this->startSign($sign);
        }
    }

    #[Computed]
    public function entry(): RaceEntry
    {
        return RaceEntry::where('reference', $this->reference)
            ->with(['race', 'category', 'athletes.user', 'athletes.consents', 'payments', 'coupon'])
            ->firstOrFail();
    }

    #[Computed]
    public function omiseMethods(): array
    {
        return app(RacePaymentService::class)->methods();
    }

    #[Computed]
    public function omise()
    {
        return app(RacePaymentService::class)->omise();
    }

    public function isPayer(): bool
    {
        return $this->entry->isOwnedBy(Auth::user());
    }

    #[Computed]
    public function activeQr(): ?RacePayment
    {
        return $this->entry->payments
            ->where('provider', Payment::PROVIDER_OMISE)
            ->where('method', Payment::METHOD_PROMPTPAY)
            ->where('status', PaymentStatus::Pending)
            ->filter(fn (RacePayment $p) => filled($p->payload['qr'] ?? null) && now()->lt($p->payload['expires_at'] ?? now()))
            ->sortByDesc('id')
            ->first();
    }

    #[Computed]
    public function pendingRedirect(): ?RacePayment
    {
        return $this->entry->payments
            ->filter(fn (RacePayment $p) => $p->provider === Payment::PROVIDER_OMISE
                && $p->status === PaymentStatus::Pending
                && filled($p->provider_charge_id)
                && ! in_array($p->method, [Payment::METHOD_PROMPTPAY, Payment::METHOD_CARD], true))
            ->sortByDesc('id')
            ->first();
    }

    #[Computed]
    public function lastFailure(): ?RacePayment
    {
        $latest = $this->entry->payments->where('provider', Payment::PROVIDER_OMISE)->sortByDesc('id')->first();

        return $latest?->status === PaymentStatus::Failed ? $latest : null;
    }

    /** wire:poll ขณะรอชำระ: ปิดใบที่หมดเวลา และถามผลจาก Omise ถ้า webhook ยังไม่มา */
    public function refreshStatus(RaceRegistrationService $races, RacePaymentService $payments): void
    {
        $e = $this->entry;

        if ($e->status !== RaceEntryStatus::PendingPayment) {
            return;
        }

        if ($e->hold_expires_at?->isPast()) {
            $races->expire($e);
            unset($this->entry);

            return;
        }

        $pending = $e->payments->filter(fn (RacePayment $p) => $p->provider === Payment::PROVIDER_OMISE
            && $p->status === PaymentStatus::Pending && filled($p->provider_charge_id));

        if ($pending->isNotEmpty() && time() - $this->lastSyncAt >= 10) {
            $this->lastSyncAt = time();
            $this->syncPending($payments, $pending);
        }
    }

    public function setMethod(string $method): void
    {
        if (isset($this->omiseMethods[$method])) {
            $this->method = $method;
            $this->error = null;
        }
    }

    public function startPayment(RacePaymentService $payments): void
    {
        $this->error = null;

        if (! $this->canPayNow() || ! $this->allowAttempt('qr', 10)) {
            return;
        }

        try {
            $payments->promptPay($this->entry, Auth::user());
        } catch (OmiseException $e) {
            $this->error = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('เริ่มชำระค่าสมัครแข่งไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            $this->error = 'เปิดหน้าชำระเงินไม่สำเร็จ ลองอีกครั้งในอีกสักครู่';
        }

        unset($this->entry, $this->activeQr);
    }

    public function payByCard(string $token, RacePaymentService $payments): void
    {
        $this->error = null;

        if (! $this->omise || ! $this->canPayNow() || ! $this->allowAttempt('card', 5)) {
            return;
        }

        $this->syncPromptPay($payments);

        if (! $this->entry->canPayNow()) {
            return;
        }

        $this->handleCharge($payments, fn () => $payments->chargeCard($this->entry, Auth::user(), $token, request()->ip()));
    }

    public function payRedirect(string $source, RacePaymentService $payments): void
    {
        $this->error = null;

        if (! $this->omise || ! $this->canPayNow() || ! $this->allowAttempt('redirect', 5)) {
            return;
        }

        $params = [];

        if ($source === Payment::METHOD_TRUEMONEY) {
            $phone = preg_replace('/\D+/', '', $this->walletPhone);

            if (! preg_match('/^0\d{9}$/', $phone)) {
                $this->error = 'กรอกเบอร์ TrueMoney Wallet 10 หลัก ขึ้นต้นด้วย 0';

                return;
            }

            $params['phone_number'] = $phone;
        }

        $this->syncPromptPay($payments);

        if (! $this->entry->canPayNow()) {
            return;
        }

        $this->handleCharge($payments, fn () => $payments->chargeRedirect($this->entry, Auth::user(), $source, $params, request()->ip()));
    }

    protected function handleCharge(RacePaymentService $payments, \Closure $charge): void
    {
        try {
            $result = $charge();
        } catch (OmiseException $e) {
            $this->error = $e->getMessage();
            unset($this->entry);

            return;
        } catch (\Throwable $e) {
            Log::error('ชำระค่าสมัครแข่งไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            $this->error = 'ระบบชำระเงินขัดข้อง ยังไม่มีการตัดเงิน ลองใหม่อีกครั้ง';

            return;
        }

        if ($result['status'] === 'redirect') {
            $this->redirect($result['authorize_uri']);

            return;
        }

        if ($result['status'] === 'failed') {
            $payments->recordFailure($result['charge']['id'], $result['message']);
            $this->error = 'ชำระไม่สำเร็จ: '.$result['message'];
        } else {
            $this->syncPending($payments, collect([(object) ['provider_charge_id' => $result['charge']['id']]]));
        }

        unset($this->entry, $this->pendingRedirect);
    }

    /** เปิดฟอร์มแก้ข้อมูลผู้แข่ง */
    public function edit(int $athleteId): void
    {
        $athlete = $this->entry->athletes->firstWhere('id', $athleteId);

        if (! $athlete || ! $this->canEdit($athlete)) {
            return;
        }

        $this->editing = $athleteId;
        $this->form = RaceAthleteForm::fromAthlete($athlete);
        $this->photo = null;
        $this->dropPhoto = false;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->editing = null;
        $this->form = [];
        $this->photo = null;
        $this->dropPhoto = false;
    }

    public function updatedPhoto(): void
    {
        $this->validate(['photo' => RaceAthletePhoto::rules()], RaceAthletePhoto::messages('photo'));
        $this->dropPhoto = false;
    }

    public function removePhoto(): void
    {
        $this->photo = null;
        $this->dropPhoto = true;
        $this->resetValidation('photo');
    }

    public function saveAthlete(RaceRegistrationService $races): void
    {
        $athlete = $this->entry->athletes->firstWhere('id', $this->editing);

        if (! $athlete) {
            return;
        }

        $this->validate(RaceAthleteForm::rules('form', $this->entry->race->shirtOptions(), $this->form, $this->entry->category->requiresGuardian())
            + ['photo' => RaceAthletePhoto::rules()], RaceAthletePhoto::messages('photo') + RaceAthleteForm::messages('form'), RaceAthleteForm::names('form'));

        $data = array_merge($this->form, ['birth_date' => RaceAthleteForm::birthDate($this->form)]);
        $oldPhoto = $athlete->photo;
        $newPhoto = null;

        try {
            if ($this->photo) {
                $data['photo'] = $newPhoto = RaceAthletePhoto::store($this->photo, $this->entry->race_id);
            } elseif ($this->dropPhoto) {
                $data['photo'] = null;
            }

            $races->updateAthlete($athlete, $data, Auth::user());
        } catch (RaceException|\RuntimeException $e) {
            RaceAthletePhoto::delete($newPhoto);
            $this->addError('form.first_name', $e->getMessage());

            return;
        }

        if ($oldPhoto && $oldPhoto !== $athlete->fresh()->photo) {
            RaceAthletePhoto::delete($oldPhoto);
        }

        $this->photo = null;
        $this->dropPhoto = false;

        $this->editing = null;
        $this->flash = 'บันทึกข้อมูลของ '.$athlete->first_name.' แล้ว';
        unset($this->entry);
    }

    /** ผู้สมัครแก้หรือเพิ่มชื่อทีมได้ถึงวันปิดแก้ข้อมูล (ประเภทคู่เท่านั้น) */
    public function canRenameTeam(): bool
    {
        return $this->entry->category->isTeam() && $this->isPayer() && $this->entry->canEditDetails();
    }

    public function editTeam(): void
    {
        if (! $this->canRenameTeam()) {
            return;
        }

        $this->editingTeam = true;
        $this->teamName = (string) $this->entry->team_name;
        $this->resetValidation('teamName');
    }

    public function cancelTeam(): void
    {
        $this->editingTeam = false;
        $this->teamName = '';
        $this->resetValidation('teamName');
    }

    public function saveTeam(RaceRegistrationService $races): void
    {
        if (! $this->canRenameTeam()) {
            $this->cancelTeam();

            return;
        }

        $this->validate(['teamName' => ['nullable', 'string', 'max:'.RaceRegistrationService::TEAM_NAME_MAX]], [], ['teamName' => 'ชื่อทีม']);

        try {
            $entry = $races->renameTeam($this->entry, $this->teamName, Auth::user());
        } catch (RaceException $e) {
            $this->addError('teamName', $e->getMessage());

            return;
        }

        $this->editingTeam = false;
        $this->teamName = '';
        $this->flash = $entry->team_name ? 'บันทึกชื่อทีม "'.$entry->team_name.'" แล้ว' : 'เอาชื่อทีมออกแล้ว ผลการแข่งแสดงชื่อผู้แข่งแทน';
        unset($this->entry);
    }

    /** ผู้สมัครยกเลิกใบที่ยังไม่ได้ชำระ คืนที่ให้คนอื่น (ตรวจผล QR ที่ค้างก่อน กันยกเลิกใบที่จ่ายไปแล้ว) */
    public function withdraw(RaceRegistrationService $races, RacePaymentService $payments): void
    {
        $this->error = null;

        if (! $this->isPayer() || ! $this->entry->isPending()) {
            return;
        }

        $this->syncPending($payments, $this->entry->payments->filter(
            fn (RacePayment $p) => $p->provider === Payment::PROVIDER_OMISE && $p->status === PaymentStatus::Pending && filled($p->provider_charge_id)
        ));

        if (! $this->entry->isPending()) {
            return;
        }

        try {
            $races->withdraw($this->entry, Auth::user());
        } catch (RaceException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->flash('race_info', 'ยกเลิกใบสมัคร '.$this->reference.' แล้ว ที่ถูกปล่อยให้คนอื่น');
        $this->redirectRoute('race.my');
    }

    /** ผู้ใช้คนนี้เซ็นแบบของผู้แข่งคนนี้ในหน้านี้ได้ไหม: ของตัวเอง หรือผู้สมัครเซ็นแทนเด็ก */
    public function canSign(RaceAthlete $athlete): bool
    {
        $e = $this->entry;

        if (! $e->race->consentEnabled() || ! $e->holdsPlace() || $athlete->hasValidConsent($e)) {
            return false;
        }

        return $athlete->consentRequirement($e) === RaceConsent::GUARDIAN
            ? $e->isOwnedBy(Auth::user())
            : ($athlete->user_id !== null && $athlete->user_id === Auth::id()) || $this->signsInPerson($athlete);
    }

    /** ผู้สมัครให้ผู้แข่งคนนี้ (ยังไม่มีบัญชีในใบ) เซ็นเองบนเครื่องนี้ได้ */
    public function signsInPerson(RaceAthlete $athlete): bool
    {
        return RaceConsentService::canSignInPerson($this->entry, $athlete, Auth::user());
    }

    public function startSign(int $athleteId): void
    {
        $athlete = $this->entry->athletes->firstWhere('id', $athleteId);

        if (! $athlete || ! $this->canSign($athlete)) {
            return;
        }

        $this->signing = $athleteId;
        $this->consent = RaceConsentForm::blank();
        $this->editing = null;

        if ($athlete->consentRequirement($this->entry) === RaceConsent::GUARDIAN) {
            $user = Auth::user();
            $this->consent['guardian_name'] = trim($user->first_name.' '.$user->last_name);
            $this->consent['guardian_phone'] = (string) $user->phone;
        }

        $this->resetValidation();
    }

    public function cancelSign(): void
    {
        $this->signing = null;
        $this->consent = [];
        $this->resetValidation();
    }

    public function sign(RaceConsentService $consents): void
    {
        $this->error = null;
        $athlete = $this->entry->athletes->firstWhere('id', $this->signing);

        if (! $athlete || ! $this->canSign($athlete)) {
            $this->cancelSign();

            return;
        }

        $inPerson = $this->signsInPerson($athlete);
        $this->validate(RaceConsentForm::rules('consent', $athlete->consentRequirement($this->entry), $athlete->fullName())
            + ($inPerson ? RaceConsentForm::inPersonRules('consent') : []),
            RaceConsentForm::messages('consent') + RaceConsentForm::inPersonMessages('consent', $athlete->first_name), RaceConsentForm::names('consent'));

        try {
            $consents->sign($athlete, $this->consent, Auth::user(), ['ip' => request()->ip(), 'user_agent' => request()->userAgent()]);
        } catch (RaceException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->signing = null;
        $this->consent = [];
        unset($this->entry);
        $this->flash = 'เซ็นแบบรับทราบความเสี่ยงของ '.$athlete->fullName().' แล้ว'
            .($inPerson && filled($athlete->email) ? ' ส่งสำเนาไปที่ '.$athlete->email.' แล้ว' : '')
            .($this->entry->canPayNow() && $this->isPayer() ? ' ทุกคนเซ็นครบ ชำระเงินได้เลย' : '');
    }

    /** ส่งลิงก์ยืนยันให้ผู้แข่งคนนี้อีกครั้ง (ผู้สมัครเท่านั้น จำกัด 3 ครั้งต่อชั่วโมงต่อใบ) */
    public function resendInvite(int $athleteId, RaceNotifier $notify): void
    {
        $athlete = $this->entry->athletes->firstWhere('id', $athleteId);
        $key = 'race-invite:'.$this->entry->id;

        if (! $athlete || ! $athlete->claimUrl() || ! ($this->entry->isConfirmed() || $this->entry->awaitingConsent()) || ! $this->isPayer()) {
            return;
        }

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $this->error = 'ส่งอีเมลบ่อยเกินไป ลองใหม่ภายหลัง หรือคัดลอกลิงก์ส่งให้ผู้แข่งเอง';

            return;
        }

        RateLimiter::hit($key, 3600);
        $notify->inviteAthlete($athlete->setRelation('entry', $this->entry));
        $this->flash = 'ส่งลิงก์ไปที่ '.$athlete->email.' แล้ว';
    }

    /** ผู้แข่งเซ็นบนเครื่องของผู้สมัครเสร็จแล้ว: ออกจากระบบ ให้ผู้สมัครเข้าสู่ระบบกลับมาชำระที่หน้านี้ */
    public function switchToPayer(Logout $logout): void
    {
        if ($this->isPayer() || ! $this->entry->isPending()) {
            return;
        }

        $url = route('race.entry', $this->entry->reference);
        $logout();
        session()->put('url.intended', $url);

        $this->redirect(route('login'));
    }

    public function canEdit(RaceAthlete $athlete): bool
    {
        $user = Auth::user();

        return $this->entry->canEditDetails()
            && ($athlete->user_id === $user->id || ($this->entry->isOwnedBy($user) && $athlete->user_id === null));
    }

    protected function canPayNow(): bool
    {
        return $this->isPayer() && $this->entry->canPayNow();
    }

    protected function allowAttempt(string $action, int $perMinute): bool
    {
        $key = 'race-pay:'.$action.':'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            $this->error = 'ลองบ่อยเกินไป กรุณารอ '.RateLimiter::availableIn($key).' วินาที';

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    /** เคยสร้าง QR ไว้ ตรวจก่อนว่าสแกนจ่ายไปแล้วหรือยัง จะได้ไม่จ่ายซ้ำ */
    protected function syncPromptPay(RacePaymentService $payments): void
    {
        $this->syncPending($payments, $this->entry->payments->filter(
            fn (RacePayment $p) => $p->method === Payment::METHOD_PROMPTPAY && $p->status === PaymentStatus::Pending && filled($p->provider_charge_id)
        ));
    }

    protected function syncPending(RacePaymentService $payments, iterable $pending): void
    {
        foreach ($pending as $payment) {
            try {
                $payments->syncCharge($payment->provider_charge_id);
            } catch (\Throwable $e) {
                Log::warning('ตรวจสถานะ Omise ของใบสมัครแข่งไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            }
        }

        unset($this->entry, $this->activeQr, $this->lastFailure);
    }

    public function render()
    {
        return view('livewire.race.entry-page')->layout('layouts.race', [
            'race' => $this->entry->race,
            'title' => 'ใบสมัคร '.$this->entry->reference,
            'noindex' => true,
        ]);
    }
}
