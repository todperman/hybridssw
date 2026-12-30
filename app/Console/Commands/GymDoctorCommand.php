<?php

namespace App\Console\Commands;

use App\Enums\MemberStatus;
use App\Enums\RaceEntryStatus;
use App\Enums\RefundStatus;
use App\Enums\RequestStatus;
use App\Enums\ReservationStatus;
use App\Enums\TrainerStatus;
use App\Models\Branch;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ScheduleTemplate;
use App\Models\Trainer;
use App\Services\Notify\Notifier;
use App\Services\Payments\Omise\OmiseClient;
use App\Services\Payments\Omise\OmiseException;
use App\Services\Payments\Omise\PaymentMethods;
use App\Services\Reservations\OpeningHours;
use App\Support\MailSettings;
use App\Support\RegistrationRules;
use App\Support\SiteInfo;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * ตรวจว่าระบบพร้อมให้จองจริงหรือยัง
 *
 * ปัญหา "จองไม่ได้" บนเซิร์ฟเวอร์ส่วนใหญ่ไม่ใช่บั๊ก แต่เป็นข้อมูลหรือขั้นตอนที่ขาด
 * เช่นยังไม่ได้ migrate ยังไม่ตั้งราคา ไม่มีเวลาเปิด หรือไม่มี Trainer ที่ตั้งเวลาว่างไว้
 * คำสั่งนี้อ่านอย่างเดียว ไม่แก้อะไร รันบนเครื่องจริงได้ปลอดภัย
 */
class GymDoctorCommand extends Command
{
    protected $signature = 'gym:doctor';

    protected $description = 'ตรวจความพร้อมของระบบจอง บอกสิ่งที่ขาดและวิธีแก้';

    protected int $failures = 0;

    protected int $warnings = 0;

    public function handle(): int
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>ตรวจความพร้อมของระบบจอง</>');

        $this->section('ฐานข้อมูลและเวลา');
        $this->checkMigrations();
        $this->checkTimezone();

        $this->section('ตั้งค่าการจอง');
        $this->checkSettings();

        $this->section('ข้อมูลที่ต้องมีก่อนจองได้');
        $this->checkBranches();
        $this->checkTemplates();
        $this->checkOpenHours();
        $this->checkTrainers();

        $this->section('งานแข่ง');
        $this->checkRace();

        $this->section('ความเร็ว');
        $this->checkSpeed();

        $this->section('งานที่ค้างและข้อผิดพลาดล่าสุด');
        $this->checkPending();
        $this->checkScheduler();
        $this->checkLog();

        $this->newLine();

        if ($this->failures > 0) {
            $this->line("<fg=red;options=bold>ไม่ผ่าน {$this->failures} ข้อ</> เตือน {$this->warnings} ข้อ — แก้ข้อที่ไม่ผ่านก่อน แล้วรันคำสั่งนี้ซ้ำ");

            return self::FAILURE;
        }

        $this->line("<fg=green;options=bold>พร้อมให้จอง</> เตือน {$this->warnings} ข้อ");

        return self::SUCCESS;
    }

    protected function checkMigrations(): void
    {
        $files = collect(File::files(database_path('migrations')))
            ->map(fn ($f) => $f->getFilenameWithoutExtension());

        $ran = DB::table('migrations')->pluck('migration');
        $missing = $files->diff($ran);

        $missing->isEmpty()
            ? $this->ok('migration ครบทุกตัว')
            : $this->broken('ยังไม่ได้ migrate '.$missing->count().' ตัว: '.$missing->implode(', '), 'php artisan migrate --force');
    }

    protected function checkTimezone(): void
    {
        $tz = config('app.timezone');

        $tz === 'Asia/Bangkok'
            ? $this->ok('เขตเวลา Asia/Bangkok ตอนนี้ '.now()->format('d/m/Y H:i'))
            : $this->broken("เขตเวลาเป็น {$tz} เวลาจองจะคลาดจากเวลาจริง", 'ตั้ง APP_TIMEZONE=Asia/Bangkok ใน .env แล้ว php artisan optimize');
    }

    protected function checkSettings(): void
    {
        $this->info(sprintf(
            '  กันเวลารอชำระ %d นาที%s | กลุ่มไม่มี Trainer: %s | ชำระเงิน: %s | สมัครเองได้: %s | อนุมัติการสมัคร: %s',
            (int) config('gym.reservation.hold_minutes', 30),
            config('gym.reservation.hold_ends_at_start', true) ? ' (หรือถึงเวลาเริ่ม)' : '',
            \App\Models\Branch::where('is_active', true)->where('allow_no_trainer', true)->exists()
                ? 'สาขาเปิดให้ทุกคน'
                : (config('gym.reservation.no_trainer_rule', 'all') === 'any' ? 'มีสิทธิ์อย่างน้อยหนึ่งคน' : 'ทุกคนต้องมีสิทธิ์'),
            config('gym.payments.driver', 'manual') === 'omise' ? 'Omise' : 'แอดมินบันทึกเอง',
            RegistrationRules::publicRegistrationOpen() ? 'ใช่' : 'ไม่',
            RegistrationRules::memberRegistrationNeedsApproval() ? 'ต้องอนุมัติ' : 'ไม่ต้อง',
        ));

        if (config('gym.payments.driver') === 'omise') {
            $this->checkOmise();
        }

        $this->checkMail();
        $this->checkSite();
    }

    /** หน้าสาธารณะที่ผู้ตรวจร้านค้า (Omise) ต้องเห็น: ข้อมูลติดต่อครบไหม */
    protected function checkSite(): void
    {
        $missing = SiteInfo::missing();

        if ($missing) {
            $this->caution('หน้าติดต่อ/นโยบายยังขาด: '.implode(', ', $missing), 'หลังบ้าน → ตั้งค่าระบบ → ข้อมูลเว็บไซต์และนโยบาย');
        } else {
            $this->ok('ข้อมูลผู้ให้บริการครบ · หน้าสาธารณะ '.route('public.services'));
        }
    }

    /** อีเมลแจ้งเตือน: ส่งจริงหรือแค่ลง log ผู้ส่งเป็นใคร และสำเนาถึงผู้ดูแลตั้งไว้ไหม */
    protected function checkMail(): void
    {
        if (! config('gym.notifications.mail', true)) {
            $this->caution('ปิดการส่งอีเมลแจ้งเตือนไว้ (GYM_NOTIFY_MAIL=false) แจ้งในเว็บอย่างเดียว');

            return;
        }

        if (config('mail.default') === 'log') {
            $this->caution('อีเมลยังเป็นโหมด log ไม่ได้ส่งถึงใครจริง', 'ตั้ง SMTP ที่หลังบ้าน → ตั้งค่าระบบ → อีเมลแจ้งเตือน แล้วกด "ส่งเมลทดสอบ"');
        } else {
            $this->ok(MailSettings::summary());
        }

        $admin = Notifier::adminEmail();

        if ($admin) {
            $this->ok('สำเนาทุกเหตุการณ์ส่งถึง '.$admin);
        } else {
            $this->caution('ยังไม่ได้ตั้งอีเมลผู้ดูแลที่รับสำเนา', 'ใส่ที่หลังบ้าน → อีเมลแจ้งเตือน หรือ GYM_NOTIFY_ADMIN_EMAIL ใน .env');
        }
    }

    /** ตรวจกับ Omise จริง: คีย์ใช้ได้ไหม โหมดตรงกันไหม และช่องทางที่เปิดให้ลูกค้าเลือกถูกเปิดในบัญชีหรือยัง */
    protected function checkOmise(): void
    {
        $public = (string) config('services.omise.public_key');
        $secret = (string) config('services.omise.secret_key');

        if ($public === '' || $secret === '') {
            $this->broken('เลือกชำระผ่าน Omise แต่ยังไม่ได้ใส่คีย์ ผู้จองจะชำระเงินไม่ได้', 'ใส่ OMISE_PUBLIC_KEY และ OMISE_SECRET_KEY ใน .env หรือกลับไปใช้ GYM_PAYMENT_DRIVER=manual');

            return;
        }

        if (! str_starts_with($public, 'pkey_') || ! str_starts_with($secret, 'skey_')) {
            $this->broken('รูปแบบคีย์ Omise ไม่ถูกต้อง (public ขึ้นต้น pkey_ และ secret ขึ้นต้น skey_)', 'คัดลอกคีย์ใหม่จาก Omise Dashboard → Keys');

            return;
        }

        $testPublic = str_contains($public, '_test_');

        if ($testPublic !== str_contains($secret, '_test_')) {
            $this->broken('คีย์ Omise ปนกันระหว่างโหมดทดสอบกับโหมดจริง', 'ใช้คู่ของโหมดเดียวกันทั้ง public และ secret');

            return;
        }

        $client = app(OmiseClient::class);

        try {
            $account = $client->account();
            $capability = $client->capability();
        } catch (OmiseException $e) {
            $this->broken('เชื่อมต่อ Omise ไม่ได้: '.$e->getMessage(), 'ตรวจคีย์ใน .env และว่าเซิร์ฟเวอร์ออกอินเทอร์เน็ตไปที่ api.omise.co ได้');

            return;
        }

        $this->ok('เชื่อมต่อ Omise ได้ บัญชี '.($account['email'] ?? '-').' · '.($testPublic ? 'โหมดทดสอบ' : 'โหมดจริง'));

        if ($testPublic) {
            $this->caution('Omise ยังเป็นโหมดทดสอบ ลูกค้าจะจ่ายเงินจริงไม่ได้', 'พร้อมเปิดจริงให้เปลี่ยนเป็นคีย์ pkey_/skey_ ที่ไม่มีคำว่า test และ OMISE_WEBHOOK_SECRET ของโหมดจริง');
        }

        $enabled = collect($capability['payment_methods'] ?? [])->pluck('name')->all();
        $wanted = config('services.omise.methods', []);
        $available = PaymentMethods::available($wanted, $enabled);
        $missing = array_values(array_diff($wanted, array_keys($available)));

        if ($available !== []) {
            $this->ok('ช่องทางที่ลูกค้าเลือกได้: '.collect($available)->map(fn ($sources, $m) => $m === 'mobile_banking' ? 'mobile_banking ('.count($sources).' ธนาคาร)' : $m)->implode(', '));
        }

        if ($missing !== []) {
            $this->caution('บัญชี Omise ยังไม่เปิดช่องทาง: '.implode(', ', $missing).' (ลูกค้าจะไม่เห็นช่องทางเหล่านี้)', 'ติดต่อ support@omise.co ให้เปิด หรือเอาออกจาก OMISE_METHODS ใน .env');
        }

        if ($available === []) {
            $this->broken('บัญชี Omise ไม่มีช่องทางที่ตั้งไว้เลย ลูกค้าจะชำระไม่ได้', 'ขอเปิดช่องทางกับ Omise หรือกลับไปใช้ GYM_PAYMENT_DRIVER=manual');
        }

        blank(config('services.omise.webhook_secret'))
            ? $this->caution('ยังไม่ได้ตั้ง OMISE_WEBHOOK_SECRET ระบบยังตรวจผลกับ Omise เองได้ แต่ไม่ได้ตรวจลายเซ็นของ webhook', 'Omise Dashboard → Webhooks: ใส่ URL '.route('webhooks.omise').' แล้วคัดลอก secret มาใส่ .env')
            : $this->ok('ตรวจลายเซ็น webhook ด้วย OMISE_WEBHOOK_SECRET · URL ที่ต้องตั้งใน Omise: '.route('webhooks.omise'));

        $tooCheap = Branch::active()->get()->filter(fn ($b) => $b->priceTable()->isSet() && $b->priceTable()->minPerHour() < 20)->pluck('name');

        if ($tooCheap->isNotEmpty()) {
            $this->broken('มีราคาต่ำกว่า 20 บาท (ขั้นต่ำของ Omise): '.$tooCheap->implode(', '), 'ตั้งราคาทุกช่องอย่างน้อย 20 บาทที่หน้าสาขา');
        }
    }

    protected function checkBranches(): void
    {
        $count = Branch::active()->count();

        if ($count === 0) {
            $this->broken('ไม่มีสาขาที่เปิดใช้งาน', 'php artisan db:seed --class=ProductionSeeder --force');

            return;
        }

        $this->ok("สาขาที่เปิดใช้ {$count} สาขา");

        foreach (Branch::active()->get() as $branch) {
            $prices = $branch->priceTable();

            $prices->isSet()
                ? $this->ok("{$branch->name}: 1 คน/ชม. มี Trainer ฿".number_format($prices->perHour(1, true), 0).' ไม่มี ฿'.number_format($prices->perHour(1, false), 0).' · ไม่เกิน '.$branch->max_trainees.' คน จองล่วงหน้า '.$branch->booking_window_days.' วัน')
                : $this->broken("{$branch->name}: ยังไม่ตั้งราคา จองไม่ได้", 'หลังบ้าน → สาขา → แก้ไข → ราคา');

            if (config('gym.payments.driver', 'manual') === 'manual' && blank($branch->payment_instructions)) {
                $this->caution("{$branch->name}: ยังไม่ได้เขียนวิธีชำระเงิน ผู้จองจะไม่รู้ว่าโอนไปที่ไหน", 'หลังบ้าน → สาขา → แก้ไข → วิธีชำระเงิน');
            }
        }
    }

    protected function checkTemplates(): void
    {
        foreach (Branch::active()->get() as $branch) {
            $days = ScheduleTemplate::where('branch_id', $branch->id)
                ->where('is_active', true)
                ->pluck('day_of_week')
                ->unique()
                ->sort()
                ->values();

            if ($days->isEmpty()) {
                $this->broken("{$branch->name}: ยังไม่มีตารางเวลาเปิด ไม่มีช่วงเวลาให้จอง", 'หลังบ้าน → ตารางเวลาเปิด → สร้าง หนึ่งแถวต่อหนึ่งวัน');

                continue;
            }

            $names = $days->map(fn ($d) => ScheduleTemplate::DAY_NAMES[$d] ?? $d)->implode(' ');
            $missing = collect(range(0, 6))->diff($days)->map(fn ($d) => ScheduleTemplate::DAY_NAMES[$d])->implode(' ');

            $days->count() === 7
                ? $this->ok("{$branch->name}: เปิดครบ 7 วัน")
                : $this->caution("{$branch->name}: เปิดเฉพาะ {$names} — วัน {$missing} จองไม่ได้", 'ถ้าตั้งใจเปิดวันอื่นด้วย ต้องสร้างตารางเวลาเปิดแยกทีละวัน');
        }
    }

    /** เวลาเปิดตามตารางหลังหักวันปิดพิเศษ ใน 7 วันข้างหน้า */
    protected function checkOpenHours(): void
    {
        $hours = app(OpeningHours::class);

        foreach (Branch::active()->get() as $branch) {
            $total = collect(range(0, 6))->sum(fn ($i) => count($hours->slotsOn($branch, now()->addDays($i))));

            $total > 0
                ? $this->ok("{$branch->name}: 7 วันข้างหน้าเปิดให้จอง {$total} ชั่วโมง")
                : $this->broken("{$branch->name}: 7 วันข้างหน้าไม่มีชั่วโมงเปิดเลย", 'ตรวจตารางเวลาเปิดและวันพิเศษในหลังบ้าน');
        }
    }

    protected function checkTrainers(): void
    {
        $approved = Trainer::where('status', TrainerStatus::Approved->value)->with('availabilities')->get();
        $ready = $approved->filter(fn (Trainer $t) => $t->canTakeReservations() && $t->availabilities->isNotEmpty());
        $privileged = Member::where('can_book_without_trainer', true)->count();

        $this->ok('Trainer อนุมัติแล้ว '.$approved->count().' คน สมาชิก '.Member::count().' คน มีสิทธิ์ไม่มี Trainer '.$privileged.' คน');

        if ($ready->isEmpty()) {
            $this->broken('ไม่มี Trainer ที่เปิดรับงานและตั้งเวลาว่างไว้ ลูกเทรนจะไม่มี Trainer ให้เลือก', 'ให้ Trainer เข้าเมนู "เวลาว่าง" ตั้งเวลาที่พร้อมรับงาน');

            return;
        }

        $this->ok('Trainer พร้อมรับงาน '.$ready->count().' คน');

        $noHours = $approved->filter(fn (Trainer $t) => $t->availabilities->isEmpty());

        if ($noHours->isNotEmpty()) {
            $this->caution('Trainer ยังไม่ตั้งเวลาว่าง '.$noHours->count().' คน: '.$noHours->map(fn ($t) => $t->user?->name)->implode(', '), 'ลูกเทรนจะไม่เห็นคนเหล่านี้จนกว่าจะตั้งเวลาว่าง');
        }
    }

    protected function checkPending(): void
    {
        $registrations = Member::where('status', MemberStatus::Pending->value)->count();

        $registrations === 0
            ? $this->ok('ไม่มีการสมัครค้างอนุมัติ')
            : $this->caution("มีคนสมัครรออนุมัติ {$registrations} คน ยังจองไม่ได้จนกว่าจะอนุมัติ", 'หลังบ้าน → สมาชิก → แท็บรออนุมัติ');

        $requests = ReservationRequest::where('status', RequestStatus::Pending->value)->count();
        $review = Payment::where('needs_review', true)->count();
        $refunds = Reservation::whereIn('refund_status', [RefundStatus::Pending->value, RefundStatus::Failed->value])->count();

        $requests === 0
            ? $this->ok('ไม่มีคำขอเลื่อนหรือเปลี่ยน Trainer ค้าง')
            : $this->caution("มีคำขอรอพิจารณา {$requests} รายการ", 'หลังบ้าน → การจอง → คำขอ');

        if ($review > 0) {
            $this->caution("มีการชำระเงินที่ต้องตรวจสอบ {$review} รายการ (อาจต้องคืนเงิน)", 'หลังบ้าน → การจอง → การชำระเงิน');
        }

        if ($refunds > 0) {
            $this->caution("มีการคืนเงินที่ยังไม่สำเร็จ {$refunds} รายการ", 'หลังบ้าน → การจอง → แท็บคืนเงินค้าง');
        }
    }

    /**
     * รายการรอชำระที่เลยเวลามานานแล้วยังไม่ถูกปิด แปลว่า schedule:run ไม่ได้ทำงาน
     * ระบบยังกันจองซ้อนได้ แต่ผู้ใช้จะเห็นสถานะค้างเป็น "รอชำระเงิน" และไม่ได้รับแจ้งว่าหมดอายุ
     */
    /** งานแข่ง: เตือนอย่างเดียว ไม่ทำให้ระบบจองยิม "ไม่ผ่าน" */
    protected function checkRace(): void
    {
        // รูปที่อัปโหลดเปิดที่ /media ไม่มีลิงก์ก็ยังแสดงได้ (ระบบส่งไฟล์ผ่าน PHP แทน) แค่ช้ากว่า
        is_dir(public_path('media'))
            ? $this->ok('มี public/media เว็บเซิร์ฟเวอร์ส่งรูปที่อัปโหลด (รูปผู้แข่ง โลโก้ผู้สนับสนุน รูปสถานี) ได้ตรง')
            : $this->caution('ยังไม่มีลิงก์ public/media รูปที่อัปโหลดยังแสดงได้แต่ส่งผ่าน PHP ช้ากว่า', 'php artisan storage:link');

        function_exists('imagecreatefromstring')
            ? $this->ok('PHP มี GD ผู้แข่งอัปโหลดรูปโปรไฟล์ได้')
            : $this->caution('PHP ไม่มี GD ผู้แข่งอัปโหลดรูปโปรไฟล์ไม่ได้ (สมัครได้ แต่ต้องไม่ใส่รูป)', 'เปิด extension gd ใน PHP ของ Plesk');

        $race = Race::current();

        if (! $race) {
            $this->ok('ยังไม่มีงานแข่งที่เผยแพร่ (ถ้าจะเปิดรับสมัคร: หลังบ้าน → งานแข่ง → สร้าง)');

            return;
        }

        $taken = $race->takenCount();
        $this->ok($race->title().' · '.$race->stateLabel().' · รับแล้ว '.$taken.($race->capacity ? ' / '.$race->capacity : '').' ที่');

        if (! $race->event_starts_at) {
            $this->caution('ยังไม่ได้ตั้งวันแข่ง', 'หลังบ้าน → งานแข่ง → แก้ไข → วันและเวลาแข่ง');
        }

        if ($race->registration_paused) {
            $this->caution('ปิดรับสมัครด้วยสวิตช์ "ปิดรับสมัครทันที" อยู่', 'ปิดสวิตช์ในหลังบ้านเมื่อจะเปิดรับต่อ');
        }

        $stuck = RaceEntry::where('status', RaceEntryStatus::PendingPayment->value)
            ->where('hold_expires_at', '<', now()->subMinutes(10))->count();

        if ($stuck > 0) {
            $this->caution("มีใบสมัครแข่งที่หมดเวลาชำระแล้วแต่ยังไม่ถูกปิด {$stuck} ใบ ตัวตั้งเวลาอาจไม่ได้ทำงาน", 'ตั้ง Scheduled Task ให้รัน php artisan schedule:run ทุก 1 นาที (deploy.ps1 -InstallScheduler)');
        }

        $review = RacePayment::where('needs_review', true)->count();

        if ($review > 0) {
            $this->caution("มีค่าสมัครแข่งที่ต้องตรวจ {$review} รายการ (จ่ายหลังหมดเวลาหรือจ่ายซ้ำ)", 'หลังบ้าน → งานแข่ง → ใบสมัคร');
        }
    }

    protected function checkScheduler(): void
    {
        $stuck = Reservation::where('status', ReservationStatus::PendingPayment->value)
            ->where('hold_expires_at', '<', now()->subMinutes(10))
            ->count();

        $stuck === 0
            ? $this->ok('ไม่มีรายการรอชำระที่หมดเวลาค้างอยู่')
            : $this->caution("มีรายการรอชำระที่หมดเวลาแล้วแต่ยังไม่ถูกปิด {$stuck} รายการ ตัวตั้งเวลาอาจไม่ได้ทำงาน", 'ตั้ง Scheduled Task ให้รัน php artisan schedule:run ทุก 1 นาที (deploy.ps1 -InstallScheduler)');
    }

    /**
     * สิ่งที่ทำให้ทุกหน้าช้าลงเท่ากันหมด ไม่ใช่เพราะโค้ดหน้าไหน
     * คำสั่งนี้รันผ่าน CLI ค่า OPcache ที่เห็นอาจต่างจากตัวที่เว็บใช้ ต้องดูใน Plesk ประกอบ
     */
    protected function checkSpeed(): void
    {
        config('app.debug')
            ? $this->caution('APP_DEBUG เปิดอยู่ ช้าลงและอาจเผยข้อมูลภายในเมื่อเกิดข้อผิดพลาด', 'ตั้ง APP_DEBUG=false ใน .env แล้ว php artisan optimize')
            : $this->ok('APP_DEBUG ปิดอยู่');

        app()->configurationIsCached() && app()->routesAreCached()
            ? $this->ok('config และ route ถูก cache แล้ว')
            : $this->caution('ยังไม่ได้ cache config/route ทุกหน้าต้องอ่านไฟล์ตั้งค่าใหม่ทุกครั้ง', 'php artisan optimize (deploy.ps1 ทำให้อยู่แล้ว)');

        $opcache = filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);
        $files = (int) ini_get('opcache.max_accelerated_files');

        if ($opcache && $files < 20000) {
            $this->caution("OPcache เปิดแต่จำไฟล์ได้แค่ {$files} ไฟล์ Laravel กับ Filament ใช้มากกว่านั้น ไฟล์ที่ล้นต้องแปลใหม่ทุกครั้ง", 'Plesk → PHP Settings: opcache.max_accelerated_files=20000');
        }

        $opcache
            ? $this->ok('OPcache เปิดใน php.ini ('.ini_get('opcache.memory_consumption').' MB, ไฟล์ '.$files.') ค่าที่เว็บใช้จริงดูใน Plesk → PHP Settings')
            : $this->caution('OPcache ไม่ได้เปิด PHP ต้องแปลโค้ดใหม่ทุกคำขอ เป็นสาเหตุหลักที่ทุกหน้าช้า', 'Plesk → เว็บไซต์ → PHP Settings: opcache.enable=on, memory_consumption=256, max_accelerated_files=20000');

        if (PHP_OS_FAMILY === 'Windows' && config('database.connections.'.config('database.default').'.host') === 'localhost') {
            $this->caution('DB_HOST เป็น localhost บน Windows จะลอง IPv6 (::1) ก่อน เสียเวลาทุกครั้งที่ต่อฐานข้อมูล', 'เปลี่ยนเป็น DB_HOST=127.0.0.1 ใน .env แล้ว php artisan optimize');
        }

        // ต่อฐานข้อมูลใหม่ด้วยการเชื่อมต่อแยก แล้วจับเวลาทั้งการต่อและการถามสั้น ๆ ซ้ำ 20 ครั้ง
        // ไม่แตะการเชื่อมต่อหลัก ทรานแซกชันที่เปิดค้างอยู่ (เช่นในเทสต์) จะได้ไม่หลุด
        config(['database.connections.doctor_probe' => config('database.connections.'.config('database.default'))]);

        $t = microtime(true);
        $probe = DB::connection('doctor_probe');
        $probe->select('select 1');
        $connect = (microtime(true) - $t) * 1000;

        $t = microtime(true);
        foreach (range(1, 20) as $_) {
            $probe->select('select 1');
        }
        $query = (microtime(true) - $t) * 1000 / 20;
        DB::purge('doctor_probe');

        $summary = sprintf('ต่อฐานข้อมูล %.0f ms · คิวรีละ %.1f ms', $connect, $query);

        $connect > 100 || $query > 5
            ? $this->caution($summary.' ช้ากว่าปกติ (ควรต่ำกว่า 100 ms และ 5 ms)', 'ถ้าฐานข้อมูลอยู่เครื่องเดียวกันให้ใช้ DB_HOST=127.0.0.1')
            : $this->ok($summary);
    }

    protected function checkLog(): void
    {
        $path = storage_path('logs/laravel.log');

        if (! File::exists($path)) {
            $this->ok('ยังไม่มีข้อผิดพลาดบันทึกไว้');

            return;
        }

        if (! is_writable($path)) {
            $this->broken('เขียนไฟล์ log ไม่ได้ ข้อผิดพลาดต่อจากนี้จะหายไปเงียบ ๆ', 'ให้สิทธิ์เขียนโฟลเดอร์ storage แก่ผู้ใช้ที่รันเว็บ');

            return;
        }

        // อ่านแค่ท้ายไฟล์ ไฟล์ log บนเครื่องจริงใหญ่ได้หลายร้อย MB
        $tail = $this->tail($path, 200_000);
        preg_match_all('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(ERROR|CRITICAL|EMERGENCY): (.{0,220})/m', $tail, $m, PREG_SET_ORDER);

        if ($m === []) {
            $this->ok('ไม่มีข้อผิดพลาดในช่วงท้ายของ log');

            return;
        }

        $last = end($m);
        $when = Carbon::parse($last[1]);

        // ข้อผิดพลาดเก่าที่ไม่เกิดซ้ำแล้วไม่ใช่ปัญหาตอนนี้ แจ้งไว้เป็นประวัติเฉย ๆ ไม่นับเป็นคำเตือน
        // log ก่อนแก้ timezone บันทึกเป็น UTC จึงเผื่อเวลาไว้หนึ่งวันเต็ม
        if ($when->lt(now()->subDay())) {
            $this->ok('ไม่มีข้อผิดพลาดใหม่ใน 24 ชั่วโมง (ล่าสุดเมื่อ '.$when->format('d/m/Y H:i').')');

            return;
        }

        $this->caution('ข้อผิดพลาดล่าสุด ['.$last[1].'] '.trim($last[3]), 'ดูทั้งหมดที่ storage/logs/laravel.log');
    }

    protected function tail(string $path, int $bytes): string
    {
        $size = filesize($path);
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - $bytes));
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    // --- การแสดงผล ---

    protected function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    protected function ok(string $message): void
    {
        $this->line("  <fg=green>[ผ่าน]</> {$message}");
    }

    protected function caution(string $message, ?string $fix = null): void
    {
        $this->warnings++;
        $this->line("  <fg=yellow>[เตือน]</> {$message}");

        if ($fix) {
            $this->line("          <fg=gray>วิธีแก้: {$fix}</>");
        }
    }

    protected function broken(string $message, ?string $fix = null): void
    {
        $this->failures++;
        $this->line("  <fg=red>[ไม่ผ่าน]</> {$message}");

        if ($fix) {
            $this->line("          <fg=gray>วิธีแก้: {$fix}</>");
        }
    }
}
