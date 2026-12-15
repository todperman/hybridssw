<?php

namespace App\Support;

use App\Models\RaceAthlete;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * ลิงก์ชวนผู้แข่ง (/race/join/{token}) ที่ผู้สมัครส่งให้คู่หรือคนที่สมัครให้ เปิดเพื่อเซ็นแบบยินยอมของตัวเอง
 *
 * คนที่เปิดลิงก์ส่วนใหญ่ยังไม่มีบัญชี จึงพาไปหน้าสร้างบัญชีนักกีฬา (เติมชื่อและอีเมลที่ผู้สมัครกรอกให้)
 * ถ้าอีเมลนั้นมีบัญชีแล้วพาไปหน้าเข้าสู่ระบบแทน เสร็จแล้วกลับมาที่ลิงก์เดิม (url.intended)
 */
class RaceInvite
{
    /** ผู้แข่งที่ลิงก์นี้ชวนอยู่ ถ้ายังใช้ได้ (ใบยังถือที่อยู่ และที่นั่งยังไม่ผูกบัญชี) */
    public static function find(?string $token): ?RaceAthlete
    {
        if (blank($token)) {
            return null;
        }

        $athlete = RaceAthlete::where('claim_token', $token)->with('entry.user', 'entry.race', 'entry.category')->first();

        return $athlete && ! $athlete->user_id && $athlete->entry?->holdsPlace() ? $athlete : null;
    }

    /** ลิงก์ชวนที่รอให้กลับไปหลังเข้าสู่ระบบหรือสร้างบัญชี */
    public static function pending(): ?RaceAthlete
    {
        $path = (string) parse_url((string) session('url.intended'), PHP_URL_PATH);

        return preg_match('#/race/join/([A-Za-z0-9]+)$#', $path, $m) ? self::find($m[1]) : null;
    }

    public static function hasAccount(RaceAthlete $athlete): bool
    {
        return filled($athlete->email) && User::where('email', trim((string) $athlete->email))->exists();
    }

    /** คนที่ยังไม่เข้าสู่ระบบเปิดลิงก์ชวน: ยังไม่มีบัญชีไปสร้างบัญชี มีแล้วไปเข้าสู่ระบบ */
    public static function guestRedirect(Request $request): string
    {
        if ($request->routeIs('race.athlete') && ($athlete = self::find((string) $request->route('token'))) && ! self::hasAccount($athlete)) {
            return route('race.signup');
        }

        return route('login');
    }

    /**
     * ข้อความบอกคนที่มาจากลิงก์ชวนว่าใครสมัครให้ และต้องทำอะไรต่อ
     * $action: 'เข้าสู่ระบบด้วยบัญชี' (หน้าเข้าสู่ระบบ) หรือ 'สร้างบัญชี' (หน้าสร้างบัญชี)
     */
    public static function note(RaceAthlete $athlete, string $action = 'เข้าสู่ระบบด้วยบัญชี'): string
    {
        $entry = $athlete->entry;
        $by = $entry->user?->displayName() ?? 'ผู้สมัคร';

        // เซ็นแล้วบนเครื่องของผู้สมัคร มาเพื่อผูกบัญชีอย่างเดียว
        $why = match (true) {
            $athlete->hasConfirmed() => 'เพื่อเห็นใบสมัครและ E-ticket ในบัญชีของตัวเอง ไม่ต้องเซ็นซ้ำ',
            $entry->race->consentEnabled() => 'เพื่ออ่านและเซ็นแบบยินยอม',
            default => 'เพื่อยืนยันการลงแข่ง',
        };

        return $by.' สมัคร '.$entry->race->title().' ประเภท '.$entry->category->name.' ให้ '.$athlete->fullName()
            .' '.$action.'ของ '.$athlete->first_name.' เอง'.$why;
    }
}
