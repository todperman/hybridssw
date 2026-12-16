<?php

use App\Support\RaceDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * กำหนดการวันงานแบบช่วงปล่อยตัวต่อประเภท (16 ธ.ค. 2569)
 * แถวกำหนดการมีเวลาจบและผูกกับประเภทได้ และมีหมายเหตุใต้กำหนดการ
 * งานที่ยังไม่มีกำหนดการได้กำหนดการตามที่เจ้าของงานให้มา ผูกกับประเภทที่มีอยู่แล้ว
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('races', 'schedule_note')) {
            Schema::table('races', function (Blueprint $table) {
                $table->text('schedule_note')->nullable()->after('schedule');
            });
        }

        DB::table('races')->orderBy('id')->each(function (object $race) {
            $schedule = json_decode((string) $race->schedule, true);

            if (! empty($schedule)) {
                return;
            }

            $categories = DB::table('race_categories')->where('race_id', $race->id)->get(['id', 'team_size', 'gender_rule', 'max_age']);

            DB::table('races')->where('id', $race->id)->update([
                'schedule' => json_encode(RaceDefaults::schedule($categories), JSON_UNESCAPED_UNICODE),
                'schedule_note' => $race->schedule_note ?? RaceDefaults::scheduleNote(),
            ]);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('races', 'schedule_note')) {
            Schema::table('races', function (Blueprint $table) {
                $table->dropColumn('schedule_note');
            });
        }
    }
};
