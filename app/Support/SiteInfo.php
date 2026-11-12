<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Branch;
use App\Services\Payments\Omise\PaymentMethods;
use Illuminate\Support\Str;

/**
 * ข้อมูลผู้ให้บริการและนโยบายที่แสดงบนหน้าสาธารณะ (ข้อกำหนดของ Omise สำหรับร้านค้า)
 *
 * เก็บใน app_settings[site] แก้ได้ที่หลังบ้าน → ตั้งค่าระบบ → ข้อมูลเว็บไซต์และนโยบาย
 * ช่องที่ว่างใช้ค่าจากสาขาหลัก/การตั้งค่าอีเมล นโยบายที่ว่างใช้ข้อความมาตรฐานใน resources/content/policies
 * ข้อความนโยบายใส่ตัวแปรเช่น {hold_minutes} ได้ ระบบแทนค่าจริงตอนแสดง ตัวเลขจึงตรงกับการตั้งค่าเสมอ
 */
class SiteInfo
{
    public const KEY = 'site';

    public const POLICIES = [
        'refund' => 'นโยบายการยกเลิกและคืนเงิน',
        'privacy' => 'นโยบายความเป็นส่วนตัว',
        'terms' => 'ข้อกำหนดและเงื่อนไขการใช้บริการ',
    ];

    public const FIELDS = ['business_name', 'legal_name', 'tax_id', 'address', 'phone', 'email', 'line_id', 'hours_note', 'map_url'];

    /** @return array<string, mixed> ค่าที่บันทึกไว้ (ยังไม่เติมค่าตั้งต้น) */
    public static function raw(): array
    {
        $raw = AppSetting::get(self::KEY, []);

        return is_array($raw) ? $raw : [];
    }

    /** ข้อมูลติดต่อพร้อมค่าตั้งต้นจากสาขาหลักและอีเมลผู้ดูแล */
    public static function contact(): array
    {
        $raw = self::raw();
        $branch = self::branch();
        $email = config('gym.notifications.admin_email') ?: config('mail.from.address');

        $pick = fn (string $key, $fallback = null) => filled($raw[$key] ?? null) ? $raw[$key] : $fallback;

        $site = (array) config('gym.site', []);
        $fallbackEmail = filled($site['email'] ?? null) ? $site['email']
            : (filter_var($email, FILTER_VALIDATE_EMAIL) && ! str_ends_with((string) $email, 'example.com') ? $email : null);

        return [
            'business_name' => $pick('business_name', config('app.name')),
            'legal_name' => $pick('legal_name'),
            'tax_id' => $pick('tax_id'),
            'address' => $pick('address', filled($site['address'] ?? null) ? $site['address'] : $branch?->address),
            'phone' => $pick('phone', filled($site['phone'] ?? null) ? $site['phone'] : $branch?->phone),
            'email' => $pick('email', $fallbackEmail),
            'line_id' => $pick('line_id'),
            'hours_note' => $pick('hours_note'),
            'map_url' => $pick('map_url'),
        ];
    }

    /**
     * แยกช่องเบอร์โทรที่อาจมีหลายเบอร์ ("1254 หรือ 056-008-800") เป็นรายการไว้ทำลิงก์โทร
     * เบอร์ที่พิมพ์เป็นตัวเลขล้วน 9–10 หลักจัดรูปแบบให้ ที่เหลือ (มีขีดแล้ว หรือสายด่วน) แสดงตามที่พิมพ์
     *
     * @return array<int, array{label: string, tel: string}>
     */
    public static function phones(?string $text = null): array
    {
        $text ??= self::contact()['phone'];

        return collect(preg_split('/\s*(?:หรือ|,|\/|;|\n)\s*/u', (string) $text) ?: [])
            ->map(fn ($part) => trim($part))
            ->filter()
            ->map(function (string $part) {
                $digits = preg_replace('/\D+/', '', $part);

                // พิมพ์มาเป็นตัวเลขล้วนค่อยจัดรูปแบบ ถ้ามีขีดมาแล้วแสดงตามที่เจ้าของพิมพ์ (056-008-800 ไม่ใช่ 05-600-8800)
                $plain = $part === $digits && in_array(strlen($digits), [9, 10], true);

                return ['label' => $plain ? \App\Rules\ThaiPhone::format($digits) : $part, 'tel' => $digits];
            })
            ->filter(fn ($p) => $p['tel'] !== '')
            ->values()
            ->all();
    }

    /** ที่อยู่บรรทัดเดียว (ใช้ในข้อความนโยบายและ meta) */
    public static function addressLine(): ?string
    {
        $a = self::contact()['address'];

        return $a ? trim(preg_replace('/\s*\n\s*/u', ' ', $a)) : null;
    }

    /** ช่องที่ผู้ตรวจของ Omise ต้องเห็นแต่ยังว่าง (ใช้ใน gym:doctor และหน้าตั้งค่า) */
    public static function missing(): array
    {
        $c = self::contact();
        $labels = ['legal_name' => 'ชื่อผู้ประกอบการ/นิติบุคคล', 'address' => 'ที่อยู่', 'phone' => 'เบอร์โทร', 'email' => 'อีเมล'];

        return array_values(array_filter($labels, fn ($label, $key) => blank($c[$key]), ARRAY_FILTER_USE_BOTH));
    }

    public static function save(array $input): array
    {
        $current = self::raw();
        $next = [];

        foreach (self::FIELDS as $field) {
            $next[$field] = trim((string) ($input[$field] ?? ''));
        }

        foreach (array_keys(self::POLICIES) as $key) {
            $text = str_replace("\r\n", "\n", trim((string) ($input['policy_'.$key] ?? '')));
            // เหมือนข้อความมาตรฐานทุกตัวอักษร = ไม่เก็บ จะได้ตามข้อความมาตรฐานรุ่นใหม่ ๆ ไปเอง
            $next['policy_'.$key] = $text === trim(self::defaultPolicy($key)) ? '' : $text;
        }

        $next['policies_updated_at'] = collect(array_keys(self::POLICIES))
            ->contains(fn ($k) => ($current['policy_'.$k] ?? '') !== $next['policy_'.$k])
            ? now()->toDateString()
            : ($current['policies_updated_at'] ?? null);

        AppSetting::put(self::KEY, $next);

        return array_keys(array_filter($next, fn ($v, $k) => ($current[$k] ?? '') !== $v, ARRAY_FILTER_USE_BOTH));
    }

    public static function defaultPolicy(string $key): string
    {
        $path = resource_path("content/policies/{$key}.md");

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** ข้อความนโยบาย (markdown ดิบ มีตัวแปร) ที่ใช้อยู่ */
    public static function policySource(string $key): string
    {
        $custom = self::raw()['policy_'.$key] ?? '';

        return filled($custom) ? $custom : self::defaultPolicy($key);
    }

    /** HTML ที่พร้อมแสดง แทนตัวแปรแล้ว ตัด HTML ดิบทิ้งเพื่อความปลอดภัย */
    public static function policyHtml(string $key): string
    {
        $markdown = strtr(self::policySource($key), self::tokens());

        return Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /** @return array<string, string> ตัวแปรที่ใช้ในข้อความนโยบายได้ */
    public static function tokens(): array
    {
        $c = self::contact();
        $branch = self::branch();
        $updated = self::raw()['policies_updated_at'] ?? null;

        return [
            '{business_name}' => (string) $c['business_name'],
            '{legal_name}' => (string) ($c['legal_name'] ?: $c['business_name']),
            '{address}' => (string) (self::addressLine() ?: '-'),
            '{phone}' => implode(' หรือ ', array_column(self::phones($c['phone']), 'label')) ?: '-',
            '{email}' => (string) ($c['email'] ?: '-'),
            '{site_url}' => rtrim((string) config('app.url'), '/'),
            '{hold_minutes}' => (string) (int) config('gym.reservation.hold_minutes', 30),
            '{window_days}' => (string) (int) ($branch?->booking_window_days ?? 30),
            '{max_hours}' => (string) (int) ($branch?->max_booking_hours ?? 1),
            '{updated_at}' => \Carbon\CarbonImmutable::parse($updated ?: '2026-11-12')->locale('th')->isoFormat('D MMMM YYYY'),
        ];
    }

    public static function tokenHelp(): string
    {
        return 'ตัวแปรที่ระบบแทนค่าให้: '.implode(' ', array_keys(self::tokens()));
    }

    public static function branch(): ?Branch
    {
        return Branch::query()->where('is_active', true)->orderBy('id')->first();
    }

    /** ช่องทางชำระที่เปิดให้ลูกค้าเลือก (ไม่เรียก API ของ Omise บนหน้าสาธารณะ) */
    public static function paymentMethods(): array
    {
        if (config('gym.payments.driver') !== 'omise') {
            return [];
        }

        $configured = (array) config('services.omise.methods', []);

        return collect(PaymentMethods::all())->only($configured ?: array_keys(PaymentMethods::all()))->all();
    }
}
