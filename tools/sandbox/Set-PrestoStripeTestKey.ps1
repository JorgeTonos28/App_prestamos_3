param(
    [Parameter(Mandatory = $true)][string]$CorePath,
    [switch]$PrepareOnly,
    [switch]$Replace
)

$ErrorActionPreference = 'Stop'
$oldModulePath = $env:PSModulePath
$oldTls = [Net.ServicePointManager]::SecurityProtocol
$credential = $null
$stage = 'preparación de Windows'
try {
    try { $Host.UI.RawUI.WindowTitle = 'Presto | Stripe Test | entrada segura' } catch {}
    # Restrict module discovery only in this process, restoring it on exit.
    $nativeModules = if ($PSVersionTable.PSEdition -eq 'Desktop') {
        [IO.Path]::Combine($env:SystemRoot, 'System32', 'WindowsPowerShell', 'v1.0', 'Modules')
    } else {
        [IO.Path]::Combine($PSHOME, 'Modules')
    }
    if (-not [IO.Directory]::Exists($nativeModules)) { throw 'No se encontraron los módulos nativos de PowerShell.' }
    $env:PSModulePath = $nativeModules
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    . "$PSScriptRoot\PrestoStripeTestKey.ps1"
    $location = Get-PrestoSandboxLocation $CorePath
    $stage = 'conectividad HTTPS con Stripe Test'
    $client = New-PrestoStripeClient
    try {
        $response = $client.GetAsync('https://api.stripe.com/v1/account').GetAwaiter().GetResult()
        try {
            if ([int]$response.StatusCode -notin @(401, 403)) { throw 'Respuesta inesperada del servicio de prueba.' }
        } finally { $response.Dispose() }
    } finally { $client.Dispose() }
    $exists = [IO.File]::Exists($location.File)
    Write-Host 'Dependencias, DPAPI, permisos y conectividad verificados.'
    if ($exists) {
        if (-not $location.WasPrivate) { Write-Warning 'El archivo existente tenía permisos insuficientes. Se protegió sin leerlo. Sustituya la clave si pudo estar expuesta.' }
        else { Write-Host 'Existe un archivo protegido. Su contenido no se ha leído.' }
    } else { Write-Host 'No existe un archivo de credencial de un intento anterior.' }
    if ($location.Artifacts -gt 0) {
        Write-Warning 'Se protegieron archivos cifrados temporales de una operación anterior. No se leyó su contenido. Revise la carpeta privada antes de eliminarlos.'
    }
    if ($PrepareOnly) { return }
    if ($exists -and -not $Replace) { throw 'Ya existe una credencial. Ejecute con -Replace para sustituirla.' }
    $stage = 'entrada y validación de la clave restringida Test'
    $credential = Read-Host 'Pegue STRIPE_SANDBOX_SECRET_KEY (entrada oculta)' -AsSecureString
    Test-PrestoStripeCredential $credential
    $stage = 'almacenamiento protegido con DPAPI'
    Save-PrestoStripeTestKey $credential $location -Replace:$Replace
    Write-Host 'Clave Test validada y guardada con DPAPI para este usuario de Windows.'
} catch {
    if ($null -eq $credential) {
        if ($stage -in @('preparación de Windows', 'conectividad HTTPS con Stripe Test')) {
            Write-Host ('Detalle previo a la entrada: ' + $_.Exception.Message)
        }
        Write-Error "Falló la $stage. No se solicitó ni se guardó una clave nueva. Revise la ruta de Core, los permisos y la conexión." -ErrorAction Continue
    } else {
        if ($stage -eq 'entrada y validación de la clave restringida Test') {
            Write-Host "Comprobación pendiente o fallida: $script:PrestoStripeCheckStage"
            if ($script:PrestoStripeHttpStatus) { Write-Host "Último estado HTTP de Stripe: $script:PrestoStripeHttpStatus" }
        }
        Write-Error "Falló la $stage. No se muestra la credencial. La escritura usa reemplazo atómico; compruebe con -PrepareOnly antes de reintentar." -ErrorAction Continue
    }
    exit 1
} finally {
    if ($null -ne $credential) { $credential.Dispose() }
    $env:PSModulePath = $oldModulePath
    [Net.ServicePointManager]::SecurityProtocol = $oldTls
}
