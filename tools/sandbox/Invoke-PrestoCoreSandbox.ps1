param(
    [Parameter(Mandatory = $true)][string]$CorePath,
    [switch]$Lifecycle,
    [switch]$HostedCheckout,
    [switch]$Reconcile,
    [switch]$WebhookProbe,
    [switch]$Webhook
)

$ErrorActionPreference = 'Stop'
$oldModulePath = $env:PSModulePath
$oldTls = [Net.ServicePointManager]::SecurityProtocol
$credential = $null
$ptr = [IntPtr]::Zero
$process = $null
try {
    $nativeModules = if ($PSVersionTable.PSEdition -eq 'Desktop') {
        [IO.Path]::Combine($env:SystemRoot, 'System32', 'WindowsPowerShell', 'v1.0', 'Modules')
    } else { [IO.Path]::Combine($PSHOME, 'Modules') }
    $env:PSModulePath = $nativeModules
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    . "$PSScriptRoot\PrestoStripeTestKey.ps1"
    $location = Get-PrestoSandboxLocation $CorePath
    if (-not [IO.File]::Exists($location.File)) { throw 'Primero configure la credencial Test.' }
    if ($Reconcile -and ($Lifecycle -or $HostedCheckout)) { throw 'Reconcile se ejecuta por separado.' }
    if (($WebhookProbe -or $Webhook) -and ($Reconcile -or $Lifecycle -or $HostedCheckout -or ($WebhookProbe -and $Webhook))) { throw 'La prueba de webhooks se ejecuta por separado.' }
    if ($HostedCheckout) {
        if (-not $Lifecycle) { throw 'HostedCheckout requiere Lifecycle.' }
        $browserModule = "$env:TEMP\presto-phase4-browser-tools\node_modules\playwright-core"
        $browserExe = "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe"
        if (-not [IO.File]::Exists("$browserModule\package.json") -or -not [IO.File]::Exists($browserExe)) {
            throw 'Faltan Playwright Core temporal o Microsoft Edge.'
        }
        [void](Get-Command node.exe -CommandType Application -ErrorAction Stop)
    }
    $php = @(Get-Command php.exe -CommandType Application -ErrorAction Stop)[0].Source
    $credential = Read-PrestoStripeTestKey $location
    Test-PrestoStripeCredential $credential
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($credential)
    if ($WebhookProbe) {
        $cli = "$env:TEMP\presto-phase4-stripe-cli\node_modules\@stripe\cli-win32-x64\bin\stripe.exe"
        if (-not [IO.File]::Exists($cli)) { throw 'Stripe CLI temporal no está disponible.' }
        $cliConfig = "$($location.Directory)\cli-$([Guid]::NewGuid().ToString('N')).toml"
        Assert-PrestoNoReparse $CorePath $cliConfig
        try {
            $probe = [Diagnostics.ProcessStartInfo]::new()
            $probe.FileName = $cli
            $probe.Arguments = '--config "{0}" --log-level error --color off listen --skip-update --print-secret' -f $cliConfig
            $probe.WorkingDirectory = $location.Directory
            $probe.UseShellExecute = $false
            $probe.CreateNoWindow = $true
            $probe.RedirectStandardOutput = $true
            $probe.RedirectStandardError = $true
            $probe.EnvironmentVariables.Clear()
            foreach ($name in @('SystemRoot', 'PATH', 'TEMP', 'TMP')) {
                $value = [Environment]::GetEnvironmentVariable($name, 'Process')
                if ($null -ne $value) { $probe.EnvironmentVariables[$name] = $value }
            }
            foreach ($name in @('HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'XDG_CONFIG_HOME')) {
                $probe.EnvironmentVariables[$name] = $location.Directory
            }
            $probe.EnvironmentVariables['STRIPE_API_KEY'] = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
            $probe.EnvironmentVariables['STRIPE_CLI_TELEMETRY_OPTOUT'] = '1'
            $process = [Diagnostics.Process]::Start($probe)
            $probe.EnvironmentVariables.Remove('STRIPE_API_KEY')
            $out = $process.StandardOutput.ReadToEndAsync()
            $err = $process.StandardError.ReadToEndAsync()
            if (-not $process.WaitForExit(45000)) { $process.Kill(); throw 'Stripe CLI agotó el tiempo de espera.' }
            $signingSecret = $out.GetAwaiter().GetResult().Trim()
            [void]$err.GetAwaiter().GetResult()
            if ($process.ExitCode -ne 0 -or $signingSecret -notmatch '^whsec_[A-Za-z0-9]+$') {
                throw 'La clave Test no permite obtener una sesión de webhook de Stripe CLI.'
            }
            Write-Host 'Stripe CLI autorizó una sesión de firma Test. No se mostró el secreto.'
            $signingSecret = $null
            return
        } finally {
            if ([IO.File]::Exists($cliConfig)) { [IO.File]::Delete($cliConfig) }
        }
    }
    $start = [Diagnostics.ProcessStartInfo]::new()
    $start.FileName = $php
    $runner = if ($Webhook) { 'core-stripe-webhook-smoke.php' } elseif ($Reconcile) { 'core-stripe-reconcile.php' } elseif ($Lifecycle) { 'core-stripe-lifecycle.php' } else { 'core-catalog-dry-run.php' }
    $start.Arguments = '"{0}" "{1}" "{2}"' -f "$PSScriptRoot\$runner", $CorePath, $location.Directory
    $start.WorkingDirectory = $location.Directory
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $start.EnvironmentVariables.Clear()
    foreach ($name in @('SystemRoot', 'PATH', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA')) {
        $value = [Environment]::GetEnvironmentVariable($name, 'Process')
        if ($null -ne $value) { $start.EnvironmentVariables[$name] = $value }
    }
    $start.EnvironmentVariables['STRIPE_SANDBOX_SECRET_KEY'] = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    $start.EnvironmentVariables['APP_ENV'] = 'local'
    $start.EnvironmentVariables['CAONA_APP_ENVIRONMENT'] = 'development'
    $start.EnvironmentVariables['APP_CONFIG_CACHE'] = "$($location.Directory)\no-config-cache.php"
    $start.EnvironmentVariables['APP_SERVICES_CACHE'] = "$($location.Directory)\services.php"
    $start.EnvironmentVariables['APP_PACKAGES_CACHE'] = "$($location.Directory)\packages.php"
    $start.EnvironmentVariables['DB_CONNECTION'] = 'sqlite'
    $start.EnvironmentVariables['DB_DATABASE'] = ':memory:'
    $start.EnvironmentVariables['LOG_CHANNEL'] = 'stderr'
    $start.EnvironmentVariables['BILLING_SANDBOX_ENABLED'] = 'true'
    $start.EnvironmentVariables['BILLING_SANDBOX_APPS'] = 'presto'
    $start.EnvironmentVariables['BILLING_ENVIRONMENT'] = 'sandbox'
    $start.EnvironmentVariables['PRESTO_SANDBOX_PRODUCT_ID'] = 'prod_Vt6kLQ2MJLmcka'
    $start.EnvironmentVariables['PRESTO_SANDBOX_MONTHLY_PRICE_ID'] = 'price_1UrKXO3zeQolFQK8ONvsBIDV'
    $start.EnvironmentVariables['PRESTO_SANDBOX_QUARTERLY_PRICE_ID'] = 'price_1UrKXS3zeQolFQK8Gf3Rfd0h'
    $start.EnvironmentVariables['PRESTO_SANDBOX_SEMIANNUAL_PRICE_ID'] = 'price_1UrKXW3zeQolFQK8kfsEBH1J'
    $start.EnvironmentVariables['PRESTO_SANDBOX_ANNUAL_PRICE_ID'] = 'price_1UrKXZ3zeQolFQK81t3fh8cD'
    $start.EnvironmentVariables['PRESTO_SANDBOX_PORTAL_CONFIGURATION'] = 'bpc_1UrKXk3zeQolFQK8hsCdI9eL'
    if ($Webhook) {
        $cli = "$env:TEMP\presto-phase4-stripe-cli\node_modules\@stripe\cli-win32-x64\bin\stripe.exe"
        if (-not [IO.File]::Exists($cli)) { throw 'Stripe CLI temporal no está disponible.' }
        $start.EnvironmentVariables['PRESTO_STRIPE_CLI_PATH'] = $cli
    }
    if ($HostedCheckout) {
        $start.EnvironmentVariables['PRESTO_HOSTED_CHECKOUT'] = '1'
        $start.EnvironmentVariables['PRESTO_PLAYWRIGHT_MODULE'] = $browserModule
        $start.EnvironmentVariables['PRESTO_BROWSER_EXE'] = $browserExe
    }
    $process = [Diagnostics.Process]::Start($start)
    $start.EnvironmentVariables.Remove('STRIPE_SANDBOX_SECRET_KEY')
    $stdout = $process.StandardOutput.ReadToEndAsync()
    $stderr = $process.StandardError.ReadToEndAsync()
    $process.WaitForExit()
    $result = $stdout.GetAwaiter().GetResult().Trim()
    [void]$stderr.GetAwaiter().GetResult()
    if ($Webhook) {
        $allowed = @('webhook_cli', 'webhook_database', 'webhook_listener', 'webhook_created', 'webhook_updated', 'webhook_cleanup')
        foreach ($line in ($result -split '[\r\n]+')) {
            if ($line -match '^([a-z_]+):(ok|failed)$' -and $allowed -contains $Matches[1]) { Write-Host $line }
        }
        if ($process.ExitCode -ne 0) { throw 'La prueba de webhooks Test quedó incompleta.' }
        Write-Host 'Webhook firmado de Stripe CLI verificado en Core local.'
    } elseif ($Reconcile) {
        if ($result -eq 'reconcile:ok' -and $process.ExitCode -eq 0) {
            Write-Host 'Conciliación de recursos sintéticos verificada.'
        } else { throw 'La conciliación requiere revisión de los manifiestos protegidos.' }
    } elseif ($Lifecycle) {
        # Only a fixed vocabulary may leave the protected child process.
        $allowed = @('bootstrap', 'migration', 'catalog', 'catalog_publish', 'workspace', 'checkout', 'checkout_retry', 'hosted_checkout', 'hosted_confirm', 'portal', 'clock', 'subscription', 'manual_coverage', 'manual_checkout', 'signed_event', 'event_lookup', 'event_handler', 'event_projection', 'event_manual', 'duplicate_event', 'cancellation', 'deferred_charge', 'deferred_sync', 'deferred_paid', 'deferred_status', 'renewal', 'failed_payment', 'failed_renewal_grace', 'reactivation', 'cleanup', 'cleanup_subscription', 'cleanup_customer', 'cleanup_clock')
        $allowed += @('failed_renewal_event_lookup', 'failed_renewal_signature', 'failed_renewal_policy', 'failed_renewal_deadline')
        $allowed += @('pending','unknown','suspended','active','blocked','none','other' | ForEach-Object { 'failed_renewal_policy_'+$_ })
        $allowed += @('exists','processed','subscription','period','event_time','status','paid_through','not_canceled' | ForEach-Object { 'failed_renewal_check_'+$_ })
        $allowed += @(10..29 | ForEach-Object { "hosted_$_" })
        $allowed += @('hosted_expired', 'hosted_open', 'hosted_unpaid', 'hosted_observe', 'hosted_sync', 'hosted_status')
        foreach ($action in @('checkout', 'checkout_retry', 'portal')) {
            foreach ($reason in @('billing_forbidden', 'billing_unavailable', 'workspace_forbidden', 'workspace_transfer_pending', 'offer_unavailable', 'tax_configuration_required', 'purchases_paused', 'operation_in_progress', 'session_expired', 'reconciliation_required', 'billing_client_transition_required')) {
                $allowed += "${action}_$reason"
            }
        }
        $lines = @($result -split '[\r\n]+' | Where-Object { $_ -match '^[a-z0-9_]+:(ok|blocked|failed)$' })
        foreach ($line in $lines) { if ($allowed -contains ($line.Split(':')[0])) { Write-Host $line } }
        if ($process.ExitCode -ne 0) { throw 'La prueba de ciclo comercial quedó incompleta.' }
        Write-Host 'Prueba sintética de Core y Stripe Test terminada.'
    } else {
        if ($process.ExitCode -ne 0) { throw 'Falló la verificación de catálogo.' }
        Write-Host 'Core verificó los cuatro precios en Stripe Test. No se publicaron cambios.'
    }
} catch {
    Write-Error 'La comprobación de Core Sandbox no terminó. Revise la configuración local y los permisos Test.' -ErrorAction Continue
    exit 1
} finally {
    if ($null -ne $process) { $process.Dispose() }
    if ($ptr -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
    if ($null -ne $credential) { $credential.Dispose() }
    $env:PSModulePath = $oldModulePath
    [Net.ServicePointManager]::SecurityProtocol = $oldTls
}
