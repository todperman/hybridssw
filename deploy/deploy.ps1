<#
.SYNOPSIS
    Deploy Srisawan Hybrid Workout บน Windows Server + Plesk

.DESCRIPTION
    ดึงโค้ดล่าสุด ติดตั้งเฉพาะสิ่งที่เปลี่ยน migrate ฐานข้อมูล รวบ cache
    แล้วตรวจความพร้อมของระบบจองด้วย php artisan gym:doctor

    ระหว่างอัปเดตเว็บจะขึ้นหน้าปิดปรับปรุงชั่วคราว และเปิดกลับเสมอแม้ขั้นไหนพัง
    ทุกครั้งที่รันจะเก็บ log ไว้ที่ deploy\logs

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File deploy\deploy.ps1

.EXAMPLE
    # ครั้งแรก: ตั้ง Scheduled Task ให้ระบบสร้างรอบและปิดคำขอค้างเองทุกนาทีด้วย
    powershell -ExecutionPolicy Bypass -File deploy\deploy.ps1 -InstallScheduler
#>
param(
    [string]$AppPath = (Split-Path $PSScriptRoot -Parent),
    [string]$Php = '',
    [string]$Composer = '',
    [switch]$InstallScheduler,
    [switch]$SkipBuild,
    [switch]$Force
)

$ErrorActionPreference = 'Stop'
$started = Get-Date

# ---------- เตรียม log ----------
$logDir = Join-Path $AppPath 'deploy\logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$logFile = Join-Path $logDir ('deploy-' + $started.ToString('yyyyMMdd-HHmmss') + '.log')
Start-Transcript -Path $logFile -Append | Out-Null

function Write-Step([string]$text) {
    Write-Host ''
    Write-Host ('==> ' + $text) -ForegroundColor Cyan
}

function Write-Ok([string]$text) { Write-Host ('    ' + $text) -ForegroundColor Green }
function Write-Note([string]$text) { Write-Host ('    ' + $text) -ForegroundColor DarkGray }

# โปรแกรมภายนอกไม่โยน exception เวลาพัง ต้องเช็ค exit code เองทุกครั้ง
function Invoke-Native([string]$label, [scriptblock]$command) {
    & $command
    if ($LASTEXITCODE -ne 0) {
        throw ($label + ' ล้มเหลว (exit code ' + $LASTEXITCODE + ')')
    }
}

function Invoke-Artisan([string[]]$arguments) {
    Invoke-Native ('artisan ' + ($arguments -join ' ')) { & $script:Php 'artisan' @arguments }
}

# Windows ไม่ยอมให้เขียนทับไฟล์ cache ที่คำขออื่นเปิดอยู่พอดี (Access is denied) ลองใหม่แล้วมักผ่าน
function Invoke-ArtisanWithRetry([string[]]$arguments, [int]$tries = 4) {
    for ($attempt = 1; $attempt -le $tries; $attempt++) {
        try {
            Invoke-Artisan $arguments
            return
        }
        catch {
            if ($attempt -eq $tries) { throw }
            Write-Host ('    ' + $_.Exception.Message + ' ลองใหม่ครั้งที่ ' + ($attempt + 1)) -ForegroundColor Yellow
            Start-Sleep -Seconds 2
        }
    }
}

$wentDown = $false
$failed = $false

try {
    Set-Location $AppPath

    # ---------- ตรวจเครื่องมือ ----------
    Write-Step 'ตรวจเครื่องมือ'

    if (-not $Php) {
        $candidates = @(
            'C:\Program Files (x86)\Plesk\Additional\PleskPHP84\php.exe',
            'C:\Program Files\Plesk\Additional\PleskPHP84\php.exe'
        )
        $Php = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
        if (-not $Php) { $Php = 'php' }
    }
    $script:Php = $Php

    $phpVersion = (& $Php -r 'echo PHP_VERSION;')
    if ([version]$phpVersion -lt [version]'8.4.1') {
        throw ('ต้องใช้ PHP 8.4.1 ขึ้นไป แต่ ' + $Php + ' เป็น ' + $phpVersion + ' ส่ง -Php ที่ถูกต้องเข้ามา')
    }
    Write-Ok ('PHP ' + $phpVersion + '  (' + $Php + ')')

    if (-not $Composer) {
        $Composer = @(
            'C:\ProgramData\ComposerSetup\bin\composer.phar',
            (Join-Path $AppPath 'composer.phar')
        ) | Where-Object { Test-Path $_ } | Select-Object -First 1
    }

    foreach ($tool in @('git', 'npm')) {
        if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) {
            throw ('ไม่พบ ' + $tool + ' บนเครื่อง')
        }
    }

    if (-not (Test-Path (Join-Path $AppPath '.env'))) {
        throw 'ไม่พบไฟล์ .env สร้างจาก .env.example ก่อน (ดู README หัวข้อขึ้นเซิร์ฟเวอร์จริง)'
    }

    # ---------- ดูว่ามีอะไรใหม่ ----------
    Write-Step 'ตรวจโค้ดใหม่จาก GitHub'

    Invoke-Native 'git fetch' { git fetch --quiet origin }
    $before = (git rev-parse HEAD).Trim()
    $target = (git rev-parse '@{u}').Trim()

    # ไฟล์ที่ Plesk เขียนเพิ่มเองตอนตั้งค่าเว็บ เช่น handler ของ PHP
    # ห้ามทิ้งการแก้ของ Plesk เด็ดขาด เว็บอาจหยุดรัน PHP ได้ จึงเก็บพักไว้แล้วใส่กลับหลัง pull
    $hostManaged = @('public/web.config')

    $dirtyFiles = @(git status --porcelain --untracked-files=no | ForEach-Object { $_.Substring(3).Trim() })
    $unexpected = @($dirtyFiles | Where-Object { $_ -notin $hostManaged })
    $keepLocal = @($dirtyFiles | Where-Object { $_ -in $hostManaged })

    if ($unexpected.Count -gt 0) {
        Write-Host '    มีไฟล์ที่ถูกแก้บนเซิร์ฟเวอร์โดยตรง git pull จะไม่ยอมทับ:' -ForegroundColor Yellow
        $unexpected | ForEach-Object { Write-Host ('      ' + $_) -ForegroundColor Yellow }
        throw 'ดูก่อนว่าใครแก้และแก้อะไรด้วย git diff <ไฟล์> ถ้าเป็นการแก้ที่ต้องการ ให้แก้บน GitHub แทน'
    }


    # เช็ค migration ค้างด้วย ไม่ดูแค่โค้ดใหม่ เพราะถ้ามีคน git pull มือไว้ก่อน
    # โค้ดจะดูเหมือนล่าสุดแล้ว แต่ฐานข้อมูลยังไม่ได้อัปเดต เว็บจะพังตอนเรียกคอลัมน์ใหม่
    # --pending=1 ต้องมีค่า ถ้าใส่แค่ --pending คำสั่งจะคืน 0 เสมอแม้มีค้าง
    & $Php 'artisan' 'migrate:status' '--pending=1' | Out-Null
    $hasPendingMigrations = $LASTEXITCODE -ne 0
    $hasNewCode = $before -ne $target
    # ไม่มีไฟล์นี้แปลว่ารอบก่อนพังก่อนรวบ cache เสร็จ รันซ้ำแล้วต้องทำต่อให้จบ ไม่ใช่ข้าม
    $cacheMissing = -not (Test-Path 'bootstrap\cache\config.php')

    if (-not $hasNewCode -and -not $hasPendingMigrations -and -not $cacheMissing -and -not $Force) {
        Write-Ok ('โค้ดล่าสุดอยู่แล้ว (' + $before.Substring(0, 7) + ') และไม่มี migration ค้าง ข้ามการอัปเดต ใช้ -Force ถ้าต้องการรันทุกขั้นใหม่')
    }
    else {
        $changed = @(git diff --name-only $before $target)

        if ($hasNewCode) {
            Write-Ok ($before.Substring(0, 7) + ' -> ' + $target.Substring(0, 7) + '  เปลี่ยน ' + $changed.Count + ' ไฟล์')
            git log --oneline ($before + '..' + $target) | ForEach-Object { Write-Note $_ }
        }
        elseif ($hasPendingMigrations) {
            Write-Host '    โค้ดล่าสุดอยู่แล้ว แต่ยังมี migration ค้าง จะอัปเดตฐานข้อมูลให้' -ForegroundColor Yellow
        }
        elseif ($cacheMissing) {
            Write-Host '    โค้ดล่าสุดอยู่แล้ว แต่รอบก่อนรวบ cache ไม่เสร็จ จะทำให้จบ' -ForegroundColor Yellow
        }

        $needComposer = $Force -or -not (Test-Path 'vendor\autoload.php') -or ($changed -contains 'composer.lock')
        $needNpmCi = $Force -or -not (Test-Path 'node_modules') -or ($changed -contains 'package-lock.json')
        $needBuild = -not $SkipBuild -and ($Force -or $needNpmCi -or -not (Test-Path 'public\build\manifest.json') -or
            ($changed | Where-Object { $_ -like 'resources/*' -or $_ -in @('vite.config.js', 'tailwind.config.js', 'postcss.config.js', 'package.json') }))

        # ---------- ปิดปรับปรุงชั่วคราว ----------
        Write-Step 'ปิดเว็บชั่วคราวระหว่างอัปเดต'
        Invoke-Artisan @('down', '--retry=60', '--refresh=15')
        $wentDown = $true

        Write-Step 'ดึงโค้ด'
        if ($keepLocal.Count -gt 0) {
            Write-Note ('เก็บการแก้ของ Plesk ไว้ใส่กลับหลังอัปเดต: ' + ($keepLocal -join ', '))
            Invoke-Native 'git stash' { git stash push --quiet -m 'deploy: การแก้ของ Plesk' -- @keepLocal }
        }

        Invoke-Native 'git pull' { git pull --ff-only --quiet }

        if ($keepLocal.Count -gt 0) {
            # ไม่ redirect stderr (2>$null) เพราะบน PowerShell 5.1 ที่ตั้ง ErrorActionPreference = Stop
            # ข้อความ stderr ของ git จะกลายเป็น error ที่หยุดสคริปต์ทันที ปล่อยออกหน้าจอตามปกติแทน
            git stash pop --quiet
            if ($LASTEXITCODE -ne 0) {
                # ชนกัน = โค้ดใหม่แก้บรรทัดเดียวกับที่ Plesk แก้ไว้ ไฟล์จะมีเครื่องหมาย conflict ค้างอยู่
                # web.config ที่อ่านไม่ออกทำให้ IIS ตอบ 500 ทั้งเว็บ จึงคืนไฟล์ของ Plesk ที่ใช้งานได้ก่อน
                # ส่วนที่โค้ดใหม่เปลี่ยนต้องรวมเองทีหลัง สำเนายังอยู่ใน git stash
                git checkout --quiet 'stash@{0}' -- @keepLocal
                git reset --quiet -- @keepLocal
                Write-Host ('    ' + ($keepLocal -join ', ') + ' ชนกับโค้ดใหม่ คืนไฟล์ของ Plesk ไว้ให้เว็บใช้งานได้ก่อน') -ForegroundColor Yellow
                Write-Host '    ส่วนที่โค้ดใหม่เปลี่ยนยังไม่ถูกใส่ ดูด้วย git diff HEAD -- public/web.config แล้วรวมเอง' -ForegroundColor Yellow
            }
            else {
                Write-Ok 'ใส่การแก้ของ Plesk กลับแล้ว'
            }
        }
        Write-Ok ('ตอนนี้อยู่ที่ ' + (git log -1 --format='%h %s'))

        if ($needComposer) {
            Write-Step 'ติดตั้งแพ็กเกจ PHP'
            if (-not $Composer) { throw 'ไม่พบ composer.phar ส่ง -Composer เข้ามา' }
            Invoke-Native 'composer install' { & $Php $Composer install --no-dev --optimize-autoloader --no-interaction --no-progress }
        }
        else {
            Write-Note 'composer.lock ไม่เปลี่ยน ข้ามการติดตั้งแพ็กเกจ PHP'
        }

        if ($needBuild) {
            Write-Step 'build ไฟล์หน้าเว็บ'
            if ($needNpmCi) { Invoke-Native 'npm ci' { npm ci --no-audit --no-fund } }
            Invoke-Native 'npm run build' { npm run build }
        }
        else {
            Write-Note 'ไฟล์หน้าเว็บไม่เปลี่ยน ข้ามการ build'
        }

        Write-Step 'อัปเดตฐานข้อมูล'
        Invoke-Artisan @('migrate', '--force')

        # รูปที่อัปโหลดเปิดที่ /media (ไม่ใช่ /storage ที่ web.config ซ่อนไว้) ลิงก์นี้ให้ IIS ส่งรูปได้ตรง
        # ไม่มีก็ยังแสดงได้ (Laravel ส่งให้แทน) จึงไม่หยุด deploy ถ้าสร้างไม่สำเร็จ
        if (-not (Test-Path 'public\media')) {
            Write-Step 'สร้างลิงก์ public\media สำหรับรูปที่อัปโหลด'
            & $Php 'artisan' 'storage:link'
            if (Test-Path 'public\media') { Write-Ok 'สร้างลิงก์แล้ว' }
            else { Write-Host '    สร้างลิงก์ไม่สำเร็จ รูปยังแสดงได้แต่ช้ากว่า ลองรัน php artisan storage:link ใน PowerShell แบบ Run as administrator' -ForegroundColor Yellow }
        }

        Write-Step 'รวบ cache ใหม่'
        Invoke-Artisan @('filament:assets')
        # ไม่ลบ packages.php/services.php (compiled) composer สร้างให้ใหม่เองเมื่อแพ็กเกจเปลี่ยน
        # ถ้าลบ ทุกคำขอที่เข้ามาจะแย่งกันสร้าง ทั้ง deploy และหน้าเว็บจึงเจอ Access is denied ได้
        Invoke-ArtisanWithRetry @('optimize:clear', '--except=compiled')
        Invoke-ArtisanWithRetry @('optimize')
    }
}
catch {
    Write-Host ''
    Write-Host ('ล้มเหลว: ' + $_.Exception.Message) -ForegroundColor Red
    $failed = $true
}
finally {
    # เปิดเว็บกลับเสมอ ไม่งั้นพังกลางทางแล้วเว็บค้างหน้าปิดปรับปรุงไปเรื่อย ๆ
    if ($wentDown) {
        Write-Step 'เปิดเว็บกลับ'
        & $script:Php 'artisan' 'up'
    }
}

# ---------- Scheduled Task ----------
if (-not $failed -and $InstallScheduler) {
    Write-Step 'ตั้ง Scheduled Task (schedule:run ทุก 1 นาที)'

    $taskName = 'hybridssw-scheduler'
    $action = New-ScheduledTaskAction -Execute ('"' + $Php + '"') -Argument 'artisan schedule:run' -WorkingDirectory $AppPath
    # ระบุช่วงเวลาทำซ้ำชัด ๆ ไม่พึ่งค่าเริ่มต้นของ Windows ที่ต่างกันไปตามเวอร์ชัน
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)
    $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
        -ExecutionTimeLimit (New-TimeSpan -Minutes 10) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

    Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings `
        -User 'SYSTEM' -RunLevel Highest -Force | Out-Null

    Start-ScheduledTask -TaskName $taskName

    # รอให้รอบที่เพิ่งสั่งรันเสร็จก่อน ถ้าเช็คทันทีจะได้รหัส 267009 ซึ่งแปลว่ากำลังรันอยู่ ไม่ใช่ error
    $deadline = (Get-Date).AddSeconds(60)
    while ((Get-ScheduledTask -TaskName $taskName).State -eq 'Running' -and (Get-Date) -lt $deadline) {
        Start-Sleep -Seconds 2
    }

    $info = Get-ScheduledTaskInfo -TaskName $taskName
    if ($info.LastTaskResult -eq 0) {
        Write-Ok ('ตั้งแล้ว รันล่าสุด ' + $info.LastRunTime + ' สำเร็จ รอบถัดไป ' + $info.NextRunTime)
    }
    elseif ($info.LastTaskResult -eq 267009) {
        Write-Ok ('ตั้งแล้ว กำลังรันรอบแรกอยู่ รอบถัดไป ' + $info.NextRunTime)
    }
    else {
        Write-Host ('    ตั้งแล้วแต่รอบแรกจบด้วยรหัส ' + $info.LastTaskResult + ' ลองรัน php artisan schedule:run เองดูว่าฟ้องอะไร') -ForegroundColor Yellow
    }
}

# ---------- ตรวจความพร้อม ----------
if (-not $failed) {
    Write-Step 'ตรวจความพร้อมของระบบจอง'
    & $Php 'artisan' 'gym:doctor'
}

$elapsed = [int]((Get-Date) - $started).TotalSeconds
Write-Host ''
if ($failed) {
    Write-Host ('Deploy ไม่สำเร็จ ใช้เวลา ' + $elapsed + ' วินาที  log: ' + $logFile) -ForegroundColor Red
}
else {
    Write-Host ('Deploy เสร็จ ใช้เวลา ' + $elapsed + ' วินาที  log: ' + $logFile) -ForegroundColor Green
}

Stop-Transcript | Out-Null
if ($failed) { exit 1 }
