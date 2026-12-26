<?php

use App\Http\Controllers\GuideController;
use App\Http\Controllers\GuidePdfController;
use App\Http\Controllers\OmiseReturnController;
use App\Http\Controllers\OmiseWebhookController;
use App\Http\Controllers\PayoutStatementController;
use App\Http\Controllers\PublicPageController;
use App\Http\Controllers\RaceApplicationReturnController;
use App\Http\Controllers\RaceConsentController;
use App\Http\Controllers\RaceCouponCardsController;
use App\Http\Controllers\RaceOmiseReturnController;
use App\Http\Controllers\RacePageController;
use App\Http\Controllers\RacePhotoPreviewController;
use App\Http\Middleware\EnsureMemberIsApproved;
use App\Http\Middleware\EnsureUserIsTrainer;
use App\Livewire\Actions\Logout;
use App\Livewire\Member\JoinGym;
use App\Livewire\MemberRegistration;
use App\Livewire\Race\ApplicationForm;
use App\Livewire\Race\ApplicationPage;
use App\Livewire\Race\AthleteJoin;
use App\Livewire\Race\Cards as RaceCards;
use App\Livewire\Race\EntryPage;
use App\Livewire\Race\Live as RaceLive;
use App\Livewire\Race\Monitor as RaceMonitor;
use App\Livewire\Race\MyEntries;
use App\Livewire\Race\RacerSignup;
use App\Livewire\Race\Registration;
use App\Livewire\Reservations\AvailabilityCalendar;
use App\Livewire\Reservations\BookingWizard;
use App\Livewire\Reservations\ReservationDetail;
use App\Livewire\Reservations\ReservationList;
use App\Livewire\TeamJoin;
use App\Livewire\Trainer\AvailabilityPlanner;
use App\Livewire\Trainer\Earnings;
use App\Livewire\Trainer\PendingApproval;
use App\Livewire\Trainer\TeamRoster;
use App\Livewire\TrainerRegistration;
use Illuminate\Support\Facades\Route;

// หน้าแรก: คนที่ยังไม่ล็อกอินเห็นหน้า "บริการและราคา" (ผู้ตรวจของผู้ให้บริการรับชำระเงินต้องเห็นบริการ ราคา ติดต่อ และนโยบาย
// โดยไม่ต้องมีบัญชี) คนที่ล็อกอินอยู่แล้วไปหน้าของบทบาทตัวเอง
Route::get('/', fn () => auth()->check()
    ? redirect()->route('dashboard')
    : redirect()->route('public.services')
)->name('home');

// หน้าสาธารณะ: บริการและราคา ติดต่อ นโยบาย (ข้อกำหนดของผู้ให้บริการรับชำระเงิน) เปิดได้โดยไม่ต้องล็อกอิน
Route::get('services', [PublicPageController::class, 'services'])->name('public.services');
Route::get('contact', [PublicPageController::class, 'contact'])->name('public.contact');
Route::get('policies/{key}', [PublicPageController::class, 'policy'])->whereIn('key', ['refund', 'privacy', 'terms'])->name('public.policy');

// งานแข่ง Srisawan Hybrid Race: หน้าโปรโมตเปิดได้ทุกคน สมัครต้องมีบัญชีก่อน
// /race พาไปงานที่กำลังประกาศอยู่ เส้นทางคำเฉพาะต้องมาก่อน {slug}
Route::prefix('race')->name('race.')->group(function () {
    Route::get('/', [RacePageController::class, 'current'])->name('index');
    Route::get('signup', RacerSignup::class)->middleware('guest')->name('signup');
    Route::post('logout', function (Logout $logout) {
        $logout();

        return redirect()->route('race.index');
    })->middleware('auth')->name('logout');

    Route::middleware('auth')->group(function () {
        Route::get('my', MyEntries::class)->name('my');
        Route::get('entries/{reference}', EntryPage::class)->name('entry');
        Route::get('entries/{reference}/payment-return', RaceOmiseReturnController::class)->name('payment-return');
        // แบบรับทราบความเสี่ยงที่เซ็นแล้ว หน้าพิมพ์ A4 (ทุกคนในใบ หรือทีละใบ)
        Route::get('entries/{reference}/consents', [RaceConsentController::class, 'entry'])->name('entry.consents');
        Route::get('consents/{reference}', [RaceConsentController::class, 'show'])->name('consent');
        Route::get('join/{token}', AthleteJoin::class)->name('athlete');
        // ใบสมัครช่างภาพ/ร้านค้า: สถานะ ชำระค่าธรรมเนียม และบัตร
        Route::get('applications/{reference}', ApplicationPage::class)->name('application');
        Route::get('applications/{reference}/payment-return', RaceApplicationReturnController::class)->name('application.payment-return');
        // รูปตัวอย่างของรูปโปรไฟล์ที่เพิ่งเลือก (แทนลิงก์ของ Livewire ที่เซิร์ฟเวอร์จริงบล็อก)
        Route::get('photo-preview', RacePhotoPreviewController::class)->name('photo-preview');
        // แดชบอร์ดของทีมจัดงาน (เปิดได้เฉพาะบัญชีหลังบ้าน ตรวจใน component)
        Route::get('{slug}/monitor', RaceMonitor::class)->name('monitor');
        // โต๊ะลงทะเบียนการ์ดจับเวลา (บัญชีหลังบ้านเท่านั้น ตรวจใน component)
        Route::get('{slug}/cards', RaceCards::class)->name('cards');
    });

    Route::get('{slug}', [RacePageController::class, 'show'])->name('show');
    Route::get('{slug}/rules', [RacePageController::class, 'rules'])->name('rules');
    Route::get('{slug}/live', RaceLive::class)->name('live');
    Route::get('{slug}/register', Registration::class)->middleware('race.account')->name('register');
    // รับสมัครช่างภาพและร้านค้า: ข้อมูลเปิดดูได้ทุกคน กรอกใบสมัครต้องมีบัญชี
    Route::get('{slug}/{kind}', ApplicationForm::class)->whereIn('kind', ['photographers', 'vendors'])->name('apply');
});

// คนทั่วไปสมัครสมาชิกเอง แล้วจองยิมเอง (ปิดได้ด้วย GYM_REGISTRATION_PUBLIC=false)
Route::get('register', MemberRegistration::class)
    ->middleware('guest')
    ->name('register');

// สมัครเป็นเทรนเนอร์ (ภายในอนุมัติอัตโนมัติ ภายนอกรอแอดมินตรวจ)
Route::get('register/trainer', TrainerRegistration::class)
    ->middleware('guest')
    ->name('trainer.register');

// ลิงก์/QR ที่เทรนเนอร์แชร์ให้ลูกทีมสมัครเข้าทีมเอง
// เปิดได้ทั้งคนทั่วไป (สมัครใหม่) และสมาชิกที่ล็อกอินอยู่ (เข้าทีมด้วยบัญชีเดิม)
Route::get('team/join/{token}', TeamJoin::class)
    ->name('team.join');

// พาผู้ใช้ไปหน้าที่ตรงกับบทบาทของตัวเอง
// เช็คว่ามีโปรไฟล์จริงด้วย ไม่ใช่ดูแค่ role เพราะผู้ใช้ที่ยังไม่มีโปรไฟล์
// จะถูกส่งไปหน้าที่พังทันที
Route::get('dashboard', function () {
    $user = auth()->user();

    return match (true) {
        $user->role?->canAccessAdminPanel() => redirect('/admin'),
        $user->trainer !== null => redirect()->route(
            $user->trainer->isApproved() ? 'trainer.jobs' : 'trainer.pending'
        ),
        $user->member !== null => redirect()->route('member.reservations'),
        // บัญชีที่สมัครมาเพื่อแข่งอย่างเดียว ไม่มีโปรไฟล์สมาชิกยิมหรือเทรนเนอร์
        default => redirect()->route('race.my'),
    };
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['auth', EnsureUserIsTrainer::class])->prefix('trainer')->name('trainer.')->group(function () {
    // หน้ารอผลอนุมัติ ต้องอยู่นอกการกันของ middleware ไม่งั้นจะ redirect วนหาตัวเอง
    Route::get('pending', PendingApproval::class)->name('pending');

    Route::get('jobs', ReservationList::class)->name('jobs');
    Route::get('calendar', AvailabilityCalendar::class)->name('calendar');
    Route::get('book', BookingWizard::class)->name('book');
    Route::get('availability', AvailabilityPlanner::class)->name('availability');
    Route::get('team', TeamRoster::class)->name('team');
    Route::get('earnings', Earnings::class)->name('earnings');
});

// บัญชีที่สมัครแข่งไว้ ใช้บัญชีเดิมเป็นสมาชิกยิม (ยังไม่มีโปรไฟล์สมาชิก จึงอยู่นอกกลุ่มที่ต้องเป็นสมาชิก)
Route::get('member/join', JoinGym::class)->middleware('auth')->name('member.join');

Route::middleware(['auth', EnsureMemberIsApproved::class])->prefix('member')->name('member.')->group(function () {
    // หน้าสถานะการสมัคร middleware ปล่อยผ่านหน้านี้หน้าเดียวตอนยังไม่อนุมัติ
    Route::get('pending', App\Livewire\Member\PendingApproval::class)->name('pending');

    Route::get('book', BookingWizard::class)->name('book');
    Route::get('calendar', AvailabilityCalendar::class)->name('calendar');
    Route::get('trainers', \App\Livewire\Reservations\TrainerSchedule::class)->name('trainers');
    Route::get('reservations', ReservationList::class)->name('reservations');
});

// หน้าการจองหนึ่งรายการ ใช้ร่วมกันทุกบทบาท คอมโพเนนต์ตรวจเองว่าผู้ชมเกี่ยวข้องกับการจองนี้
Route::get('reservations/{reference}', ReservationDetail::class)
    ->middleware('auth')
    ->name('reservations.show');

// ธนาคารพากลับมาหลังยืนยันบัตร (3-D Secure)
Route::get('reservations/{reference}/payment-return', OmiseReturnController::class)
    ->middleware('auth')
    ->name('reservations.payment-return');

Route::view('profile', 'profile')->middleware(['auth'])->name('profile');

// คู่มือการใช้งาน เนื้อหาตามบทบาท ดึงกติกาจริงจากการตั้งค่า
Route::get('guide', GuideController::class)->middleware(['auth'])->name('guide');
Route::get('guide.pdf', GuidePdfController::class)->middleware(['auth'])->name('guide.pdf');

// บัตรโค้ดส่วนลดสำหรับพิมพ์แจก (ผู้ดูแลระบบ ตรวจใน controller) เปิดจากหน้าชุดโค้ดในหลังบ้าน
Route::get('print/race-coupons/{batch}', RaceCouponCardsController::class)->middleware(['auth'])->name('race-coupon-cards');

// ใบสรุปจ่ายส่วนแบ่ง (PDF) แอดมินเปิดจากหน้าส่วนแบ่ง เทรนเนอร์เปิดจากหน้ารายได้
Route::get('payouts/{trainer}/{month}/statement.pdf', PayoutStatementController::class)->middleware(['auth'])->name('payouts.statement');

// Omise แจ้งผลชำระ ยกเว้น CSRF ไว้ใน bootstrap/app.php
Route::post('webhooks/omise', OmiseWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.omise');

require __DIR__.'/auth.php';
