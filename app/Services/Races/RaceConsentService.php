<?php

namespace App\Services\Races;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\User;
use App\Rules\SignatureImage;
use App\Support\RaceConsentForm;
use Illuminate\Support\Facades\DB;

/**
 * แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน
 *
 * กติกาที่ห้ามพัง
 * - ผู้แข่งเซ็นแบบของตัวเอง: ด้วยบัญชีของตัวเอง หรือเซ็นเองบนเครื่องของผู้สมัครตอนอยู่ด้วยกัน (ไม่ต้องมีบัญชี)
 *   เซ็นบนเครื่องผู้สมัคร บันทึกว่าเซ็นบนเครื่องของใคร และส่งสำเนาไปที่อีเมลของผู้แข่ง ใครไม่ได้เซ็นเองจะรู้ทันที
 * - ประเภทเด็กผู้สมัคร (ผู้ปกครอง) เซ็นแทน
 * - ทุกคนในใบเซ็นครบก่อน จึงชำระได้ (ใบฟรียืนยันทันทีเมื่อเซ็นครบ)
 * - เก็บข้อความทั้งฉบับที่เห็นตอนเซ็น พร้อมลายเซ็น เวลา IP และค่าแฮช แบบที่เซ็นแล้วไม่แก้ ทำได้แค่ยกเลิกแล้วเซ็นใหม่
 */
class RaceConsentService
{
    public function __construct(protected RaceNotifier $notify) {}

    /**
     * เซ็นแบบของผู้แข่งหนึ่งคนจากหน้าใบสมัคร (ผู้แข่งเซ็นเอง หรือผู้ปกครองเซ็นแทนเด็ก)
     *
     * @param  array{ip?: ?string, user_agent?: ?string}  $context
     */
    public function sign(RaceAthlete $athlete, array $data, User $signer, array $context = []): RaceConsent
    {
        $consent = DB::transaction(function () use ($athlete, $data, $signer, $context) {
            $entry = RaceEntry::whereKey($athlete->race_entry_id)->lockForUpdate()->with('race', 'category', 'athletes.consents')->firstOrFail();
            $athlete = $entry->athletes->firstWhere('id', $athlete->id);

            if (! $athlete || ! $entry->holdsPlace()) {
                throw new RaceException('ใบสมัครนี้หมดเวลาหรือถูกยกเลิกแล้ว เซ็นไม่ได้');
            }

            $requirement = $athlete->consentRequirement($entry);
            $inPerson = self::canSignInPerson($entry, $athlete, $signer);
            $allowed = $requirement === RaceConsent::GUARDIAN ? $entry->isOwnedBy($signer) : ($athlete->user_id === $signer->id || $inPerson);

            if (! $allowed) {
                throw new RaceException($requirement === RaceConsent::GUARDIAN
                    ? 'ผู้ปกครองที่เป็นผู้สมัครเท่านั้นที่เซ็นแทนผู้แข่งเด็กได้'
                    : 'ผู้แข่งต้องเซ็นแบบของตัวเองด้วยบัญชีของตัวเอง หรือเซ็นบนเครื่องของผู้สมัคร');
            }

            if ($inPerson) {
                // ผู้แข่งยอมรับกติกาเองบนเครื่องนี้ด้วย (ปกติยอมรับตอนเปิดลิงก์ของตัวเอง)
                if (empty($data['accept_rules'])) {
                    throw new RaceException('ให้ '.$athlete->first_name.' ติ๊กยอมรับกติกาการแข่งขันด้วย');
                }

                $athlete->update([
                    'rules_version' => $entry->race->rules_version,
                    'accepted_at' => now(),
                    'accepted_by_user_id' => $signer->id,
                ]);
            }

            return $this->record($entry, $athlete, $data, $signer, $context);
        });

        $this->afterSigned($consent->entry, notifyOwner: ! $consent->entry->isOwnedBy($signer));

        if ($consent->isInPerson()) {
            $this->notify->signedInPerson($consent->athlete()->first(), $consent);
        }

        return $consent;
    }

    /**
     * ผู้สมัครให้ผู้แข่งคนนี้เซ็นเองบนเครื่องของผู้สมัครได้ไหม (อยู่ด้วยกัน ผู้แข่งไม่ต้องมีบัญชี)
     * ผู้แข่งผู้ใหญ่ที่ยังไม่ได้ผูกบัญชี ประเภทเด็กผู้ปกครองเซ็นแทนอยู่แล้วไม่เข้าข่ายนี้
     */
    public static function canSignInPerson(RaceEntry $entry, RaceAthlete $athlete, ?User $user): bool
    {
        return $user !== null
            && $entry->race->consentEnabled()
            && $entry->isOwnedBy($user)
            && $athlete->user_id === null
            && $athlete->consentRequirement($entry) !== RaceConsent::GUARDIAN;
    }

    /**
     * บันทึกแบบที่เซ็นแล้ว เรียกภายใน transaction ที่ล็อกใบสมัครไว้แล้ว (ตอนสมัคร ตอนผู้แข่งยืนยันเอง หรือ sign())
     * แบบเดิมที่ยังใช้อยู่ถูกยกเลิกไว้เป็นประวัติ ใบใหม่ใช้แทน
     */
    public function record(RaceEntry $entry, RaceAthlete $athlete, array $data, User $signer, array $context = []): RaceConsent
    {
        $race = $entry->race;
        $requirement = $athlete->consentRequirement($entry);
        $athleteSigns = RaceConsentForm::athleteSigns($requirement);
        $guardianSigns = RaceConsentForm::guardianSigns($requirement);
        $name = $athlete->fullName();

        if (empty($data['read'])) {
            throw new RaceException('อ่านแบบรับทราบความเสี่ยงให้จบก่อนเซ็น');
        }

        if ($athleteSigns && (empty($data['agree']) || RaceAthlete::nameKey($data['signer_name'] ?? '') !== RaceAthlete::nameKey($name) || ! SignatureImage::inspect($data['signature'] ?? null))) {
            throw new RaceException('แบบของ '.$name.' ยังเซ็นไม่ครบ: ติ๊กยืนยัน พิมพ์ชื่อให้ตรง และเซ็นในช่องลายเซ็น');
        }

        if ($guardianSigns && (empty($data['guardian_agree']) || blank($data['guardian_name'] ?? null) || ! isset(RaceConsent::RELATIONSHIPS[$data['guardian_relationship'] ?? '']) || ! SignatureImage::inspect($data['guardian_signature'] ?? null))) {
            throw new RaceException('แบบของ '.$name.' ต้องมีผู้ปกครองกรอกชื่อ ความเกี่ยวข้อง และเซ็นด้วย');
        }

        $now = now();
        $guardianName = $guardianSigns ? trim((string) $data['guardian_name']) : null;
        $document = RaceConsentForm::document($race, $requirement, $name, $entry->category->name, $guardianName);
        $fields = [
            'version' => (int) $race->consent_version,
            // ผู้แข่งเซ็นเองแต่ไม่ได้ใช้บัญชีของตัวเอง = เซ็นบนเครื่องของผู้สมัคร
            'method' => $athleteSigns && $athlete->user_id !== $signer->id ? RaceConsent::METHOD_IN_PERSON : RaceConsent::METHOD_ONLINE,
            'athlete_signs' => $athleteSigns,
            'guardian_required' => $guardianSigns,
            'athlete_name' => $name,
            'athlete_birth_date' => $athlete->birth_date?->toDateString(),
            'category_name' => $entry->category->name,
            'document' => $document,
            'signer_name' => $athleteSigns ? trim((string) $data['signer_name']) : null,
            'signature' => $athleteSigns ? $data['signature'] : null,
            'signed_by_user_id' => $signer->id,
            'guardian_name' => $guardianName,
            'guardian_relationship' => $guardianSigns ? $data['guardian_relationship'] : null,
            'guardian_phone' => $guardianSigns ? preg_replace('/\D+/', '', (string) $data['guardian_phone']) : null,
            'guardian_signature' => $guardianSigns ? $data['guardian_signature'] : null,
            'read_at' => $now,
            'signed_at' => $now,
            'ip' => $context['ip'] ?? null,
            'user_agent' => isset($context['user_agent']) ? mb_substr((string) $context['user_agent'], 0, 255) : null,
        ];

        $this->supersede($athlete, $signer, 'เซ็นฉบับใหม่แทน');

        $consent = $athlete->consents()->create($fields + [
            'race_id' => $race->id,
            'race_entry_id' => $entry->id,
            'reference' => RaceConsent::newReference(),
            'document_hash' => self::hash($fields + ['athlete_id' => $athlete->id]),
        ]);

        $athlete->unsetRelation('consents');

        return $consent;
    }

    /** ทีมงานรับแบบกระดาษที่เซ็นแล้ว (เช่น หน้างาน) ใช้แทนการเซ็นออนไลน์ได้ */
    public function recordPaper(RaceAthlete $athlete, User $admin, ?string $guardianName = null, ?string $note = null): RaceConsent
    {
        $consent = DB::transaction(function () use ($athlete, $admin, $guardianName, $note) {
            $entry = RaceEntry::whereKey($athlete->race_entry_id)->lockForUpdate()->with('race', 'category', 'athletes.consents')->firstOrFail();
            $athlete = $entry->athletes->firstWhere('id', $athlete->id);
            $requirement = $athlete->consentRequirement($entry);
            $guardianName = filled($guardianName) ? trim($guardianName) : null;
            $fields = [
                'version' => (int) $entry->race->consent_version,
                'method' => RaceConsent::METHOD_PAPER,
                'athlete_signs' => RaceConsentForm::athleteSigns($requirement),
                'guardian_required' => RaceConsentForm::guardianSigns($requirement),
                'athlete_name' => $athlete->fullName(),
                'athlete_birth_date' => $athlete->birth_date?->toDateString(),
                'category_name' => $entry->category->name,
                'document' => RaceConsentForm::document($entry->race, $requirement, $athlete->fullName(), $entry->category->name, $guardianName),
                'signed_by_user_id' => $admin->id,
                'guardian_name' => $guardianName,
                'signed_at' => now(),
                'note' => filled($note) ? mb_substr(trim($note), 0, 255) : 'ทีมงานรับแบบกระดาษที่เซ็นแล้ว',
            ];

            $this->supersede($athlete, $admin, 'รับแบบกระดาษแทน');

            $consent = $athlete->consents()->create($fields + [
                'race_id' => $entry->race_id,
                'race_entry_id' => $entry->id,
                'reference' => RaceConsent::newReference(),
                'document_hash' => self::hash($fields + ['athlete_id' => $athlete->id]),
            ]);

            AuditLog::record('race_consent.paper', $entry, null, ['athlete' => $athlete->position, 'consent' => $consent->reference], $fields['note'], $admin);

            return $consent;
        });

        $this->afterSigned($consent->entry, notifyOwner: true);

        return $consent;
    }

    /** ทีมงานยกเลิกแบบที่เซ็นแล้ว (เช่น ลายเซ็นใช้ไม่ได้) ผู้แข่งต้องเซ็นใหม่ */
    public function revoke(RaceConsent $consent, User $admin, string $reason): void
    {
        if (! $consent->isActive()) {
            return;
        }

        $consent->update(['revoked_at' => now(), 'revoked_by_user_id' => $admin->id, 'revoke_reason' => mb_substr($reason, 0, 255)]);
        AuditLog::record('race_consent.revoked', $consent->entry, ['consent' => $consent->reference], null, $reason, $admin);
    }

    /**
     * หลังมีคนเซ็น: ถ้าทุกคนในใบเซ็นครบแล้ว ใบฟรียืนยันเลย ใบที่ต้องชำระได้เวลาชำระอย่างน้อยเท่าเวลาปกติของงาน
     * notifyOwner: แจ้งผู้สมัครว่าพร้อมชำระ (ไม่ต้องแจ้งถ้าผู้สมัครเป็นคนเซ็นใบสุดท้ายเอง หรือมีอีเมลอื่นแจ้งไปแล้ว)
     */
    public function afterSigned(RaceEntry $entry, bool $notifyOwner = true): void
    {
        $confirmed = false;
        $ready = false;

        DB::transaction(function () use ($entry, &$confirmed, &$ready) {
            $e = RaceEntry::whereKey($entry->id)->lockForUpdate()->with('race', 'category', 'athletes.consents')->first();

            if (! $e || $e->status !== RaceEntryStatus::PendingPayment || ! $e->hold_expires_at?->isFuture() || ! $e->consentsComplete()) {
                return;
            }

            if ((float) $e->amount <= 0) {
                $e->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now()]);
                $confirmed = true;

                return;
            }

            $payBy = now()->addMinutes(max(5, (int) $e->race->hold_minutes));

            if ($e->hold_expires_at->lt($payBy)) {
                $e->update(['hold_expires_at' => $payBy]);
            }

            $ready = true;
        });

        if ($confirmed) {
            $this->notify->confirmed($entry->fresh(['race', 'category', 'athletes', 'user']));
        } elseif ($ready && $notifyOwner) {
            $this->notify->readyToPay($entry->fresh(['race', 'category', 'athletes', 'user']));
        }
    }

    protected function supersede(RaceAthlete $athlete, User $actor, string $reason): void
    {
        $athlete->consents()->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revoked_by_user_id' => $actor->id,
            'revoke_reason' => $reason,
        ]);
    }

    /** ค่าแฮชของเอกสาร ผู้ลงนาม ลายเซ็น และเวลา ใช้ตรวจว่าแบบไม่ถูกแก้หลังเซ็น */
    public static function hash(array $fields): string
    {
        $keys = ['athlete_id', 'version', 'method', 'document', 'signer_name', 'signature', 'guardian_name', 'guardian_relationship', 'guardian_phone', 'guardian_signature', 'signed_at'];
        $canonical = collect($keys)->mapWithKeys(function ($k) use ($fields) {
            $v = $fields[$k] ?? null;

            return [$k => $v instanceof \DateTimeInterface ? $v->format('Y-m-d\TH:i:sP') : $v];
        })->all();

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
