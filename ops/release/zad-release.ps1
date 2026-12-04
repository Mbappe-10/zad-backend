<#
  ZAD SYNC — partner release, step by step, on the owner's Windows machine.
  NOT RUN YET: treat every stage as untested until you have run it and read its output.

  Usage (one stage at a time, in this order):
    .\zad-release.ps1 -Stage check     -Root "C:\path\to\folder-with-the-3-repos"
    .\zad-release.ps1 -Stage backup    -Root ...
    .\zad-release.ps1 -Stage restore   -Root ... -Backup "<backup file>"
    .\zad-release.ps1 -Stage test      -Root ...
    .\zad-release.ps1 -Stage pretend   -Root ...          # on the STAGING environment's .env
    .\zad-release.ps1 -Stage merge     -Root ...          # only after staging journey passed
    .\zad-release.ps1 -Stage deploy    -Root ...
    .\zad-release.ps1 -Stage verify    -Root ...
    .\zad-release.ps1 -Stage rollback  -Root ... -MergeCommit <sha> -Repo zad-backend

  Secrets: none in this file. Database URLs live in the DPAPI store made by ops\backup\zad-backup-setup.ps1;
  Render deploy hooks are read from environment variables you set in your own session only
  ($env:ZAD_HOOK_BACKEND, $env:ZAD_HOOK_DASHBOARD, $env:ZAD_HOOK_APP). Never commit them.
#>
param(
    [Parameter(Mandatory)][ValidateSet('check', 'backup', 'restore', 'test', 'pretend', 'merge', 'deploy', 'verify', 'rollback')][string]$Stage,
    [Parameter(Mandatory)][string]$Root,
    [string]$Backup,
    [string]$MergeCommit,
    [ValidateSet('zad-backend', 'zad_app', 'zad-admin-dashboard')][string]$Repo,
    [string]$ApiUrl = 'https://zad-backend-w2a2.onrender.com'
)
$ErrorActionPreference = 'Stop'
$repos = [ordered]@{
    'zad-backend'         = @{ Branch = 'partner-final-release';  Main = 'main' }
    'zad-admin-dashboard' = @{ Branch = 'partner-final-settings'; Main = 'main' }
    'zad_app'             = @{ Branch = 'partner-final-ui';       Main = 'master' }
}
# Merge order: each PR's base is the previous one; GitHub retargets the next PR when its base merges.
$mergeOrder = @(
    @{ Repo = 'zad-backend'; Pr = 60 }, @{ Repo = 'zad-backend'; Pr = 61 }, @{ Repo = 'zad-backend'; Pr = 62 }, @{ Repo = 'zad-backend'; Pr = 63 },
    @{ Repo = 'zad-admin-dashboard'; Pr = 33 },
    @{ Repo = 'zad_app'; Pr = 76 }, @{ Repo = 'zad_app'; Pr = 77 }
)
function In($name, [scriptblock]$do) { Push-Location (Join-Path $Root $name); try { & $do } finally { Pop-Location } }
function Confirm($text) { if ((Read-Host "$text  اكتب نعم للمتابعة") -ne 'نعم') { throw 'أُلغي.' } }

switch ($Stage) {
    'check' {
        foreach ($r in $repos.Keys) {
            In $r {
                Write-Host "== $r" -ForegroundColor Cyan
                git fetch origin --prune
                git status --short --branch
                if (git status --porcelain) { Write-Warning "$r فيه تعديلات محلية غير محفوظة. احفظها أو انقلها قبل المتابعة." }
                git log --oneline -1 "origin/$($repos[$r].Main)"
                git log --oneline -1 "origin/$($repos[$r].Branch)"
            }
        }
        foreach ($m in $mergeOrder) {
            gh pr view $m.Pr --repo "Mbappe-10/$($m.Repo)" --json number,mergeable,mergeStateStatus,baseRefName --jq '"#\(.number) base=\(.baseRefName) \(.mergeable) \(.mergeStateStatus)"'
        }
        Write-Host 'Render: افتح كل خدمة → Settings → Build & Deploy → Auto-Deploy وسجّل الحالة.' -ForegroundColor Yellow
    }
    'backup' {
        In 'zad-backend\ops\backup' {
            if (-not (Test-Path "$env:LOCALAPPDATA\ZadBackup")) { .\zad-backup-setup.ps1 }   # asks for the URLs once, stores them with DPAPI
            .\zad-backup.ps1                                                                # pg_dump -Fc, verify, AES-256 + HMAC
        }
    }
    'restore' {
        if (-not $Backup) { throw 'حدد -Backup بمسار ملف النسخة.' }
        In 'zad-backend\ops\backup' { .\zad-restore.ps1 -Backup $Backup }                 # refuses production and non-empty targets
    }
    'test' {
        In 'zad-backend' { composer install --no-interaction; php artisan test }
        In 'zad-admin-dashboard' { npm ci; npm run typecheck; npm run build }
        In 'zad_app' { flutter pub get; flutter analyze lib/features/partner; flutter test test/features/partner; flutter build web --release }
    }
    'pretend' {
        In 'zad-backend' {
            git checkout $repos['zad-backend'].Branch; git pull --ff-only
            Confirm 'هذا يقرأ .env الحالي. تأكد إنه يشير لقاعدة Staging (فرع Neon منفصل) مو الإنتاج.'
            php artisan migrate:status
            php artisan migrate --pretend
        }
    }
    'merge' {
        Confirm 'الدمج بالترتيب: backend #60→#61→#62→#63، ثم dashboard #33، ثم app #76→#77. نجحت رحلة Staging والنسخة والاستعادة؟'
        foreach ($m in $mergeOrder) {
            gh pr merge $m.Pr --repo "Mbappe-10/$($m.Repo)" --merge   # merge commit, no squash, no force
            Start-Sleep -Seconds 10
        }
    }
    'deploy' {
        Confirm 'النشر: Backend أولاً ثم Dashboard ثم PWA. أخذت نسخة احتياطية اليوم؟ المفتاح partners.financeV2Enabled مقفل في الإنتاج؟'
        foreach ($h in 'ZAD_HOOK_BACKEND', 'ZAD_HOOK_DASHBOARD', 'ZAD_HOOK_APP') {
            $url = [Environment]::GetEnvironmentVariable($h)
            if ($url) { Invoke-RestMethod -Method Post -Uri $url | Out-Null; Write-Host "$h أُرسل"; Read-Host 'انتظر اكتمال النشر في Render ثم اضغط Enter' }
            else { Write-Warning "$h غير معرّف: انشر يدوياً من Render (Manual Deploy) أو يتم تلقائياً إذا Auto-Deploy مفعّل." }
        }
        Write-Host 'Migrations في الإنتاج: من Render Shell للباك اند: php artisan migrate --force (بعد النسخة الاحتياطية).' -ForegroundColor Yellow
    }
    'verify' {
        Invoke-WebRequest "$ApiUrl/up" -UseBasicParsing | Select-Object StatusCode
        Invoke-RestMethod "$ApiUrl/api/v1/app/bootstrap" | Out-Null; Write-Host 'bootstrap OK'
        Write-Host 'يدوياً: دخول، السوق، متجر الشريك، الكاشير، المخزون، الحاسبة، الأرشيف، الأسر المباشرة، الدفع بدون عملية حقيقية.' -ForegroundColor Yellow
    }
    'rollback' {
        if (-not $MergeCommit -or -not $Repo) { throw 'حدد -Repo و -MergeCommit (أحدث دمج أولاً).' }
        Write-Host 'أسرع خطوة: اقفل partners.financeV2Enabled من مركز التحكم.' -ForegroundColor Yellow
        In $Repo {
            git fetch origin; git checkout -B "revert-$($MergeCommit.Substring(0,7))" "origin/$($repos[$Repo].Main)"
            git revert -m 1 --no-edit $MergeCommit
            git push -u origin HEAD
            gh pr create --repo "Mbappe-10/$Repo" --base $repos[$Repo].Main --title "Revert $MergeCommit" --body 'تراجع آمن بدون حذف سجلات مالية.'
        }
        Write-Host 'قاعدة البيانات: لا ترجع migrations فيها سجلات مالية؛ الاستعادة تكون على قاعدة منفصلة فقط.' -ForegroundColor Yellow
    }
}
