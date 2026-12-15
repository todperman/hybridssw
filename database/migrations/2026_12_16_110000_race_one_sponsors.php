<?php

use App\Support\RaceDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hybrid Race ครั้งที่ 1: เพิ่มผู้สนับสนุน เทศบาลนครนครสวรรค์ และ Seara Sports Systems (เจ้าของงาน 15 ธ.ค. 2569)
 * ต่อท้ายรายชื่อเดิม ไม่ทับผู้สนับสนุนที่แอดมินใส่หรือแก้ไว้ ชื่อที่มีอยู่แล้วข้ามไป
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addSponsors();
    }

    public function addSponsors(): void
    {
        foreach (DB::table('races')->where('edition', 1)->whereNull('deleted_at')->get(['id', 'sponsors']) as $race) {
            $sponsors = json_decode((string) $race->sponsors, true) ?: [];
            $names = collect($sponsors)->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->all();

            foreach (RaceDefaults::SPONSORS as $s) {
                if (! in_array(mb_strtolower($s['name']), $names, true)) {
                    $sponsors[] = ['name' => $s['name'], 'url' => $s['url'], 'logo' => RaceDefaults::sponsorLogo($s['file'])];
                }
            }

            DB::table('races')->where('id', $race->id)->update(['sponsors' => json_encode(array_values($sponsors), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }

    public function down(): void {}
};
