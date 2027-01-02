<?php

namespace App\Services\Races;

use App\Enums\RaceApplicationKind;
use App\Filament\Resources\RaceEntries\RaceEntryResource;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Models\User;
use App\Notifications\RaceNotice;
use App\Services\Notify\Notifier;
use App\Support\ThaiDate;
use Illuminate\Support\Collection;

/**
 * อีเมลงานแข่งทุกขั้นตอนของการสมัคร (เจ้าของงานขอ 15 ธ.ค. 2569: "ส่งให้ทุกขั้นตอน แบบมือโปร และ cc ให้ admin")
 *
 *   1. สร้างบัญชี        accountCreated()
 *   2. ส่งใบสมัคร        submitted()  รอชำระ หรือรอผู้แข่งเซ็นแบบยินยอม (ส่งลิงก์ให้คู่เซ็นทันที inviteAthlete())
 *   2.1 เซ็นครบ รอชำระ   readyToPay()
 *   3. ชำระแล้ว/สมัครฟรี  confirmed()  แล้วส่งลิงก์ให้ผู้แข่งที่ยังไม่ยืนยัน inviteAthlete()
 *   4. ผู้แข่งยืนยันเอง    athleteAccepted()  (ยืนยันข้อมูล ยอมรับกติกา และเซ็นแบบยินยอม)
 *   5. เปลี่ยนชื่อผู้แข่ง   nameChanged()
 *   6. เปลี่ยนประเภท      categoryChanged()  รวมเรื่องคืนส่วนต่างในฉบับเดียว และแจ้งคนที่ถอนตัว
 *   และ หมดเวลาชำระ ยกเลิก คืนเงิน ชำระแล้วแต่ยืนยันไม่ได้
 *
 * ทุกเหตุการณ์มีสำเนาเข้ากล่องผู้ดูแลหนึ่งฉบับ (ตั้งอีเมลที่หลังบ้าน → อีเมลแจ้งเตือน) ลิงก์ในสำเนาชี้ไปหน้าใบสมัครในหลังบ้าน
 * ส่งพังต้องไม่ทำให้การสมัครหรือการชำระพัง Notifier จึงจับ error แล้วบันทึก log
 */
class RaceNotifier
{
    public function __construct(protected Notifier $notifier) {}

    /** 1. สร้างบัญชีนักแข่งเสร็จ */
    public function accountCreated(User $user, ?Race $race, ?RaceApplicationKind $applying = null): void
    {
        // มาสมัครช่างภาพ/ร้านค้า: ปุ่มพากลับไปกรอกใบสมัครนั้น ไม่ใช่หน้าสมัครแข่ง
        if ($race && $applying) {
            $notice = (new RaceNotice(
                'สร้างบัญชีเรียบร้อย',
                'บัญชีของคุณพร้อมใช้แล้ว ใช้บัญชีนี้สมัคร'.$applying->label().'ของ '.$race->title().' ติดตามผลพิจารณา และรับ'.$applying->passName(),
                $race->applicationUrl($applying),
            ))
                ->kicker($race->title())
                ->action('กรอกใบสมัคร'.$applying->label())
                ->details([
                    'ชื่อ' => trim($user->first_name.' '.$user->last_name),
                    'อีเมลเข้าสู่ระบบ' => $user->email,
                    'เบอร์มือถือ' => $user->phone,
                ]);

            $this->notifier->deliver($notice, [$user], context: ['user' => $user->id]);

            return;
        }

        $open = $race?->isOpen() ?? false;
        $holdMinutes = max(5, (int) ($race?->hold_minutes ?? 30));

        $notice = (new RaceNotice(
            'สร้างบัญชีเรียบร้อย',
            'บัญชีของคุณพร้อมใช้แล้ว'.($race ? ' ใช้บัญชีนี้สมัคร '.$race->title().' ติดตามใบสมัคร ชำระเงิน และรับ E-ticket ได้ในที่เดียว' : ''),
            $open ? route('race.register', $race->slug) : route('race.my'),
        ))
            ->kicker($race?->title())
            ->action($open ? 'เลือกประเภทและสมัคร' : 'ไปที่ใบสมัครของฉัน')
            ->details([
                'ชื่อ' => trim($user->first_name.' '.$user->last_name),
                'อีเมลเข้าสู่ระบบ' => $user->email,
                'เบอร์มือถือ' => $user->phone,
            ])
            ->next($race ? [
                'เลือกประเภทที่จะแข่ง ลงแข่งเอง หรือสมัครให้เพื่อนและลูกก็ได้',
                $race?->consentEnabled()
                    ? 'อ่านกติกาและเซ็นแบบรับทราบความเสี่ยงบนหน้าจอ ผู้แข่งทุกคนเซ็นของตัวเอง แล้วชำระภายใน '.$holdMinutes.' นาที'
                    : 'ส่งใบสมัครแล้วชำระภายใน '.$holdMinutes.' นาที เพื่อยืนยันที่ของคุณ',
                'ชำระสำเร็จแล้วจะได้อีเมลยืนยันพร้อม E-ticket ทันที',
            ] : []);

        $this->notifier->deliver($notice, [$user], context: ['user' => $user->id]);
    }

    /** 2. ส่งใบสมัครแล้ว กันที่ไว้ให้ รอชำระเงิน (หรือรอผู้แข่งคนอื่นเซ็นแบบยินยอมก่อน) */
    public function submitted(RaceEntry $entry): void
    {
        $entry = $this->load($entry);
        $race = $entry->race;
        $others = $entry->unconfirmedAthletes()->count();

        if ($entry->awaitingConsent()) {
            $this->awaitingSignatures($entry);

            return;
        }

        $notice = $this->base($entry, 'ได้รับใบสมัครแล้ว รอชำระเงิน',
            'เราได้รับใบสมัครประเภท '.$entry->category->name.' ของคุณแล้ว และกันที่ไว้ให้ถึง '.ThaiDate::shortTime($entry->hold_expires_at).' ชำระภายในเวลานี้เพื่อยืนยันการสมัคร')
            ->action('ชำระเงิน ฿'.number_format((float) $entry->amount, 2))
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry) + $this->priceLine($entry) + [
                'ชำระภายใน' => ThaiDate::shortTime($entry->hold_expires_at),
            ])
            ->next([
                'ชำระด้วยพร้อมเพย์หรือบัตรได้ที่หน้าใบสมัคร ถ้าเลยเวลา ที่จะถูกปล่อยให้คนอื่นและต้องสมัครใหม่',
                'ชำระสำเร็จแล้วคุณจะได้อีเมลยืนยันพร้อม E-ticket'.($others > 0 ? ' และผู้แข่งคนอื่นในใบนี้จะได้ลิงก์ยืนยันทางอีเมล' : ''),
                $this->changeRule($race),
            ]);

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    /** 2. แบบที่ยังรอคนอื่นเซ็น: บอกผู้สมัครว่ารอใคร ถึงเมื่อไร และส่งลิงก์ให้เขาแล้ว */
    protected function awaitingSignatures(RaceEntry $entry): void
    {
        $race = $entry->race;
        $unsigned = $entry->unsignedAthletes();
        $names = $unsigned->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ');
        $free = (float) $entry->amount <= 0;

        $notice = $this->base($entry, 'ได้รับใบสมัครแล้ว รอ '.$names.' เซ็นแบบยินยอม',
            'เราได้รับใบสมัครประเภท '.$entry->category->name.' ของคุณแล้ว ผู้แข่งทุกคนต้องอ่านกติกาและเซ็นแบบรับทราบความเสี่ยงของตัวเองก่อน'
            .($free ? 'จึงจะยืนยันสิทธิ์ได้' : 'จึงจะชำระเงินได้').' เรากันที่ไว้ให้ถึง '.ThaiDate::shortTime($entry->hold_expires_at))
            ->action('ดูสถานะการเซ็น')
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry) + $this->priceLine($entry) + [
                'รอเซ็นภายใน' => ThaiDate::shortTime($entry->hold_expires_at),
            ])
            ->next([
                ...$unsigned->map(fn (RaceAthlete $a) => filled($a->email) && $a->claimUrl()
                    ? 'ส่งลิงก์ให้ '.$a->fullName().' ที่ '.$a->email.' แล้ว คัดลอกลิงก์ส่งต่อ หรือให้สแกน QR จากหน้าใบสมัครก็ได้'
                    : $a->fullName().' ยังไม่ได้เซ็น เปิดหน้าใบสมัครเพื่อเซ็น')->all(),
                $free
                    ? 'เซ็นครบทุกคนแล้ว ระบบยืนยันสิทธิ์ให้ทันที'
                    : 'เซ็นครบทุกคนแล้ว คุณจะได้อีเมลแจ้งให้ชำระ มีเวลาชำระอย่างน้อย '.max(5, (int) $race->hold_minutes).' นาที',
                'ถ้าไม่มีใครเซ็นภายในเวลา ที่จะถูกปล่อยให้คนอื่น',
                $this->changeRule($race),
            ]);

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    /** 2.1 ผู้แข่งทุกคนเซ็นแบบยินยอมครบแล้ว ผู้สมัครชำระได้ */
    public function readyToPay(RaceEntry $entry): void
    {
        $entry = $this->load($entry);

        if (! $entry->canPayNow()) {
            return;
        }

        $notice = $this->base($entry, 'ผู้แข่งเซ็นครบแล้ว ชำระเงินได้เลย',
            'ผู้แข่งทุกคนในใบสมัคร '.$entry->reference.' อ่านกติกาและเซ็นแบบรับทราบความเสี่ยงครบแล้ว ชำระภายใน '.ThaiDate::shortTime($entry->hold_expires_at).' เพื่อยืนยันที่ของคุณ')
            ->action('ชำระเงิน ฿'.number_format((float) $entry->amount, 2))
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry) + $this->priceLine($entry) + [
                'ชำระภายใน' => ThaiDate::shortTime($entry->hold_expires_at),
            ])
            ->next([
                'ชำระด้วยพร้อมเพย์หรือบัตรได้ที่หน้าใบสมัคร ถ้าเลยเวลา ที่จะถูกปล่อยให้คนอื่นและต้องสมัครใหม่',
                'ชำระสำเร็จแล้วผู้แข่งทุกคนได้อีเมลยืนยันพร้อม E-ticket',
            ]);

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    /** 3. ชำระแล้ว (หรือสมัครฟรี) ยืนยันการสมัคร แล้วส่งลิงก์ให้ผู้แข่งที่ยังไม่ได้ยืนยันเอง */
    public function confirmed(RaceEntry $entry): void
    {
        $entry = $this->load($entry);
        $race = $entry->race;
        $free = (float) $entry->amount <= 0;
        $waiting = $entry->unconfirmedAthletes();

        $body = 'ใบสมัครประเภท '.$entry->category->name.' ของ '.$entry->displayName().' ได้รับการยืนยันแล้ว'
            .($waiting->isEmpty()
                ? ' E-ticket พร้อมใช้ในหน้าใบสมัคร'
                : ' เหลือ '.$waiting->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ').' ต้องยืนยันข้อมูลและยอมรับกติกาผ่านลิงก์ที่ส่งไปทางอีเมล');

        $notice = $this->base($entry, $free ? 'สมัครสำเร็จ' : 'ชำระเงินสำเร็จ ยืนยันการสมัครแล้ว', $body)
            ->action($waiting->isEmpty() ? 'ดู E-ticket' : 'ดูใบสมัคร')
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry) + $this->paidLine($entry))
            ->next([
                ...$waiting->filter(fn (RaceAthlete $a) => filled($a->email))
                    ->map(fn (RaceAthlete $a) => 'ส่งลิงก์ยืนยันให้ '.$a->fullName().' ที่ '.$a->email.' แล้ว ถ้ายังไม่ได้รับ ส่งใหม่ได้จากหน้าใบสมัคร')->all(),
                $race->editDeadline() ? 'แก้ไขข้อมูลผู้แข่งและรูปโปรไฟล์ได้ถึง '.ThaiDate::shortTime($race->editDeadline()) : null,
                $race->consentEnabled() ? 'แบบรับทราบความเสี่ยงที่เซ็นแล้วเปิดดูและพิมพ์ได้จากหน้าใบสมัคร' : null,
                $this->changeRule($race),
                $race->startWindow($entry->category) ? $race->scheduleNote() : null,
                'วันแข่งแสดง QR ใน E-ticket ที่จุดรายงานตัว',
            ]);

        $this->notifier->deliver($notice, $this->accountsOf($entry), context: ['race_entry' => $entry->reference]);

        $this->inviteAthletes($entry);
    }

    /** ส่งลิงก์ให้ผู้แข่งทุกคนที่ยังไม่ได้ยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง */
    public function inviteAthletes(RaceEntry $entry): int
    {
        $entry = $this->load($entry);

        return $entry->unconfirmedAthletes()
            ->filter(fn (RaceAthlete $a) => $a->claimUrl() !== null && filled($a->email))
            ->each(fn (RaceAthlete $a) => $this->inviteAthlete($a->setRelation('entry', $entry)))
            ->count();
    }

    /** 3.1 ลิงก์ยืนยันถึงผู้แข่งที่ถูกสมัครให้ (ยังไม่มีบัญชีก็ได้) */
    public function inviteAthlete(RaceAthlete $athlete): void
    {
        if (! $athlete->claimUrl() || blank($athlete->email)) {
            return;
        }

        $entry = $this->load($athlete->entry);
        $race = $entry->race;
        $registrant = $entry->user?->displayName() ?? 'ผู้สมัคร';
        $teammates = $entry->athletes->reject(fn (RaceAthlete $a) => $a->id === $athlete->id)->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ');
        $consent = $race->consentEnabled();
        $beforePay = $consent && $entry->isPending();
        $withGuardian = $consent && $athlete->consentRequirement($entry) === RaceConsent::SELF_GUARDIAN;

        $notice = $this->base($entry, $beforePay ? 'เซ็นแบบยินยอมเพื่อลงแข่ง '.$race->title() : 'คุณมีชื่อลงแข่ง '.$race->title(),
            $registrant.' สมัคร '.$race->title().' ประเภท '.$entry->category->name.' ให้คุณ'
            .($teammates !== '' ? ' โดยมี '.$teammates.' เป็นคู่' : '')
            .($consent
                ? ' กดปุ่มด้านล่างเพื่อตรวจข้อมูลของคุณ อ่านกติกา และเซ็นแบบรับทราบความเสี่ยงด้วยตนเอง'
                    .($beforePay ? ' ใบสมัครจะชำระเงินได้เมื่อคุณเซ็นแล้ว ภายใน '.ThaiDate::shortTime($entry->hold_expires_at) : '')
                : ' กดปุ่มด้านล่างเพื่อตรวจข้อมูลของคุณและยอมรับกติกาการแข่งขันด้วยตนเอง'))
            ->greet($athlete->first_name)
            ->action($consent ? 'ตรวจข้อมูลและเซ็นยืนยัน' : 'ตรวจข้อมูลและยืนยัน')
            ->details($this->summary($entry, statuses: false) + ['สมัครโดย' => $registrant])
            ->next([
                'เข้าสู่ระบบหรือสร้างบัญชีด้วยอีเมลนี้ ('.$athlete->email.')',
                'ตรวจชื่อ วันเกิด และเบอร์ติดต่อของคุณ ใส่รูปโปรไฟล์สำหรับขึ้นจอในสนามได้',
                $consent ? 'อ่านกติกาและแบบรับทราบความเสี่ยงจนจบ แล้วเซ็นชื่อบนหน้าจอ ใช้นิ้วหรือเมาส์ก็ได้' : null,
                $withGuardian ? 'คุณอายุยังไม่ถึง 20 ปี ผู้ปกครอง (บิดา มารดา หรือผู้ปกครองตามกฎหมาย) ต้องเซ็นร่วมด้วย ให้อยู่ด้วยกันตอนเปิดลิงก์' : null,
                $beforePay ? 'เซ็นครบทุกคนแล้ว '.$registrant.' จะชำระเงิน แล้ว E-ticket ของคุณจะอยู่ในบัญชี' : 'ยืนยันแล้ว E-ticket ของคุณจะอยู่ในบัญชี',
                'ลิงก์นี้เป็นของคุณคนเดียว อย่าส่งต่อให้คนอื่น',
            ]);
        $notice->url = $athlete->claimUrl();

        $this->notifier->mailTo($notice, $athlete->email, $athlete->fullName(), context: ['race_entry' => $entry->reference, 'athlete' => $athlete->position]);
    }

    /**
     * 3.2 ผู้แข่งเซ็นเองบนเครื่องของผู้สมัคร: สำเนาถึงอีเมลของผู้แข่ง
     * ใครไม่ได้เซ็นเองจะรู้และแจ้งทีมงานได้ทันที และได้ลิงก์ผูกใบสมัครกับบัญชีของตัวเอง (ไม่บังคับ)
     */
    public function signedInPerson(?RaceAthlete $athlete, RaceConsent $consent): void
    {
        if (! $athlete || blank($athlete->email)) {
            return;
        }

        $entry = $this->load($athlete->entry);
        $race = $entry->race;
        $registrant = $consent->signer?->displayName() ?? $entry->user?->displayName() ?? 'ผู้สมัคร';
        $link = $athlete->linkUrl();

        $notice = $this->base($entry, 'สำเนาแบบยินยอมที่คุณเซ็น · '.$race->title(),
            'คุณเซ็นแบบรับทราบความเสี่ยงและยอมรับกติกาของ '.$race->title().' ประเภท '.$entry->category->name
            .' บนเครื่องของ '.$registrant.' เมื่อ '.ThaiDate::shortTime($consent->signed_at).' เลขที่ '.$consent->reference)
            ->greet($athlete->first_name)
            ->details($this->summary($entry, statuses: false) + ['สมัครโดย' => $entry->user?->displayName() ?? $registrant])
            ->next([
                'ถ้าคุณไม่ได้เซ็นเอง หรือข้อมูลของคุณไม่ถูกต้อง ตอบกลับอีเมลนี้หรือแจ้งทีมงานทันที',
                $entry->isPending() ? $registrant.' ชำระเงินแล้ว ใบสมัครจะยืนยันและคุณจะได้อีเมลอีกฉบับ' : null,
                $link ? 'อยากเห็นใบสมัครและ E-ticket ในบัญชีของตัวเอง กดปุ่มด้านล่าง แล้วเข้าสู่ระบบหรือสร้างบัญชีด้วยอีเมลนี้ ไม่ต้องเซ็นซ้ำ (ไม่บังคับ)' : null,
                'วันแข่งแสดง QR ใน E-ticket ของ '.($entry->user?->displayName() ?? $registrant).' หรือแจ้งชื่อที่จุดรายงานตัว',
            ]);

        // หน้าใบสมัครเปิดได้เฉพาะคนในใบ ผู้แข่งที่ยังไม่มีบัญชีได้ลิงก์ผูกบัญชี (ผูกแล้วได้หน้างานแข่งแทน)
        $notice->action($link ? 'ผูกใบสมัครกับบัญชีของฉัน' : 'ดูรายละเอียดงานแข่ง');
        $notice->url = $link ?? $race->url();

        $this->notifier->mailTo($notice, $athlete->email, $athlete->fullName(), context: ['race_entry' => $entry->reference, 'athlete' => $athlete->position, 'consent' => $consent->reference]);
    }

    /** 4. ผู้แข่งยืนยันข้อมูลและยอมรับกติกาเองแล้ว: ถึงผู้แข่ง และถึงผู้สมัครพร้อมสถานะทั้งทีม */
    public function athleteAccepted(RaceAthlete $athlete): void
    {
        $entry = $this->load($athlete->entry);
        $athlete = $entry->athletes->firstWhere('id', $athlete->id) ?? $athlete;
        $waiting = $entry->unconfirmedAthletes();
        $context = ['race_entry' => $entry->reference, 'athlete' => $athlete->position];
        $consent = $entry->race->consentEnabled();
        $pending = $entry->isPending();
        $registrant = $entry->user?->displayName() ?? 'ผู้สมัคร';
        $did = $consent ? 'ยืนยันข้อมูล ยอมรับกติกา และเซ็นแบบรับทราบความเสี่ยง' : 'ยืนยันข้อมูลและยอมรับกติกา';

        $mine = $this->base($entry, $consent ? 'เซ็นแบบยินยอมเรียบร้อย' : 'ยืนยันการลงแข่งเรียบร้อย',
            'คุณ'.$did.'ของ '.$entry->race->title().' แล้ว'
            .match (true) {
                $pending && $waiting->isEmpty() => ' รอ '.$registrant.' ชำระเงินเพื่อยืนยันการสมัคร คุณจะได้อีเมลเมื่อชำระแล้ว',
                $waiting->isNotEmpty() => ' เมื่อ '.$waiting->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ').' ยืนยันด้วย ใบสมัครจะพร้อม'.($pending ? 'ชำระ' : 'แข่ง'),
                default => ' E-ticket ของคุณพร้อมใช้ในบัญชี',
            })
            ->action($pending ? 'ดูใบสมัคร' : 'ดู E-ticket')
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry))
            ->next([
                $entry->race->editDeadline() ? 'แก้ไขข้อมูลและรูปโปรไฟล์ของคุณได้ถึง '.ThaiDate::shortTime($entry->race->editDeadline()) : null,
                'วันแข่งแสดง QR ใน E-ticket ที่จุดรายงานตัว',
            ]);

        $owner = $entry->user && $entry->user->id !== $athlete->user_id ? $entry->user : null;
        // สำเนาผู้ดูแลหนึ่งฉบับต่อเหตุการณ์: แนบไปกับฉบับของผู้สมัคร ถ้าไม่มีผู้สมัครคนอื่นค่อยแนบกับฉบับของผู้แข่ง
        $this->notifier->deliver($mine, [$athlete->user], copyAdmin: $owner === null, context: $context);

        if ($owner) {
            $ready = $pending && $waiting->isEmpty() && $entry->canPayNow();
            $notice = $this->base($entry, $ready ? $athlete->fullName().' เซ็นแล้ว ชำระเงินได้เลย' : $athlete->fullName().($consent ? ' เซ็นแบบยินยอมแล้ว' : ' ยืนยันการลงแข่งแล้ว'),
                $athlete->fullName().' '.$did.'แล้ว'
                .match (true) {
                    $ready => ' ผู้แข่งเซ็นครบทุกคน ชำระภายใน '.ThaiDate::shortTime($entry->hold_expires_at).' เพื่อยืนยันที่ของคุณ',
                    $waiting->isNotEmpty() => ' ยังรอ '.$waiting->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ').' ยืนยัน',
                    default => ' ผู้แข่งในใบสมัครนี้ยืนยันครบทุกคน พร้อมแข่ง',
                })
                ->action($ready ? 'ชำระเงิน ฿'.number_format((float) $entry->amount, 2) : 'ดูใบสมัคร')
                ->progress($this->progressOf($entry))
                ->details($this->summary($entry) + ($ready ? $this->priceLine($entry) + ['ชำระภายใน' => ThaiDate::shortTime($entry->hold_expires_at)] : []));

            $this->notifier->deliver($notice, [$owner], context: $context);
        }
    }

    /**
     * 5. เปลี่ยนชื่อผู้แข่งหลังยืนยันการสมัคร (นับสิทธิ์เปลี่ยนชื่อ)
     * ให้คนอื่นแข่งแทน: แจ้งคนเดิมว่าไม่ได้อยู่ในรายชื่อแล้ว (ไม่บอกชื่อคนใหม่) คนใหม่ได้ลิงก์ยืนยันจาก inviteAthlete()
     */
    public function nameChanged(RaceAthlete $athlete, string $oldName, User $actor, ?User $replaced = null): void
    {
        $entry = $this->load($athlete->entry);
        $athlete = $entry->athletes->firstWhere('id', $athlete->id) ?? $athlete;
        $race = $entry->race;
        $limit = (int) $race->name_change_limit;
        $context = ['race_entry' => $entry->reference, 'athlete' => $athlete->position];

        $notice = $this->base($entry, 'เปลี่ยนชื่อผู้แข่งแล้ว',
            'ผู้แข่งคนที่ '.$athlete->position.' เปลี่ยนจาก '.$oldName.' เป็น '.$athlete->fullName()
            .($replaced && filled($athlete->email) ? ' ระบบส่งลิงก์ยืนยันให้ '.$athlete->fullName().' ที่ '.$athlete->email.' แล้ว ต้องยืนยันเองก่อนจึงจะได้ E-ticket' : ''))
            ->action('ดูใบสมัคร')
            ->progress($this->progressOf($entry))
            ->details($this->summary($entry) + [
                'เปลี่ยนชื่อ' => 'ครั้งที่ '.$athlete->name_changes.($limit > 0 ? ' จาก '.$limit.' ครั้ง' : ''),
                'แก้โดย' => $actor->displayName(),
            ])
            ->next([
                $limit > 0 && $athlete->nameChangesLeft($race) <= 0 ? 'ใช้สิทธิ์เปลี่ยนชื่อของผู้แข่งคนนี้ครบแล้ว ถ้าต้องแก้อีกติดต่อทีมงาน' : null,
                'ถ้าคุณไม่ได้เป็นคนเปลี่ยน ติดต่อทีมงานทันที',
            ]);

        $this->notifier->deliver($notice, $this->accountsOf($entry), context: $context);

        if ($replaced) {
            $gone = (new RaceNotice(
                'คุณไม่ได้อยู่ในรายชื่อผู้แข่งแล้ว',
                ($replaced->id === $actor->id
                    ? 'คุณให้คนอื่นแข่งแทนในใบสมัคร '.$entry->reference.' ของ '.$race->title().' แล้ว E-ticket เดิมของคุณใช้ไม่ได้'
                    : 'ผู้สมัครเปลี่ยนผู้แข่งในใบสมัคร '.$entry->reference.' ของ '.$race->title().' เป็นคนอื่นแล้ว E-ticket เดิมของคุณใช้ไม่ได้')
                .' ถ้าไม่ได้ตั้งใจ ติดต่อผู้สมัครหรือทีมงาน',
                $race->url(),
                $entry->reference,
            ))->kicker($race->title())->action('ไปที่หน้างานแข่ง');

            $this->notifier->deliver($gone, [$replaced], copyAdmin: false, context: $context);
        }
    }

    public function expired(RaceEntry $entry): void
    {
        $entry = $this->load($entry);
        $race = $entry->race;

        $notice = $this->base($entry, 'ใบสมัครหมดเวลาชำระ',
            'ใบสมัคร '.$entry->reference.' หมดเวลาชำระเงินแล้ว ที่ถูกปล่อยให้คนอื่น'.($race->isOpen() ? ' ถ้ายังต้องการแข่ง สมัครใหม่ได้เลย' : ''))
            ->action($race->isOpen() ? 'สมัครใหม่' : 'ไปที่หน้างานแข่ง')
            ->details($this->summary($entry, statuses: false) + $this->priceLine($entry) + ['หมดเวลาเมื่อ' => ThaiDate::shortTime($entry->hold_expires_at)])
            ->next(['ถ้าชำระไปแล้วแต่ได้อีเมลนี้ ไม่ต้องกังวล ทีมงานจะตรวจสอบและติดต่อกลับ']);
        $notice->url = $race->isOpen() ? route('race.register', $race->slug) : $race->url();

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    public function cancelled(RaceEntry $entry, string $reason, ?float $refund = null, ?RacePayment $payment = null): void
    {
        $entry = $this->load($entry);
        $how = $this->refundChannel($payment);

        $notice = $this->base($entry, 'ยกเลิกใบสมัคร',
            'ใบสมัคร '.$entry->reference.' ถูกยกเลิกแล้ว'.($refund ? ' และคืนเงิน ฿'.number_format($refund, 2).' '.$how : ''))
            ->action('ดูใบสมัคร')
            ->details($this->summary($entry, statuses: false) + ['เหตุผล' => $reason]
                + ($refund ? $this->refundLines($refund, $payment, $how) : []))
            ->next([$refund ? $this->refundTiming($payment) : null]);

        $this->notifier->deliver($notice, $this->accountsOf($entry), context: ['race_entry' => $entry->reference]);
    }

    /**
     * ทีมงานเปลี่ยนประเภทในใบเดิม: ผู้สมัครและคนที่ยังแข่งได้ใบใหม่ในฉบับเดียว พร้อมเรื่องส่วนต่าง
     * คนที่ถอนตัวได้อีเมลแยกว่าไม่ได้อยู่ในรายชื่อแล้ว (ถ้าเป็นผู้สมัครเองได้ฉบับแรกอยู่แล้ว)
     *
     * @param  Collection<int, RaceAthlete>  $gone
     * @param  float  $refunded  ส่วนต่างที่คืนไปพร้อมกันครั้งนี้
     */
    public function categoryChanged(RaceEntry $entry, string $from, Collection $gone, string $reason, float $refunded = 0): void
    {
        $entry = $this->load($entry);
        $race = $entry->race;
        $payment = $entry->paidPayment();
        $due = $entry->refundDue();
        $how = $this->refundChannel($payment);
        $names = $gone->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ');
        $context = ['race_entry' => $entry->reference];

        $notice = $this->base($entry, 'เปลี่ยนประเภทเป็น '.$entry->category->name.' แล้ว',
            'ใบสมัคร '.$entry->reference.' เปลี่ยนจาก '.$from.' เป็น '.$entry->category->name.' แล้ว ผู้แข่งคือ '.$entry->athleteNames()
            .' ใช้เลขที่ใบสมัครและ E-ticket เดิมได้'
            .($refunded > 0 ? ' และคืนส่วนต่าง ฿'.number_format($refunded, 2).' '.$how.'แล้ว' : ''))
            ->action('ดูใบสมัคร')
            ->details($this->summary($entry) + array_filter(['ถอนตัว' => $names, 'เหตุผล' => $reason])
                + ($refunded > 0 ? $this->differenceLines($entry, $payment, $refunded, $how) : []))
            ->next([
                $due > 0 ? 'ทีมงานจะคืนส่วนต่าง ฿'.number_format($due, 2).' ให้ผู้ชำระ แล้วส่งอีเมลแจ้งอีกครั้ง' : null,
                $refunded > 0 ? $this->refundTiming($payment) : null,
                $race->startWindow($entry->category) ? 'ช่วงปล่อยตัวเปลี่ยนตามประเภทใหม่ '.$race->scheduleNote() : null,
                'ถ้าข้อมูลไม่ถูกต้อง ติดต่อทีมงานทันที',
            ]);

        $this->notifier->deliver($notice, $this->accountsOf($entry), context: $context);

        foreach ($gone as $athlete) {
            if ($athlete->user_id !== null && $athlete->user_id === $entry->user_id) {
                continue;
            }

            $notice = (new RaceNotice(
                'คุณไม่ได้อยู่ในรายชื่อผู้แข่งแล้ว',
                'ทีมงานเปลี่ยนใบสมัคร '.$entry->reference.' ของ '.$race->title().' จาก '.$from.' เป็น '.$entry->category->name
                    .' ตามที่แจ้งว่าคุณถอนตัว E-ticket เดิมของคุณใช้ไม่ได้ ถ้าไม่ได้ตั้งใจถอนตัว ติดต่อทีมงานทันที',
                $race->url(),
                $entry->reference,
            ))->greet($athlete->first_name)->kicker($race->title())->action('ไปที่หน้างานแข่ง');

            if ($athlete->user) {
                $this->notifier->deliver($notice, [$athlete->user], copyAdmin: false, context: $context);
            } elseif (filled($athlete->email)) {
                $this->notifier->mailTo($notice, $athlete->email, $athlete->fullName(), copyAdmin: false, context: $context);
            }
        }
    }

    /** คืนเงินโดยใบสมัครยังอยู่ (เช่น ชำระซ้ำ) หรือใบที่หมดเวลาไปแล้ว */
    public function refunded(RaceEntry $entry, float $amount, string $reason, ?RacePayment $payment = null): void
    {
        $entry = $this->load($entry);
        $how = $this->refundChannel($payment);
        // คืนส่วนต่างหลังเปลี่ยนประเภท: ส่วนที่เหลือคือค่าสมัครประเภทใหม่ ไม่ใช่ยอดที่หักไว้
        $difference = $payment && $entry->isConfirmed() && bccomp((string) round((float) $payment->amount - $amount, 2), (string) $entry->amount, 2) === 0;

        $notice = $this->base($entry, 'คืนเงินค่าสมัคร',
            'คืนเงิน ฿'.number_format($amount, 2).' ของใบสมัคร '.$entry->reference.' '.$how.'แล้ว')
            ->action('ดูใบสมัคร')
            ->details($this->summary($entry, statuses: false)
                + ($difference ? $this->differenceLines($entry, $payment, $amount, $how) : $this->refundLines($amount, $payment, $how))
                + ['เหตุผล' => $reason])
            ->next([$this->refundTiming($payment)]);

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    public function paymentNeedsReview(RaceEntry $entry): void
    {
        $entry = $this->load($entry);

        $notice = $this->base($entry, 'ได้รับเงินแล้ว รอทีมงานตรวจสอบ',
            'ใบสมัคร '.$entry->reference.' ได้รับเงินหลังหมดเวลาหรือชำระซ้ำ ระบบจึงยังยืนยันให้อัตโนมัติไม่ได้ ทีมงานจะตรวจสอบและติดต่อกลับ ถ้ายืนยันไม่ได้จะคืนเงินเต็มจำนวน')
            ->action('ดูใบสมัคร')
            ->details($this->summary($entry, statuses: false) + $this->priceLine($entry))
            ->next(['ไม่ต้องชำระซ้ำอีก', 'ทีมงานจะติดต่อกลับทางอีเมลหรือเบอร์ที่ให้ไว้']);

        $this->notifier->deliver($notice, [$entry->user], context: ['race_entry' => $entry->reference]);
    }

    /* ----------------------------------------------------------------- */

    /** คืนผ่าน Omise เข้าบัตร/วอลเล็ตเดิม หรือทีมงานโอนเข้าบัญชีให้ */
    protected function refundChannel(?RacePayment $payment): string
    {
        return $payment && $payment->isRefunded() && ! $payment->provider_refund_id ? 'โดยโอนเข้าบัญชีของผู้ชำระ' : 'ตามช่องทางที่ชำระ';
    }

    /** คืนไม่เต็มจำนวน แสดงยอดที่ชำระและส่วนที่หักไว้ให้เห็นชัด เหตุผลของส่วนที่หักอยู่ในช่องเหตุผล */
    protected function refundLines(float $amount, ?RacePayment $payment, string $how): array
    {
        $paid = $payment ? (float) $payment->amount : $amount;

        if ($amount >= $paid) {
            return ['ยอดคืน' => '฿'.number_format($amount, 2).' '.$how];
        }

        return [
            'ยอดที่ชำระ' => '฿'.number_format($paid, 2),
            'หัก' => '฿'.number_format($paid - $amount, 2),
            'ยอดคืน' => '฿'.number_format($amount, 2).' '.$how,
        ];
    }

    protected function differenceLines(RaceEntry $entry, RacePayment $payment, float $amount, string $how): array
    {
        return [
            'ยอดที่ชำระ' => '฿'.number_format((float) $payment->amount, 2),
            'ค่าสมัคร '.$entry->category->name => '฿'.number_format((float) $entry->amount, 2),
            'คืนส่วนต่าง' => '฿'.number_format($amount, 2).' '.$how,
        ];
    }

    protected function refundTiming(?RacePayment $payment): string
    {
        return $payment && $payment->isRefunded() && ! $payment->provider_refund_id
            ? 'ตรวจยอดในบัญชีได้เลย ถ้ายังไม่เห็นภายใน 2 วันทำการ ตอบกลับอีเมลนี้หรือติดต่อทีมงาน'
            : 'เงินคืนเข้าบัญชีหรือบัตรตามรอบของธนาคาร บัตรเครดิตอาจใช้เวลาหลายวันทำการ';
    }

    protected function load(RaceEntry $entry): RaceEntry
    {
        return $entry->loadMissing('race', 'category', 'athletes.user', 'athletes.consents', 'user', 'coupon', 'payments');
    }

    /** หัวเรื่องร่วมของทุกฉบับ: ชื่องาน ลิงก์ใบสมัคร และลิงก์หลังบ้านสำหรับสำเนาผู้ดูแล */
    protected function base(RaceEntry $entry, string $title, string $body): RaceNotice
    {
        return (new RaceNotice($title, $body, $entry->url(), $entry->reference))
            ->kicker($entry->race->title())
            ->adminUrl($this->adminUrl($entry));
    }

    protected function adminUrl(RaceEntry $entry): string
    {
        try {
            return RaceEntryResource::getUrl('view', ['record' => $entry]);
        } catch (\Throwable) {
            return url('/admin/race-entries/'.$entry->getKey());
        }
    }

    /** @return array<string, string|array<int, string>|null> */
    protected function summary(RaceEntry $entry, bool $statuses = true): array
    {
        $race = $entry->race;
        $consent = $race->consentEnabled();
        $showStatus = $statuses && ($entry->isConfirmed() || ($consent && $entry->isPending()));
        $status = fn (RaceAthlete $a) => match (true) {
            ! $showStatus => '',
            $consent => $a->hasValidConsent($entry) ? ' · เซ็นแล้ว' : ' · รอเซ็น',
            default => $a->hasConfirmed() ? ' · ยืนยันแล้ว' : ' · รอยืนยัน',
        };

        return [
            'เลขที่ใบสมัคร' => $entry->reference,
            'ประเภท' => $entry->category->name.($entry->ageGroupText() ? ' · กลุ่มอายุ '.$entry->ageGroupText() : ''),
            'ชื่อทีม' => $entry->team_name,
            'ผู้แข่ง' => $entry->athletes->sortBy('position')->map(fn (RaceAthlete $a) => $a->fullName().$status($a))->values()->all(),
            'วันแข่ง' => ThaiDate::long($race->event_starts_at),
            'ช่วงปล่อยตัว (ประมาณ)' => $race->startWindowLabel($entry->category),
            'สถานที่' => $race->venue_name,
        ];
    }

    /** @return array<string, string> */
    protected function priceLine(RaceEntry $entry): array
    {
        $discount = (float) $entry->discount_amount;
        $coupon = $discount > 0 ? 'ส่วนลด ฿'.number_format($discount, 2).($entry->coupon ? ' คูปอง '.$entry->coupon->code : '') : null;

        if ((float) $entry->amount <= 0) {
            $list = $entry->category->list_price;

            return ['ค่าสมัคร' => 'ฟรี'.($coupon ? ' ('.$coupon.')' : ($list ? ' (ราคาปกติ ฿'.number_format((float) $list).')' : ''))];
        }

        $team = $entry->category->team_size > 1 ? ' สำหรับทีม '.$entry->category->team_size.' คน' : '';

        return ['ยอดชำระ' => '฿'.number_format((float) $entry->amount, 2).$team.($coupon ? ' ('.$coupon.')' : '')];
    }

    /** ยอดที่ชำระแล้ว ช่องทาง และเวลา (ใบฟรีแสดงว่าฟรี) */
    protected function paidLine(RaceEntry $entry): array
    {
        $paid = $entry->paidPayment();

        if (! $paid || (float) $entry->amount <= 0) {
            return $this->priceLine($entry);
        }

        return ['ชำระแล้ว' => '฿'.number_format((float) $paid->amount, 2).' · '.$paid->methodLabel().($paid->paid_at ? ' · '.ThaiDate::shortTime($paid->paid_at) : '')];
    }

    /**
     * แถบขั้นตอน: ส่งใบสมัคร → ผู้แข่งเซ็นแบบยินยอม → ชำระเงิน → พร้อมแข่ง
     * (งานที่ไม่ได้ตั้งแบบยินยอม: ส่งใบสมัคร → ชำระเงิน → ผู้แข่งยืนยัน → พร้อมแข่ง)
     */
    protected function progressOf(RaceEntry $entry): array
    {
        $paid = $entry->isConfirmed();
        $ready = $paid && $entry->unconfirmedAthletes()->isEmpty();
        $state = fn (bool $done, bool $now) => $done ? 'done' : ($now ? 'now' : 'todo');

        if ($entry->race->consentEnabled()) {
            $signed = $entry->consentsComplete();

            return [
                ['label' => 'ส่งใบสมัคร', 'state' => 'done'],
                ['label' => 'เซ็นแบบยินยอม', 'state' => $state($signed, ! $signed)],
                ['label' => (float) $entry->amount > 0 ? 'ชำระเงิน' : 'ยืนยันสิทธิ์ฟรี', 'state' => $state($paid, $signed && ! $paid)],
                ['label' => 'พร้อมแข่ง', 'state' => $paid && $signed && $ready ? 'done' : 'todo'],
            ];
        }

        return [
            ['label' => 'ส่งใบสมัคร', 'state' => 'done'],
            ['label' => (float) $entry->amount > 0 ? 'ชำระเงิน' : 'สมัครฟรี', 'state' => $state($paid, ! $paid)],
            ['label' => 'ผู้แข่งยืนยัน', 'state' => $state($ready, $paid && ! $ready)],
            ['label' => 'พร้อมแข่ง', 'state' => $ready ? 'done' : 'todo'],
        ];
    }

    protected function changeRule(Race $race): ?string
    {
        $limit = (int) $race->name_change_limit;

        return $limit > 0 ? 'สมัครแล้วยกเลิกไม่ได้ แต่เปลี่ยนชื่อผู้แข่งได้ '.$limit.' ครั้งต่อคน' : null;
    }

    /** เจ้าของใบสมัครและผู้แข่งที่ผูกบัญชีแล้ว */
    protected function accountsOf(RaceEntry $entry): array
    {
        return collect([$entry->user])
            ->merge($entry->athletes->map(fn (RaceAthlete $a) => $a->user))
            ->filter()
            ->unique('id')
            ->values()
            ->all();
    }
}
