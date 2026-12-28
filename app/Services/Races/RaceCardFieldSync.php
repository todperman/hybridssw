<?php

namespace App\Services\Races;

use App\Exceptions\RaceCardConfirmation;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceCardOperation;
use App\Models\RaceEntry;
use App\Models\RaceTimingToken;
use App\Support\RaceFieldDesk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * รับรายการลงทะเบียนและรับคืนการ์ดจากเครื่องในสนาม แล้วทำตามกติกาเดียวกับโต๊ะบนเว็บ (RaceCardService)
 *
 * เว็บเป็นคนตัดสินเสมอ สนามทำได้ตอนเน็ตหลุดแล้วส่งตามมาเป็นลำดับ ผลของแต่ละรายการ:
 * - applied  ทำแล้ว (ส่งซ้ำได้คำตอบเดิม)
 * - confirm  ต้องให้เจ้าหน้าที่ยืนยันก่อน เช่น คนเดิมยังแข่งไม่จบ ยังไม่บันทึก ส่ง id เดิมพร้อม confirmed=true เพื่อทำต่อ
 * - refused  ทำไม่ได้ พร้อมเหตุผลให้เจ้าหน้าที่อ่าน
 */
class RaceCardFieldSync
{
    /** รายการที่ค้างเกินนี้ไม่ทำ (นาฬิกาเครื่องผิดหรือคิวของงานเก่า) */
    private const MAX_AGE_HOURS = 24;

    public function __construct(private readonly RaceCardService $cards) {}

    /**
     * @param  list<mixed>  $operations  ตามลำดับที่ทำในสนาม
     * @return list<array<string, mixed>>
     */
    public function apply(RaceTimingToken $token, array $operations): array
    {
        return array_map(fn (mixed $op) => $this->one($token, is_array($op) ? $op : []), array_values($operations));
    }

    /** @return array<string, mixed> */
    private function one(RaceTimingToken $token, array $op): array
    {
        $race = $token->race;
        $id = self::text($op['id'] ?? null);
        $action = self::text($op['action'] ?? null);
        $minor = self::text($op['minor'] ?? null);

        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) || ! in_array($action, ['register', 'return'], true)
            || ! ctype_digit($minor) || (int) $minor < 1 || (int) $minor > RaceCard::MINOR_MAX) {
            return self::answer($id, RaceCardOperation::REFUSED, 'รายการไม่ครบหรือผิดรูปแบบ');
        }

        $minor = (int) $minor;
        $now = CarbonImmutable::now();
        $at = is_numeric($op['at_ms'] ?? null) ? CarbonImmutable::createFromTimestampMs((int) $op['at_ms']) : null;

        if (! $at || $at->lt($now->subHours(self::MAX_AGE_HOURS)) || $at->gt($now->addMinutes(5))) {
            return self::answer($id, RaceCardOperation::REFUSED, 'เวลาของรายการไม่ถูกต้อง ตรวจนาฬิกาของเครื่องในสนาม');
        }

        $desk = new RaceFieldDesk(mb_substr(self::text($op['operator'] ?? null) ?: 'ไม่ระบุชื่อ', 0, 60), $at->min($now));
        $athlete = $action === 'register' ? $this->athlete($race, self::text($op['reference'] ?? null), self::text($op['position'] ?? null)) : null;
        $save = fn (string $status, ?string $message = null) => $race->cardOperations()->create([
            'race_timing_token_id' => $token->id, 'operation_id' => $id, 'action' => $action, 'minor' => $minor, 'race_athlete_id' => $athlete?->id,
            'operator' => $desk->operator, 'done_at' => $desk->at, 'status' => $status, 'message' => $message ? mb_substr($message, 0, 255) : null,
        ]);

        return DB::transaction(function () use ($race, $id, $action, $minor, $athlete, $desk, $save, $op) {
            // ล็อกก่อนดูว่าเคยทำหรือยัง ส่งซ้ำพร้อมกันสองคำขอจึงทำครั้งเดียว
            Race::whereKey($race->id)->lockForUpdate()->firstOrFail();

            if ($done = $race->cardOperations()->where('operation_id', $id)->first()) {
                return self::answer($id, $done->status, $done->message, $done->athlete?->entry);
            }

            try {
                $card = $action === 'register'
                    ? $this->cards->register($athlete ?? throw new RaceException('ไม่พบผู้แข่งคนนี้ในงาน'), $minor, $desk, (bool) ($op['confirmed'] ?? false))
                    : $this->takeBack($race, $minor, $desk, (bool) ($op['confirmed'] ?? false));
            } catch (RaceCardConfirmation $e) {
                return self::answer($id, 'confirm', $e->getMessage()) + ['confirm' => $e->yes];
            } catch (RaceException $e) {
                $save(RaceCardOperation::REFUSED, $e->getMessage());

                return self::answer($id, RaceCardOperation::REFUSED, $e->getMessage());
            }

            $save(RaceCardOperation::APPLIED);

            return self::answer($id, RaceCardOperation::APPLIED, null, $card->entry()->first());
        });
    }

    /** รับคืน: มีคนรับคืนบนเว็บไปก่อนแล้วถือว่าสำเร็จ */
    private function takeBack(Race $race, int $minor, RaceFieldDesk $desk, bool $confirmed): RaceCard
    {
        $last = $race->cards()->where('minor', $minor)->latest('id')->first();

        return $last && ! $race->cards()->held()->where('minor', $minor)->exists()
            ? $last
            : $this->cards->returnByMinor($race, $minor, $desk, $confirmed);
    }

    private function athlete(Race $race, string $reference, string $position): ?RaceAthlete
    {
        return $race->entries()->where('reference', $reference)->first()?->athletes()->where('position', (int) $position)->first();
    }

    /** @return array<string, mixed> */
    private static function answer(string $id, string $status, ?string $message = null, ?RaceEntry $entry = null): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message, 'bib_label' => $entry?->bibLabel()];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
