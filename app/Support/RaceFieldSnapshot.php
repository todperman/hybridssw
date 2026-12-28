<?php

namespace App\Support;

use App\Enums\RaceEntryStatus;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceResult;
use Carbon\CarbonInterface;

/**
 * ทุกอย่างที่เครื่องในสนามต้องรู้เพื่อลงทะเบียนการ์ดและแสดงผลสดเองได้แม้เน็ตหลุด (GET sync)
 * รวมกับเวลาที่เครื่องอ่านส่งมา ได้ผลเดียวกับ RaceLiveBoard ของเว็บ (tools/race-bridge/race_board.py คำนวณ)
 * แก้กติกาใน RaceTimeline หรือ RaceLiveBoard เมื่อไร RaceFieldBoardTest จะไม่ผ่านจนกว่าจะแก้ฝั่งสนามตาม
 *
 * ไม่มีเบอร์โทร อีเมล หรือข้อมูลสุขภาพ เวลาทั้งหมดเป็น epoch มิลลิวินาที id ใช้จับคู่ภายในข้อมูลชุดนี้เท่านั้น
 */
final class RaceFieldSnapshot
{
    /** @return array<string, mixed> */
    public static function build(Race $race): array
    {
        $entries = $race->entries()->where('status', RaceEntryStatus::Confirmed->value)->with('athletes')->orderBy('id')->get();
        $cards = $race->cards()->orderBy('id')->with(['athlete:id,position', 'entry:id,reference'])->get();

        return [
            'race' => [
                'slug' => $race->slug,
                'title' => $race->title(),
                'live_url' => route('race.live', $race->slug),
                // เริ่มนับเวลาตั้งแต่ เครื่องในสนามเลือกเองตามวันนั้น ข้อมูลที่ดึงไว้ก่อนวันแข่งจึงใช้ได้ (Race::timingFrom)
                'day_ms' => self::ms($race->event_starts_at?->copy()->startOfDay()),
                'timing_from_ms' => self::ms($race->timing_from_at),
                'pair_gap_ms' => $race->pairGapMs(),
                'run_laps' => $race->runLaps(),
                'finish_laps' => $race->finishLaps(),
                'final' => $race->results_final_at !== null,
                'card_numbers' => (string) $race->card_numbers,
                'checkpoints' => RaceCourse::checkpoints($race),
                'stations' => array_map(fn (array $s) => ['name' => $s['name'], 'icon' => $s['icon'] ?? 'kettlebell'], $race->stationList()),
                'readers' => (object) $race->readers()->orderBy('code')->pluck('checkpoint', 'code')->all(),
                'categories' => $race->categories()->reorder()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RaceCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'team' => $c->isTeam(),
                    'active' => (bool) $c->is_active,
                    'window' => $race->startWindow($c->id)['range'] ?? null,
                ])->values()->all(),
            ],
            'entries' => $entries->map(fn (RaceEntry $e) => [
                'id' => $e->id,
                'reference' => $e->reference,
                'bib' => $e->bib,
                'bib_label' => $e->bibLabel(),
                'category_id' => $e->race_category_id,
                'name' => $e->screenName(),
                'people' => $e->screenPeople(),
                'people_full' => $e->screenPeople(full: true),
                'checked_in' => $e->checked_in_at !== null,
                'athletes' => $e->athletes->sortBy('position')->values()->map(fn (RaceAthlete $a) => [
                    'position' => $a->position,
                    'name' => $a->fullName(),
                    'nickname' => $a->nickname,
                    'initial' => RaceAthletePhoto::initial($a->first_name),
                    'photo' => $a->photoUrl() ? url($a->photoUrl()) : null,
                ])->all(),
            ])->all(),
            'uses_cards' => $cards->isNotEmpty(),
            // ทุกครั้งที่การ์ดเคยถูกถือ รวมใบที่คืนแล้ว ยกเว้นที่ลงผิดคน
            'cards' => $cards->reject(fn (RaceCard $c) => $c->release_reason === RaceCard::MISTAKE)->values()->map(fn (RaceCard $c) => [
                'id' => $c->id,
                'minor' => $c->minor,
                'entry_id' => $c->race_entry_id,
                'reference' => $c->entry?->reference,
                'position' => $c->athlete?->position,
                'from_ms' => self::ms($c->countsFrom()),
                'until_ms' => self::ms($c->released_at),
                'reason' => $c->release_reason,
                'seen' => $c->verified_at !== null,
            ])->all(),
            'partner_finishes' => (object) $race->passings()->where('event_id', 'like', RacePassing::STAFF_FINISH.'%')->get(['event_id', 'passed_at'])
                ->mapWithKeys(fn (RacePassing $p) => [substr($p->event_id, strlen(RacePassing::STAFF_FINISH)) => self::ms($p->passed_at)])->all(),
            'results' => (object) $race->results()->get()->mapWithKeys(fn (RaceResult $r) => [(string) $r->race_entry_id => [
                'status' => $r->status,
                'total_ms' => $r->total_ms,
                'rank' => $r->rank_category,
            ]])->all(),
        ];
    }

    private static function ms(?CarbonInterface $at): ?int
    {
        return $at ? (int) $at->getTimestampMs() : null;
    }
}
