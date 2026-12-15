<?php

namespace App\Support;

use App\Enums\Gender;
use App\Models\RaceAthlete;
use App\Rules\ThaiPhone;
use Illuminate\Validation\Rule;

/**
 * กฎตรวจฟอร์มข้อมูลผู้แข่ง (partials/athlete-form) ใช้ร่วมกันทุกหน้า: สมัคร ผู้แข่งยืนยันเอง และแก้ข้อมูล
 * วันเกิดกรอกเป็น วัน/เดือน/ปี พ.ศ. แยกช่อง แล้วประกอบเป็นวันที่ด้วย birthDate()
 */
class RaceAthleteForm
{
    /**
     * @param  string  $prefix  ชื่อ property ของ Livewire เช่น athletes.0 หรือ form
     * @param  array<int, string>  $sizes
     * @param  array<string, mixed>  $data  ค่าปัจจุบันของฟอร์ม (ใช้ตรวจวันเกิดและเบอร์ฉุกเฉิน)
     * @param  bool  $minor  ผู้แข่งประเภทเด็ก: อีเมลและเบอร์ของเด็กไม่บังคับ (ติดต่อผ่านผู้ปกครอง)
     */
    public static function rules(string $prefix, array $sizes, array $data, bool $minor = false): array
    {
        $p = $prefix.'.';

        return [
            $p.'first_name' => ['required', 'string', 'max:120'],
            $p.'last_name' => ['required', 'string', 'max:120'],
            $p.'nickname' => ['nullable', 'string', 'max:60'],
            $p.'gender' => ['required', Rule::in([Gender::Male->value, Gender::Female->value])],
            $p.'bd_day' => ['required', 'integer', 'between:1,31'],
            $p.'bd_month' => ['required', 'integer', 'between:1,12'],
            $p.'bd_year' => ['required', 'integer', 'between:2440,'.(now()->year + 543),
                function ($attr, $value, $fail) use ($data) {
                    if (! self::birthDate($data)) {
                        $fail('วันเกิดไม่ถูกต้อง');
                    }
                }],
            $p.'email' => [$minor ? 'nullable' : 'required', 'email:rfc,filter', 'max:255'],
            $p.'phone' => [$minor ? 'nullable' : 'required', 'string', new ThaiPhone],
            // งานที่ไม่แจกเสื้อส่งไซซ์มาเป็นค่าว่าง ไม่ต้องเลือก
            $p.'shirt_size' => $sizes ? ['required', Rule::in($sizes)] : ['nullable'],
            $p.'emergency_name' => ['required', 'string', 'max:160'],
            $p.'emergency_phone' => ['required', 'string', new ThaiPhone,
                function ($attr, $value, $fail) use ($data) {
                    if (filled($data['phone'] ?? null) && ThaiPhone::digits($value) === ThaiPhone::digits($data['phone'])) {
                        $fail('เบอร์ผู้ติดต่อฉุกเฉินต้องเป็นของคนอื่น ไม่ใช่เบอร์ของผู้แข่งเอง');
                    }
                }],
            $p.'medical_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public static function names(string $prefix): array
    {
        $labels = [
            'first_name' => 'ชื่อ', 'last_name' => 'นามสกุล', 'nickname' => 'ชื่อเล่น', 'gender' => 'เพศ',
            'bd_day' => 'วันเกิด', 'bd_month' => 'เดือนเกิด', 'bd_year' => 'ปีเกิด', 'email' => 'อีเมล',
            'phone' => 'เบอร์มือถือ', 'shirt_size' => 'ไซซ์เสื้อ', 'emergency_name' => 'ชื่อผู้ติดต่อฉุกเฉิน',
            'emergency_phone' => 'เบอร์ผู้ติดต่อฉุกเฉิน', 'medical_note' => 'ข้อมูลสุขภาพ',
        ];

        return collect($labels)->mapWithKeys(fn ($label, $key) => [$prefix.'.'.$key => $label])->all();
    }

    /** วัน/เดือน/ปี พ.ศ. → Y-m-d หรือ null ถ้าไม่ใช่วันที่จริง */
    public static function birthDate(array $data): ?string
    {
        $y = (int) ($data['bd_year'] ?? 0) - 543;
        $m = (int) ($data['bd_month'] ?? 0);
        $d = (int) ($data['bd_day'] ?? 0);

        return checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;
    }

    /** ค่าเริ่มต้นของฟอร์มจากผู้แข่งที่บันทึกไว้แล้ว */
    public static function fromAthlete(?RaceAthlete $a): array
    {
        return [
            'first_name' => $a?->first_name ?? '',
            'last_name' => $a?->last_name ?? '',
            'nickname' => $a?->nickname ?? '',
            'gender' => $a?->gender ?? '',
            'bd_day' => $a?->birth_date?->day ?? '',
            'bd_month' => $a?->birth_date?->month ?? '',
            'bd_year' => $a?->birth_date ? $a->birth_date->year + 543 : '',
            'email' => $a?->email ?? '',
            'phone' => $a?->phone ?? '',
            'shirt_size' => $a?->shirt_size ?? '',
            'emergency_name' => $a?->emergency_name ?? '',
            'emergency_phone' => $a?->emergency_phone ?? '',
            'medical_note' => $a?->medical_note ?? '',
        ];
    }
}
