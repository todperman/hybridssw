<?php

namespace App\Services\Races;

use App\Enums\RaceStatus;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\User;
use App\Support\RaceDefaults;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * สร้างงานแข่งครั้งใหม่: จากค่าตั้งต้น (ครั้งแรก) หรือคัดลอกจากครั้งก่อน
 *
 * คัดลอกประเภท ราคา ขั้นราคา น้ำหนัก กติกา และหน้าโปรโมตมาให้ครบ เลื่อนวันของขั้นราคาตามวันแข่งใหม่
 * รูปถูกคัดลอกเป็นไฟล์ใหม่ เปลี่ยนรูปของครั้งใหม่แล้วไม่กระทบหน้าของครั้งเก่า
 * ใบสมัคร คูปอง และผลการแข่งไม่ถูกคัดลอก งานใหม่เริ่มเป็นร่างเสมอ
 */
class RaceEditions
{
    public static function nextEditionNumber(): int
    {
        return (int) Race::withTrashed()->max('edition') + 1;
    }

    /** ใส่ประเภทตั้งต้น (เดี่ยว/คู่) ให้งานที่เพิ่งสร้างและยังไม่มีประเภท */
    public function seedCategories(Race $race): void
    {
        if ($race->categories()->exists()) {
            return;
        }

        foreach (RaceDefaults::categories() as $category) {
            $race->categories()->create($category);
        }

        // กำหนดการตั้งต้นผูกช่วงปล่อยตัวกับประเภทที่เพิ่งสร้าง
        $race->update(['schedule' => RaceDefaults::linkSchedule($race->schedule ?? [], $race->categories()->get())]);
    }

    public function next(Race $from, CarbonInterface $eventStartsAt, ?string $slug = null, ?User $actor = null): Race
    {
        $edition = self::nextEditionNumber();
        $slug = $slug ?: 'hybrid-race-'.$edition;
        $shift = $from->event_starts_at ? $from->event_starts_at->diffInSeconds($eventStartsAt, false) : null;
        $move = fn (?CarbonInterface $at) => $at && $shift !== null ? Carbon::instance($at)->addSeconds((int) $shift) : null;

        // โหลดใหม่จากฐานข้อมูล ตัวที่มาจากตารางหลังบ้านมีคอลัมน์นับ (withCount) ติดมาด้วย
        $from = Race::withTrashed()->with('categories')->findOrFail($from->getKey());

        return DB::transaction(function () use ($from, $edition, $slug, $eventStartsAt, $move, $actor) {
            $race = $from->replicate(['slug', 'edition', 'status', 'rules_version', 'results_final_at', 'timing_from_at', 'created_at', 'updated_at', 'deleted_at']);
            $race->fill([
                'slug' => $slug,
                'edition' => $edition,
                'status' => RaceStatus::Draft,
                'rules_version' => 1,
                'event_starts_at' => $eventStartsAt,
                'event_ends_at' => $move($from->event_ends_at),
                // วันเปิด-ปิดรับสมัครต้องตั้งใหม่เสมอ กันงานใหม่เปิดรับเองโดยไม่ตั้งใจ
                'registration_opens_at' => null,
                'registration_closes_at' => null,
                'edit_deadline_at' => null,
                // รับสมัครช่างภาพ/ร้านค้าของครั้งใหม่ปิดไว้ก่อน วันปิดรับต้องตั้งใหม่
                'photographer_settings' => array_merge($from->photographer_settings ?? [], ['open' => false, 'closes_at' => null]),
                'vendor_settings' => array_merge($from->vendor_settings ?? [], ['open' => false, 'closes_at' => null]),
                'hero_image' => $this->copyImage($from->hero_image, $slug),
                'poster_image' => $this->copyImage($from->poster_image, $slug),
                'share_image' => $this->copyImage($from->share_image, $slug),
                'gallery' => collect($from->gallery ?? [])->map(fn ($p) => $this->copyImage($p, $slug))->filter()->values()->all(),
                'sponsors' => collect($from->sponsors ?? [])->map(fn ($s) => array_merge($s, ['logo' => $this->copyImage($s['logo'] ?? null, $slug)]))->all(),
                'stations' => collect($from->stations ?? [])->map(fn ($s) => array_merge($s, ['image' => $this->copyImage($s['image'] ?? null, $slug)]))->all() ?: null,
            ]);
            $race->save();

            $ids = [];

            foreach ($from->categories as $category) {
                $copy = $category->replicate(['race_id', 'created_at', 'updated_at']);
                $copy->race_id = $race->id;
                $copy->price_tiers = collect($category->price_tiers ?? [])->map(fn (array $t) => array_merge($t, [
                    'until' => filled($t['until'] ?? null) ? $move(Carbon::parse($t['until']))?->toDateTimeString() : null,
                ]))->all();
                $copy->save();
                $ids[$category->id] = (string) $copy->id;
            }

            // ช่วงปล่อยตัวในกำหนดการชี้ไปประเภทของครั้งใหม่
            if (filled($race->schedule)) {
                $race->update(['schedule' => collect($race->schedule)->map(fn (array $row) => array_merge($row, [
                    'category_ids' => collect($row['category_ids'] ?? [])->map(fn ($id) => $ids[(int) $id] ?? null)->filter()->values()->all(),
                ]))->all()]);
            }

            AuditLog::record('race.next_edition', $race, null, ['from' => $from->id, 'edition' => $edition], null, $actor);

            return $race;
        });
    }

    protected function copyImage(?string $path, string $slug): ?string
    {
        $disk = Storage::disk('public');

        if (blank($path) || ! $disk->exists($path)) {
            return null;
        }

        $target = 'races/'.$slug.'/'.Str::random(8).'-'.basename($path);
        $disk->copy($path, $target);

        return $target;
    }
}
