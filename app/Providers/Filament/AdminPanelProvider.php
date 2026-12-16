<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Widgets\PendingTrainers;
use App\Filament\Widgets\TodayOverview;
use App\Models\Race;
use App\Support\BrandPalette;
use Filament\FontProviders\GoogleFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('Srisawan Hybrid Workout')
            ->favicon(asset('favicon.png'))
            // สัญลักษณ์เป็นสีดำ โหมดมืดจึงต้องใช้ไฟล์ที่เปลี่ยนส่วนดำเป็นขาว
            ->brandLogo(asset('img/brand.png'))
            ->darkModeBrandLogo(asset('img/brand-light.png'))
            ->brandLogoHeight('2.25rem')
            // ฟอนต์และสีชุดเดียวกับหน้าบ้านและ hybridssw.srisawan.com
            ->font('IBM Plex Sans Thai', provider: GoogleFontProvider::class)
            ->colors([
                'primary' => BrandPalette::Lagoon,
                'gray' => BrandPalette::Stone,
                'success' => BrandPalette::Leaf,
                'info' => BrandPalette::Lagoon,
                'warning' => BrandPalette::Gold,
                'danger' => BrandPalette::Clay,
            ])
            // งานประจำวันอยู่บนสุด งานตั้งค่าที่นาน ๆ แตะทีอยู่ล่าง
            ->navigationGroups(['การจอง', 'งานแข่ง', 'คนในระบบ', 'เวลาเปิด', 'ตั้งค่าระบบ'])
            // คำขอล้มที่เซิร์ฟเวอร์ (ไม่ใช่กรอกผิด ซึ่งขึ้นใต้ช่องเอง) บอกตามสาเหตุ ข้อความเดิมของ Filament ชวนให้ไปตรวจฟอร์ม
            ->registerErrorNotification('บันทึกไม่สำเร็จ', 'ระบบขัดข้องชั่วคราว ข้อมูลยังไม่ได้บันทึก ลองอีกครั้ง ถ้ายังไม่ได้ให้รีเฟรชหน้า (F5)')
            ->registerErrorNotification('หน้านี้หมดอายุ', 'อาจเข้าหรือออกจากระบบในแท็บอื่น ข้อมูลยังไม่ได้บันทึก รีเฟรชหน้า (F5) แล้วทำอีกครั้ง', 419)
            ->registerErrorNotification('ยังไม่ได้เข้าสู่ระบบ', 'ข้อมูลยังไม่ได้บันทึก รีเฟรชหน้า (F5) แล้วเข้าสู่ระบบอีกครั้ง', 401)
            ->registerErrorNotification('ระบบกำลังอัปเดต', 'ข้อมูลยังไม่ได้บันทึก รอประมาณหนึ่งนาที แล้วบันทึกอีกครั้ง', 503)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            // แดชบอร์ดของงานที่กำลังประกาศ เปิดแท็บใหม่ (หน้าเต็มจอ ไม่อยู่ในกรอบหลังบ้าน)
            ->navigationItems([
                NavigationItem::make('แดชบอร์ดงานแข่ง')
                    ->group('งานแข่ง')
                    ->icon('heroicon-o-presentation-chart-line')
                    ->sort(-10)
                    ->url(fn (): ?string => ($race = once(fn () => Race::current())) ? route('race.monitor', $race->slug) : null, shouldOpenInNewTab: true)
                    ->visible(fn (): bool => once(fn () => Race::current()) !== null),
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                TodayOverview::class,
                PendingTrainers::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::SevenExtraLarge)
            // สไตล์ของแบรนด์แทรกทีหลัง CSS ของ Filament จึงทับค่าเดิมได้
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => Blade::render("@vite('resources/css/filament-admin.css')"),
            );
    }
}
