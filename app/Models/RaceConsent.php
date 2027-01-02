<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขันที่เซ็นแล้วหนึ่งใบ (หนึ่งใบต่อผู้แข่งหนึ่งคน)
 *
 * document คือข้อความทั้งฉบับที่ผู้ลงนามเห็นตอนเซ็น document_hash คือ sha256 ของเอกสารรวมผู้ลงนามและลายเซ็น
 * ใช้ยืนยันว่าแบบไม่ถูกแก้หลังเซ็น ใบล่าสุดที่ยังไม่ถูกยกเลิกคือใบที่ใช้
 *
 * ผู้ลงนามขึ้นกับผู้แข่ง (requirement)
 *   self           ผู้แข่งอายุ 20 ปีขึ้นไป เซ็นเอง
 *   self_guardian  ประเภทผู้ใหญ่แต่อายุยังไม่ถึง 20 ปี (ยังไม่บรรลุนิติภาวะ) ผู้แข่งและผู้ปกครองเซ็นร่วมกัน
 *   guardian       ประเภทเด็ก ผู้ปกครองเซ็นแทน
 */
class RaceConsent extends Model
{
    public const SELF = 'self';

    public const SELF_GUARDIAN = 'self_guardian';

    public const GUARDIAN = 'guardian';

    public const METHOD_ONLINE = 'online';

    public const METHOD_PAPER = 'paper';

    /** ผู้แข่งเซ็นเองบนเครื่องของผู้สมัคร (อยู่ด้วยกัน) ไม่ได้ใช้บัญชีของตัวเอง signed_by_user_id คือเจ้าของเครื่อง */
    public const METHOD_IN_PERSON = 'in_person';

    /** บรรลุนิติภาวะเมื่ออายุครบ 20 ปีบริบูรณ์ (ป.พ.พ. มาตรา 19) */
    public const ADULT_AGE = 20;

    public const RELATIONSHIPS = [
        'father' => 'บิดา',
        'mother' => 'มารดา',
        'guardian' => 'ผู้ปกครองตามกฎหมาย',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'athlete_signs' => 'boolean',
            'guardian_required' => 'boolean',
            'athlete_birth_date' => 'date',
            'read_at' => 'datetime',
            'signed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class)->withTrashed();
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(RaceEntry::class, 'race_entry_id');
    }

    public function athlete(): BelongsTo
    {
        return $this->belongsTo(RaceAthlete::class, 'race_athlete_id')->withTrashed();
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by_user_id');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    /** เลขอ้างอิงของแบบ อ่านออกเสียงได้ไม่สับสน เช่น CF-7KQ2M9XA */
    public static function newReference(): string
    {
        do {
            $code = 'CF-'.collect(range(1, 8))->map(fn () => '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)])->implode('');
        } while (static::where('reference', $code)->exists());

        return $code;
    }

    public function requirement(): string
    {
        return match (true) {
            ! $this->athlete_signs => self::GUARDIAN,
            $this->guardian_required => self::SELF_GUARDIAN,
            default => self::SELF,
        };
    }

    /** ใช้แทนสิ่งที่ผู้แข่งต้องเซ็นตอนนี้ได้ไหม (แบบกระดาษที่ทีมงานรับไว้ใช้ได้ทุกกรณี) */
    public function covers(string $required): bool
    {
        if ($this->method === self::METHOD_PAPER) {
            return true;
        }

        return match ($required) {
            self::SELF => $this->athlete_signs,
            self::SELF_GUARDIAN => $this->athlete_signs && $this->guardian_required,
            self::GUARDIAN => $this->guardian_required,
            default => false,
        };
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function isPaper(): bool
    {
        return $this->method === self::METHOD_PAPER;
    }

    public function isInPerson(): bool
    {
        return $this->method === self::METHOD_IN_PERSON;
    }

    /** เซ็นอย่างไร เช่น "เซ็นออนไลน์" "เซ็นบนเครื่องของ ครูอาร์ต" "แบบกระดาษ" */
    public function methodLabel(): string
    {
        return match ($this->method) {
            self::METHOD_PAPER => 'แบบกระดาษ',
            self::METHOD_IN_PERSON => 'เซ็นบนเครื่องของ '.($this->signer?->displayName() ?? 'ผู้สมัคร'),
            default => 'เซ็นออนไลน์',
        };
    }

    public function relationshipLabel(): ?string
    {
        return self::RELATIONSHIPS[$this->guardian_relationship] ?? $this->guardian_relationship;
    }

    public function url(): string
    {
        return route('race.consent', $this->reference);
    }

    /**
     * แยกข้อความที่เก็บไว้ตอนเซ็น (RaceConsentForm::document()) เป็นส่วน ๆ สำหรับหน้าพิมพ์
     * แสดงจากข้อความที่เก็บไว้เสมอ แก้ข้อความในหลังบ้านทีหลังไม่กระทบแบบที่เซ็นแล้ว
     *
     * @return array{title: string, heading: string, fields: array<string, string>, paragraphs: array<int, string>, statement: ?string, guardian: ?array{text: string, statement: ?string}, version: ?string}
     */
    public function documentBlocks(): array
    {
        $blocks = collect(preg_split('/\n\s*\n/u', trim((string) $this->document)))->map(fn ($b) => array_values(array_filter(array_map('trim', explode("\n", $b)), 'strlen')));
        $out = ['title' => '', 'heading' => '', 'fields' => [], 'paragraphs' => [], 'statement' => null, 'guardian' => null, 'version' => null];

        foreach ($blocks as $i => $lines) {
            $first = $lines[0] ?? '';

            if ($i === 0) {
                $out['title'] = $first;
                $out['heading'] = $lines[1] ?? '';
            } elseif ($i === 1 && str_contains($first, ':')) {
                foreach ($lines as $line) {
                    [$label, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
                    $out['fields'][$label] = $value;
                }
            } elseif (str_starts_with($first, '[✓]')) {
                $out['statement'] = trim(mb_substr($first, 3));
            } elseif ($first === 'สำหรับผู้สมัครที่ยังเป็นผู้เยาว์') {
                $out['guardian'] = [
                    'text' => $lines[1] ?? '',
                    'statement' => isset($lines[2]) ? trim(preg_replace('/^\[✓\]/u', '', $lines[2])) : null,
                ];
            } elseif (str_starts_with($first, 'ฉบับที่')) {
                $out['version'] = $first;
            } else {
                $out['paragraphs'][] = implode(' ', $lines);
            }
        }

        return $out;
    }

    /** เบอร์ผู้ปกครองแบบปิดบางส่วน สำหรับหน้าที่ผู้แข่งคนอื่นในใบเห็นได้ เช่น 089-xxx-8888 */
    public function maskedGuardianPhone(): ?string
    {
        $p = preg_replace('/\D+/', '', (string) $this->guardian_phone);

        return $p === '' ? null : substr($p, 0, 3).'-xxx-'.substr($p, -4);
    }

    /** ผู้ลงนามที่แสดงในรายการ เช่น "สมชาย ใจดี" หรือ "สมศรี ใจดี (มารดา)" */
    public function signedByLabel(): string
    {
        if ($this->isPaper()) {
            return 'แบบกระดาษ'.($this->guardian_name ? ' · '.$this->guardian_name : '');
        }

        return collect([
            $this->athlete_signs ? $this->signer_name : null,
            $this->guardian_required ? $this->guardian_name.' ('.$this->relationshipLabel().')' : null,
        ])->filter()->implode(' และ ').($this->isInPerson() ? ' บนเครื่องของ '.($this->signer?->displayName() ?? 'ผู้สมัคร') : '');
    }
}
