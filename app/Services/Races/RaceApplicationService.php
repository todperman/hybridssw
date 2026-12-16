<?php

namespace App\Services\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\RaceApplication;
use App\Models\User;
use App\Rules\ThaiPhone;
use App\Support\RaceAthletePhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * ใบสมัครช่างภาพและร้านค้า: ส่ง พิจารณา (อนุมัติ สำรอง ไม่ผ่าน) ถอน ยกเลิก และหมดกำหนดชำระ
 * หน้าบ้านและหลังบ้านเรียกที่นี่ทั้งหมด ทุกขั้นส่งอีเมลถึงผู้สมัครพร้อมสำเนาผู้ดูแล
 */
class RaceApplicationService
{
    /** ฟิลด์ใน details ของแต่ละประเภท (นอกนั้นทิ้ง) */
    public const DETAIL_KEYS = [
        'photographer' => ['role', 'drone', 'drone_reg', 'portfolio_url', 'social_url', 'sale_mode', 'sale_platform', 'equipment', 'experience'],
        'vendor' => ['category', 'products', 'price_range', 'power_note', 'cooking', 'staff_count', 'social_url', 'invoice_to'],
    ];

    public function __construct(protected RaceApplicationNotifier $notify) {}

    /**
     * @param  array<string, mixed>  $data  ข้อมูลที่ผ่านการตรวจรูปแบบในฟอร์มแล้ว
     * @param  array<int, UploadedFile>  $gallery
     */
    public function submit(Race $race, RaceApplicationKind $kind, User $user, array $data, ?UploadedFile $photo = null, array $gallery = []): RaceApplication
    {
        $stored = [];
        $photoPath = null;

        try {
            if ($photo) {
                $stored[] = $photoPath = RaceAthletePhoto::store($photo, $race->id, 'race-applications');
            }

            $galleryPaths = [];

            foreach (array_slice($gallery, 0, 3) as $file) {
                $stored[] = $galleryPaths[] = RaceAthletePhoto::store($file, $race->id, 'race-applications', 1280);
            }

            $application = DB::transaction(function () use ($race, $kind, $user, $data, $photoPath, $galleryPaths) {
                $race = Race::whereKey($race->id)->lockForUpdate()->firstOrFail();

                if (! $race->acceptsApplications($kind)) {
                    throw new RaceException('ตอนนี้ไม่ได้เปิดรับสมัคร'.$kind->label());
                }

                if ($open = $this->openFor($race, $kind, $user)) {
                    throw new RaceException('คุณมีใบสมัคร'.$kind->label().'ของงานนี้อยู่แล้ว (เลขที่ '.$open->reference.') ดูสถานะได้ในหน้าใบสมัคร');
                }

                [$package, $units, $unitPrice] = $this->pricing($race, $kind, $data);
                $settings = $race->applicationSettings($kind);

                $application = $race->applications()->create([
                    'user_id' => $user->id,
                    'kind' => $kind,
                    'reference' => RaceApplication::newReference($race, $kind),
                    'status' => RaceApplicationStatus::Submitted,
                    'first_name' => trim($data['first_name']),
                    'last_name' => trim($data['last_name']),
                    'nickname' => filled($data['nickname'] ?? null) ? trim($data['nickname']) : null,
                    'phone' => ThaiPhone::digits((string) $data['phone']),
                    'email' => strtolower(trim((string) $data['email'])),
                    'line_id' => filled($data['line_id'] ?? null) ? trim($data['line_id']) : null,
                    'business_name' => filled($data['business_name'] ?? null) ? trim($data['business_name']) : null,
                    'package_key' => $package['key'] ?? null,
                    'package_name' => $package['name'] ?? null,
                    'units' => $units,
                    'unit_price' => $unitPrice,
                    'amount' => $unitPrice * $units,
                    'details' => $this->details($kind, $data),
                    'photo' => $photoPath,
                    'gallery' => $galleryPaths ?: null,
                    'terms_version' => (int) ($settings['terms_version'] ?? 1),
                    'accepted_terms_at' => now(),
                ]);

                AuditLog::record('race_application.submitted', $application, null, ['kind' => $kind->value, 'package' => $application->package_key, 'units' => $units], null, $user);

                return $application;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                RaceAthletePhoto::delete($path);
            }

            throw $e;
        }

        $this->notify->submitted($application);

        return $application;
    }

    /** ใบที่ยังไม่จบของบัญชีนี้ (ส่งแล้ว สำรอง อนุมัติ หรือยืนยันแล้ว) */
    public function openFor(Race $race, RaceApplicationKind $kind, User $user): ?RaceApplication
    {
        return $race->applications()
            ->where('kind', $kind->value)
            ->where('user_id', $user->id)
            ->whereIn('status', RaceApplicationStatus::open())
            ->where(fn ($q) => $q->where('status', '!=', RaceApplicationStatus::Approved->value)->orWhere('pay_by', '>', now()))
            ->latest('id')
            ->first();
    }

    /**
     * อนุมัติ: มีค่าธรรมเนียม → รอชำระภายในกำหนด · ฟรี → ยืนยันทันที
     *
     * @param  array{slot_label?: ?string, amount?: mixed, package_key?: ?string, units?: mixed, message?: ?string, pay_days?: mixed}  $input
     */
    public function approve(RaceApplication $application, User $admin, array $input = []): RaceApplication
    {
        $application = DB::transaction(function () use ($application, $admin, $input) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $race = Race::whereKey($a->race_id)->lockForUpdate()->firstOrFail();

            if (! in_array($a->status, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted, RaceApplicationStatus::Expired], true)) {
                throw new RaceException('ใบนี้อยู่ในสถานะ '.$a->status->label().' อนุมัติไม่ได้');
            }

            $changes = [];

            if ($a->kind === RaceApplicationKind::Vendor) {
                $key = $input['package_key'] ?? $a->package_key;
                $package = $race->vendorPackage($key);

                if (! $package) {
                    throw new RaceException('ไม่พบแพ็กเกจบูธนี้ในการตั้งค่างาน เลือกแพ็กเกจใหม่');
                }

                $units = max(1, (int) ($input['units'] ?? $a->units));
                $remaining = $race->packageRemaining($package['key'], $a->id);

                if ($remaining !== null && $units > $remaining) {
                    throw new RaceException($package['name'].' เหลือ '.$remaining.' บูธ เพิ่มจำนวนรับในการตั้งค่างาน หรือเลือกแพ็กเกจอื่น');
                }

                if ($key !== $a->package_key || $units !== $a->units) {
                    $changes = ['package_key' => $package['key'], 'package_name' => $package['name'], 'units' => $units, 'unit_price' => $package['price'], 'amount' => $package['price'] * $units];
                }
            } elseif (($remaining = $race->photographerRemaining()) !== null && $remaining < 1) {
                throw new RaceException('ช่างภาพครบจำนวนรับแล้ว เพิ่มจำนวนรับในการตั้งค่างานก่อน');
            }

            $amount = filled($input['amount'] ?? null) ? round(max(0, (float) $input['amount']), 2) : (float) ($changes['amount'] ?? $a->amount);

            if ($amount > 0 && $amount < 20) {
                throw new RaceException('ยอดชำระออนไลน์ต้องไม่ต่ำกว่า 20 บาท หรือใส่ 0 ถ้าไม่เก็บค่าธรรมเนียม');
            }

            $free = $amount <= 0;
            $payDays = max(1, (int) ($input['pay_days'] ?? $race->applicationSetting($a->kind, 'pay_days', 3)));
            $payBy = now()->addDays($payDays)->endOfDay();

            if ($race->event_starts_at && $payBy->gt($race->event_starts_at)) {
                $payBy = $race->event_starts_at->copy()->subHour();
            }

            $before = ['status' => $a->status->value, 'amount' => (string) $a->amount];

            $a->update($changes + [
                'amount' => $amount,
                'status' => $free ? RaceApplicationStatus::Confirmed : RaceApplicationStatus::Approved,
                'slot_label' => filled($input['slot_label'] ?? null) ? trim($input['slot_label']) : $a->slot_label,
                'message' => filled($input['message'] ?? null) ? trim($input['message']) : null,
                'reviewed_by_user_id' => $admin->id,
                'reviewed_at' => now(),
                'pay_by' => $free ? null : $payBy,
                'confirmed_at' => $free ? now() : null,
                'closed_at' => null,
                'close_reason' => null,
            ]);

            AuditLog::record('race_application.approved', $a, $before, ['status' => $a->status->value, 'amount' => (string) $a->amount, 'pay_by' => $a->pay_by?->toDateTimeString()], $a->message, $admin);

            return $a;
        });

        $application->isConfirmed() ? $this->notify->confirmed($application) : $this->notify->approved($application);

        return $application;
    }

    public function waitlist(RaceApplication $application, User $admin, ?string $message = null): RaceApplication
    {
        return $this->decide($application, $admin, RaceApplicationStatus::Waitlisted, $message, [RaceApplicationStatus::Submitted],
            fn (RaceApplication $a) => $this->notify->waitlisted($a));
    }

    public function reject(RaceApplication $application, User $admin, ?string $message = null): RaceApplication
    {
        return $this->decide($application, $admin, RaceApplicationStatus::Rejected, $message, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted],
            fn (RaceApplication $a) => $this->notify->rejected($a));
    }

    /** ผู้สมัครถอนใบที่ยังไม่ได้ชำระ */
    public function withdraw(RaceApplication $application, User $user): RaceApplication
    {
        if (! $application->isOwnedBy($user)) {
            throw new RaceException('ใบสมัครนี้ไม่ใช่ของคุณ');
        }

        $application = DB::transaction(function () use ($application, $user) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();

            if (! $a->status->withdrawable() || $a->payments()->where('status', PaymentStatus::Succeeded->value)->exists()) {
                throw new RaceException('ใบนี้ยกเลิกเองไม่ได้แล้ว ติดต่อทีมงาน');
            }

            $before = ['status' => $a->status->value];
            $a->update(['status' => RaceApplicationStatus::Withdrawn, 'closed_at' => now(), 'close_reason' => 'ผู้สมัครยกเลิกเอง', 'pay_by' => null]);
            AuditLog::record('race_application.withdrawn', $a, $before, ['status' => $a->status->value], null, $user);

            return $a;
        });

        $this->notify->withdrawn($application);

        return $application;
    }

    /** ทีมงานยกเลิก (คืนเงินแยกที่ RaceApplicationPaymentService::refund) */
    public function cancel(RaceApplication $application, User $admin, string $reason, ?float $refund = null): RaceApplication
    {
        $application = DB::transaction(function () use ($application, $admin, $reason) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();

            if (! $a->isOpen()) {
                throw new RaceException('ใบนี้ปิดไปแล้ว');
            }

            $before = ['status' => $a->status->value];
            $a->update(['status' => RaceApplicationStatus::Cancelled, 'closed_at' => now(), 'close_reason' => $reason, 'pay_by' => null]);
            AuditLog::record('race_application.cancelled', $a, $before, ['status' => $a->status->value], $reason, $admin);

            return $a;
        });

        $this->notify->cancelled($application, $reason, $refund);

        return $application;
    }

    /** ใบที่อนุมัติแล้วแต่เลยกำหนดชำระ ปล่อยที่ให้ร้าน/ช่างภาพคนอื่น */
    public function expireDue(): int
    {
        $count = 0;

        RaceApplication::where('status', RaceApplicationStatus::Approved->value)
            ->where('pay_by', '<=', now())
            ->each(function (RaceApplication $a) use (&$count) {
                if ($this->expire($a)) {
                    $count++;
                }
            });

        return $count;
    }

    public function expire(RaceApplication $application): bool
    {
        $expired = DB::transaction(function () use ($application) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->first();

            if (! $a || $a->status !== RaceApplicationStatus::Approved || $a->pay_by?->isFuture()) {
                return null;
            }

            $a->update(['status' => RaceApplicationStatus::Expired, 'closed_at' => now(), 'close_reason' => 'เลยกำหนดชำระ']);

            return $a;
        });

        if ($expired) {
            $this->notify->expired($expired);
        }

        return (bool) $expired;
    }

    /* ----------------------------------------------------------------- */

    /** @param  array<int, RaceApplicationStatus>  $from */
    protected function decide(RaceApplication $application, User $admin, RaceApplicationStatus $to, ?string $message, array $from, \Closure $notify): RaceApplication
    {
        $application = DB::transaction(function () use ($application, $admin, $to, $message, $from) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();

            if (! in_array($a->status, $from, true)) {
                throw new RaceException('ใบนี้อยู่ในสถานะ '.$a->status->label().' เปลี่ยนเป็น '.$to->label().' ไม่ได้');
            }

            $before = ['status' => $a->status->value];
            $a->update([
                'status' => $to,
                'message' => filled($message) ? trim($message) : null,
                'reviewed_by_user_id' => $admin->id,
                'reviewed_at' => now(),
                'closed_at' => $to === RaceApplicationStatus::Rejected ? now() : null,
            ]);
            AuditLog::record('race_application.'.$to->value, $a, $before, ['status' => $to->value], $message, $admin);

            return $a;
        });

        $notify($application);

        return $application;
    }

    /** @return array{0: ?array, 1: int, 2: float} แพ็กเกจ จำนวน ราคาต่อหน่วย */
    protected function pricing(Race $race, RaceApplicationKind $kind, array $data): array
    {
        if ($kind === RaceApplicationKind::Photographer) {
            return [null, 1, round(max(0, (float) $race->applicationSetting($kind, 'fee', 0)), 2)];
        }

        $package = $race->vendorPackage($data['package_key'] ?? null);

        if (! $package) {
            throw new RaceException('เลือกแบบบูธที่ต้องการ');
        }

        $units = (int) ($data['units'] ?? 1);

        if ($units < 1 || $units > $package['max_units']) {
            throw new RaceException($package['name'].' ขอได้ไม่เกิน '.$package['max_units'].' บูธต่อร้าน');
        }

        $remaining = $race->packageRemaining($package['key']);

        if ($remaining !== null && $units > $remaining) {
            throw new RaceException($remaining > 0 ? $package['name'].' เหลือ '.$remaining.' บูธ' : $package['name'].' เต็มแล้ว เลือกแบบอื่น');
        }

        return [$package, $units, round($package['price'], 2)];
    }

    /** @return array<string, mixed> */
    protected function details(RaceApplicationKind $kind, array $data): array
    {
        return collect(self::DETAIL_KEYS[$kind->value])
            ->mapWithKeys(fn (string $key) => [$key => is_string($data[$key] ?? null) ? trim($data[$key]) : ($data[$key] ?? null)])
            ->filter(fn ($v) => $v !== null && $v !== '' && $v !== false)
            ->all();
    }
}
