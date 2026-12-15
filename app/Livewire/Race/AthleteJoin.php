<?php

namespace App\Livewire\Race;

use App\Exceptions\RaceException;
use App\Livewire\Actions\Logout;
use App\Models\RaceAthlete;
use App\Services\Races\RaceConsentService;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceAthleteForm;
use App\Support\RaceAthletePhoto;
use App\Support\RaceConsentForm;
use App\Support\RaceInvite;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * ผู้แข่งที่มีคนสมัครให้ (คู่ เพื่อน ลูก) เปิดลิงก์จากอีเมล: ผูกบัญชีของตัวเองกับที่นั่งนี้
 * ตรวจข้อมูลที่ผู้สมัครกรอกให้ อ่านกติกาจนจบแล้วยอมรับ และเซ็นแบบรับทราบความเสี่ยงของตัวเอง
 * (อายุยังไม่ถึง 20 ปี ผู้ปกครองเซ็นร่วม) ใบที่ยังไม่ชำระ ชำระได้เมื่อทุกคนเซ็นครบ
 * ลิงก์เป็นความลับเฉพาะผู้แข่งคนนั้น ต้องล็อกอินก่อน (ยังไม่มีบัญชีสร้างได้จากหน้าเข้าสู่ระบบ)
 */
class AthleteJoin extends Component
{
    use WithFileUploads;

    public string $token;

    public array $form = [];

    /** รูปโปรไฟล์ที่ผู้แข่งเลือกเอง (ไม่บังคับ) */
    public $photo = null;

    public bool $dropPhoto = false;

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

    public bool $acceptRules = false;

    public bool $acceptWaiver = false;

    /** เลื่อนอ่านกติกาจนจบแล้ว */
    public bool $rulesRead = false;

    /** แบบรับทราบความเสี่ยงของผู้แข่งคนนี้ (RaceConsentForm::blank()) */
    public array $consent = [];

    public ?string $error = null;

    public function mount(string $token): void
    {
        $this->token = $token;
        $athlete = $this->athlete;

        if ($athlete->user_id === Auth::id() && $athlete->accepted_at) {
            $this->redirectRoute('race.entry', $athlete->entry->reference);

            return;
        }

        $this->form = RaceAthleteForm::fromAthlete($athlete);
        $this->consent = RaceConsentForm::blank();
    }

    /** ใครต้องเซ็นแบบของผู้แข่งคนนี้ ตามวันเกิดที่กรอกในหน้านี้ */
    public function consentRequirement(): string
    {
        return RaceAthlete::requirementFor((bool) $this->athlete->entry->category->requiresGuardian(), RaceAthleteForm::birthDate($this->form));
    }

    public function formName(): string
    {
        return trim(($this->form['first_name'] ?? '').' '.($this->form['last_name'] ?? ''));
    }

    #[Computed]
    public function athlete(): RaceAthlete
    {
        return RaceAthlete::where('claim_token', $this->token)
            ->with('entry.race', 'entry.category', 'entry.athletes.consents', 'entry.user')
            ->firstOrFail();
    }

    /** ใบยังถือที่อยู่ และที่นั่งนี้ยังไม่ถูกบัญชีอื่นยืนยัน */
    public function usable(): bool
    {
        $a = $this->athlete;

        return $a->entry->holdsPlace() && ($a->user_id === null || $a->user_id === Auth::id());
    }

    /**
     * บัญชีที่เข้าสู่ระบบอยู่ใช้ยืนยันที่นั่งนี้ไม่ได้: บอกตั้งแต่เปิดหน้า ไม่ใช่หลังกรอก อ่าน และเซ็นจนจบแล้วค่อยเจอ
     * (เจอบ่อยตอนสมัครคู่ด้วยกันแล้วเปิดลิงก์ของคู่บนมือถือของผู้สมัคร)
     *
     * @return array{reason: string, account: string, reference?: string}|null
     */
    public function blocker(): ?array
    {
        $user = Auth::user();
        $athlete = $this->athlete;
        $entry = $athlete->entry;

        if (! $user || $athlete->user_id === $user->id) {
            return null;
        }

        $account = $user->displayName();

        if ($entry->isOwnedBy($user)) {
            return ['reason' => 'owner', 'account' => $account];
        }

        if ($entry->athletes->contains(fn (RaceAthlete $a) => $a->id !== $athlete->id && $a->user_id === $user->id)) {
            return ['reason' => 'teammate', 'account' => $account];
        }

        if ($other = $entry->race->athleteEntryFor($user, $entry->id, $entry->category->isTeam())) {
            return ['reason' => 'other_entry', 'account' => $account, 'reference' => $other->reference];
        }

        return null;
    }

    /** เซ็นแล้วบนเครื่องของผู้สมัคร แต่ยังไม่ได้ผูกบัญชีของตัวเอง เปิดลิงก์นี้เพื่อผูกบัญชีอย่างเดียว ไม่ต้องเซ็นซ้ำ */
    public function alreadySigned(): bool
    {
        $a = $this->athlete;

        return $a->user_id === null && $a->hasConfirmed()
            && (! $a->entry->race->consentEnabled() || $a->hasValidConsent($a->entry));
    }

    /** ผู้สมัครเปิดลิงก์ของผู้แข่งบนเครื่องตัวเอง: ให้ผู้แข่งเซ็นบนเครื่องนี้ได้เลย ไม่ต้องออกจากบัญชี */
    public function inPersonUrl(): ?string
    {
        $a = $this->athlete;

        return RaceConsentService::canSignInPerson($a->entry, $a, Auth::user())
            ? route('race.entry', [$a->entry->reference, 'sign' => $a->id]).'#consents'
            : null;
    }

    /** ผูกที่นั่งที่เซ็นแล้วบนเครื่องของผู้สมัครกับบัญชีที่เข้าสู่ระบบอยู่ */
    public function linkAccount(RaceRegistrationService $races): void
    {
        $this->error = null;

        if ($this->blocker() || ! $this->alreadySigned()) {
            return;
        }

        try {
            $races->linkAccount($this->athlete, Auth::user());
        } catch (RaceException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->flash('race_success', 'ผูกที่นั่งนี้กับบัญชีของคุณแล้ว ใบสมัครและ E-ticket อยู่ในบัญชีของคุณ');
        $this->redirectRoute('race.entry', $this->athlete->entry->reference);
    }

    /** ออกจากบัญชีที่ใช้อยู่ แล้วให้เจ้าของที่นั่งเข้าสู่ระบบหรือสร้างบัญชีบนเครื่องนี้ เสร็จแล้วกลับมาที่ลิงก์นี้ */
    public function switchAccount(Logout $logout): void
    {
        $athlete = $this->athlete;
        $logout();
        session()->put('url.intended', route('race.athlete', $this->token));

        $this->redirect(RaceInvite::hasAccount($athlete) ? route('login') : route('race.signup'));
    }

    public function confirm(RaceRegistrationService $races): void
    {
        $this->error = null;

        if ($this->blocker() || $this->alreadySigned()) {
            return;
        }

        $consent = $this->athlete->entry->race->consentEnabled();

        $this->validate(RaceAthleteForm::rules('form', $this->athlete->entry->race->shirtOptions(), $this->form)
            + ['photo' => RaceAthletePhoto::rules()], RaceAthletePhoto::messages('photo') + RaceAthleteForm::messages('form'), RaceAthleteForm::names('form'));

        if ($consent) {
            $this->validate(['rulesRead' => ['accepted'], 'acceptRules' => ['accepted']]
                + RaceConsentForm::rules('consent', $this->consentRequirement(), $this->formName()), [
                    'rulesRead.accepted' => 'เลื่อนอ่านกติกาให้จบก่อน แล้วติ๊กยอมรับ',
                    'acceptRules.accepted' => 'กรุณาอ่านและยอมรับกติกาการแข่งขัน',
                ] + RaceConsentForm::messages('consent'), RaceConsentForm::names('consent'));
        } else {
            $this->validate(['acceptRules' => ['accepted'], 'acceptWaiver' => ['accepted']], [
                'acceptRules.accepted' => 'กรุณาอ่านและยอมรับกติกาการแข่งขัน',
                'acceptWaiver.accepted' => 'กรุณายืนยันการรับรองสุขภาพและความเสี่ยง',
            ]);
        }

        $data = array_merge($this->form, ['birth_date' => RaceAthleteForm::birthDate($this->form)]);
        $oldPhoto = $this->athlete->photo;
        $newPhoto = null;

        try {
            if ($this->photo) {
                $data['photo'] = $newPhoto = RaceAthletePhoto::store($this->photo, $this->athlete->entry->race_id);
            } elseif ($this->dropPhoto) {
                $data['photo'] = null;
            }

            $races->claim($this->athlete, Auth::user(), $data,
                $consent ? $this->consent : [], ['ip' => request()->ip(), 'user_agent' => request()->userAgent()]);

            if ($oldPhoto && $oldPhoto !== $this->athlete->fresh()->photo) {
                RaceAthletePhoto::delete($oldPhoto);
            }
        } catch (RaceException|\RuntimeException $e) {
            RaceAthletePhoto::delete($newPhoto);
            $this->error = $e->getMessage();
            $this->js('window.scrollTo({ top: 0, behavior: "smooth" })');

            return;
        }

        session()->flash('race_success', $consent ? 'ยืนยันและเซ็นแบบยินยอมเรียบร้อย ที่นั่งนี้ผูกกับบัญชีของคุณแล้ว' : 'ยืนยันเรียบร้อย ที่นั่งนี้ผูกกับบัญชีของคุณแล้ว');
        $this->redirectRoute('race.entry', $this->athlete->entry->reference);
    }

    public function render()
    {
        return view('livewire.race.athlete-join')->layout('layouts.race', [
            'race' => $this->athlete->entry->race,
            'title' => 'ยืนยันการลงแข่ง',
            'noindex' => true,
        ]);
    }
}
