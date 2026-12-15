<?php

namespace App\Support;

use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Rules\SignatureImage;
use App\Rules\ThaiPhone;
use Illuminate\Validation\Rule;

/**
 * ฟอร์มเซ็นแบบรับทราบความเสี่ยง (partials/consent-sign) ใช้ร่วมกันทุกหน้า: สมัคร ผู้แข่งยืนยันเอง และหน้าใบสมัคร
 *
 * ต้องเลื่อนอ่านแบบจนจบก่อน (read) จึงติ๊กยอมรับและเซ็นได้
 * ผู้แข่งพิมพ์ชื่อ–นามสกุลให้ตรงกับชื่อผู้แข่ง แล้ววาดลายเซ็น ผู้ปกครองกรอกชื่อ ความเกี่ยวข้อง เบอร์ แล้ววาดลายเซ็น
 */
class RaceConsentForm
{
    public static function blank(): array
    {
        return [
            'read' => false,
            'agree' => false,
            'signer_name' => '',
            'signature' => '',
            'guardian_name' => '',
            'guardian_relationship' => '',
            'guardian_phone' => '',
            'guardian_agree' => false,
            'guardian_signature' => '',
            // แบบใบที่สองของประเภทเด็กคู่: ผู้ปกครองคนเดียวกับใบแรก ใช้ชื่อและลายเซ็นเดิม
            'same_as_first' => false,
            // เซ็นบนเครื่องของผู้สมัคร: ผู้แข่งติ๊กยอมรับกติกาเองด้วย (ปกติยอมรับตอนเปิดลิงก์ของตัวเอง)
            'accept_rules' => false,
        ];
    }

    /** กฎเพิ่มเมื่อผู้แข่งเซ็นบนเครื่องของผู้สมัคร: ต้องยอมรับกติกาการแข่งขันเองด้วย */
    public static function inPersonRules(string $prefix): array
    {
        return [$prefix.'.accept_rules' => ['accepted']];
    }

    public static function inPersonMessages(string $prefix, string $firstName): array
    {
        return [$prefix.'.accept_rules.accepted' => 'ให้ '.$firstName.' ติ๊กยอมรับกติกาการแข่งขันด้วย'];
    }

    public static function athleteSigns(string $requirement): bool
    {
        return $requirement !== RaceConsent::GUARDIAN;
    }

    public static function guardianSigns(string $requirement): bool
    {
        return $requirement !== RaceConsent::SELF;
    }

    /**
     * @param  string  $prefix  ชื่อ property ของ Livewire เช่น consents.0 หรือ consent
     * @param  string  $athleteName  ชื่อ–นามสกุลของผู้แข่งตามใบสมัคร
     */
    public static function rules(string $prefix, string $requirement, string $athleteName): array
    {
        $p = $prefix.'.';
        $rules = [$p.'read' => ['accepted']];

        if (self::athleteSigns($requirement)) {
            $rules += [
                $p.'agree' => ['accepted'],
                $p.'signer_name' => ['required', 'string', 'max:250', function ($attr, $value, $fail) use ($athleteName) {
                    if (RaceAthlete::nameKey($value) !== RaceAthlete::nameKey($athleteName)) {
                        $fail('พิมพ์ชื่อ–นามสกุลให้ตรงกับผู้แข่ง: '.$athleteName);
                    }
                }],
                $p.'signature' => ['required', new SignatureImage],
            ];
        }

        if (self::guardianSigns($requirement)) {
            $rules += [
                $p.'guardian_name' => ['required', 'string', 'max:160', function ($attr, $value, $fail) use ($athleteName) {
                    if (RaceAthlete::nameKey($value) === RaceAthlete::nameKey($athleteName)) {
                        $fail('ผู้ปกครองต้องเป็นคนละคนกับผู้แข่ง');
                    }
                }],
                $p.'guardian_relationship' => ['required', Rule::in(array_keys(RaceConsent::RELATIONSHIPS))],
                $p.'guardian_phone' => ['required', 'string', new ThaiPhone],
                $p.'guardian_agree' => ['accepted'],
                $p.'guardian_signature' => ['required', new SignatureImage],
            ];
        }

        return $rules;
    }

    public static function messages(string $prefix): array
    {
        $p = $prefix.'.';

        return [
            $p.'read.accepted' => 'เลื่อนอ่านแบบให้จบก่อน แล้วจึงยอมรับและเซ็น',
            $p.'agree.accepted' => 'ติ๊กยืนยันว่าได้อ่านและเข้าใจความเสี่ยง',
            $p.'signer_name.required' => 'พิมพ์ชื่อ–นามสกุลของผู้แข่งเพื่อลงนาม',
            $p.'signature.required' => 'เซ็นชื่อในช่องลายเซ็น',
            $p.'guardian_name.required' => 'กรอกชื่อ–นามสกุลของผู้ปกครอง',
            $p.'guardian_relationship.required' => 'เลือกความเกี่ยวข้องกับผู้แข่ง',
            $p.'guardian_phone.required' => 'กรอกเบอร์มือถือของผู้ปกครอง',
            $p.'guardian_agree.accepted' => 'ผู้ปกครองติ๊กยืนยันว่ามีอำนาจให้ความยินยอม',
            $p.'guardian_signature.required' => 'ผู้ปกครองเซ็นชื่อในช่องลายเซ็น',
        ];
    }

    public static function names(string $prefix): array
    {
        $p = $prefix.'.';

        return [
            $p.'signer_name' => 'ชื่อผู้ลงนาม',
            $p.'signature' => 'ลายเซ็น',
            $p.'guardian_name' => 'ชื่อผู้ปกครอง',
            $p.'guardian_relationship' => 'ความเกี่ยวข้อง',
            $p.'guardian_phone' => 'เบอร์ผู้ปกครอง',
            $p.'guardian_signature' => 'ลายเซ็นผู้ปกครอง',
        ];
    }

    /** ข้อความทั้งฉบับที่ผู้ลงนามเห็น เก็บไว้กับแบบที่เซ็น (แก้ข้อความในหลังบ้านทีหลังไม่กระทบ) */
    public static function document(Race $race, string $requirement, string $athleteName, string $categoryName, ?string $guardianName = null): string
    {
        $lines = [
            'แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน',
            $race->consentHeading(),
            '',
            'ชื่อ–นามสกุลผู้เข้าแข่งขัน: '.$athleteName,
            'ประเภทการแข่งขัน: '.$categoryName,
            '',
            ...collect($race->consentParagraphs())->flatMap(fn ($p) => [$p, ''])->all(),
        ];

        if (self::athleteSigns($requirement)) {
            $lines[] = '[✓] '.trim((string) $race->consent_statement);
            $lines[] = '';
        }

        if (self::guardianSigns($requirement)) {
            $lines[] = 'สำหรับผู้สมัครที่ยังเป็นผู้เยาว์';
            $lines[] = $race->consentGuardianText($guardianName, $athleteName);
            $lines[] = '[✓] '.trim((string) $race->consent_guardian_statement);
            $lines[] = '';
        }

        $lines[] = 'ฉบับที่ '.$race->consent_version;

        return implode("\n", $lines);
    }
}
