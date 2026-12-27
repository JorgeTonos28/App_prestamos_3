# Shared Windows-only helpers. No PowerShell Security module is required.
Set-StrictMode -Version 2.0

function Initialize-PrestoDpapi {
    if ($PSVersionTable.PSEdition -eq 'Desktop') {
        [void][Reflection.Assembly]::LoadFrom(([Runtime.InteropServices.RuntimeEnvironment]::GetRuntimeDirectory() + 'System.Security.dll'))
    } else {
        [void][Reflection.Assembly]::LoadFrom([IO.Path]::Combine($PSHOME, 'System.Security.Cryptography.ProtectedData.dll'))
    }
    $plain = $null
    $sample = [byte[]](17, 29, 43)
    $entropy = [Text.Encoding]::UTF8.GetBytes('CaonaLabs.Presto.StripeSandbox.v1')
    try {
        $cipher = [Security.Cryptography.ProtectedData]::Protect($sample, $entropy, [Security.Cryptography.DataProtectionScope]::CurrentUser)
        $plain = [Security.Cryptography.ProtectedData]::Unprotect($cipher, $entropy, [Security.Cryptography.DataProtectionScope]::CurrentUser)
        if ($plain.Length -ne 3 -or $plain[0] -ne 17) { throw 'DPAPI no disponible.' }
    } finally {
        if ($null -ne $plain) { [Array]::Clear($plain, 0, $plain.Length) }
    }
}

function Get-PrestoWindowsAcl {
    param([string]$Path, [bool]$Directory)
    if ($PSVersionTable.PSEdition -eq 'Desktop') {
        if ($Directory) { return [IO.Directory]::GetAccessControl($Path) }
        return [IO.File]::GetAccessControl($Path)
    }
    if ($Directory) { return [IO.FileSystemAclExtensions]::GetAccessControl([IO.DirectoryInfo]::new($Path)) }
    return [IO.FileSystemAclExtensions]::GetAccessControl([IO.FileInfo]::new($Path))
}

function Test-PrestoPrivateAcl {
    param([string]$Path, [bool]$Directory, [string]$UserSid)
    $acl = Get-PrestoWindowsAcl $Path $Directory
    $owner = $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
    if (-not $acl.AreAccessRulesProtected -or $owner -notin @($UserSid, 'S-1-5-18')) { return $false }
    $userAllowed = $false
    foreach ($rule in $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])) {
        if ($rule.AccessControlType -eq [Security.AccessControl.AccessControlType]::Allow) {
            if ($rule.IdentityReference.Value -notin @($UserSid, 'S-1-5-18')) { return $false }
            if ($rule.IdentityReference.Value -eq $UserSid -and ($rule.FileSystemRights -band [Security.AccessControl.FileSystemRights]::FullControl) -eq [Security.AccessControl.FileSystemRights]::FullControl) { $userAllowed = $true }
        }
    }
    return $userAllowed
}

function Invoke-PrestoIcacls {
    param([string]$Executable, [string[]]$Arguments)
    & $Executable @Arguments *> $null
    if ($LASTEXITCODE -ne 0) { throw 'icacls no pudo proteger la ubicación privada.' }
}

function Protect-PrestoPath {
    param([string]$Path, [bool]$Directory, [string]$UserSid, [string]$Icacls)
    $acl = Get-PrestoWindowsAcl $Path $Directory
    $owner = $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
    if ($owner -notin @($UserSid, 'S-1-5-18')) { throw 'El propietario de la ubicación privada no es el usuario actual ni SYSTEM.' }
    if ($Directory) { $userGrant = "*${UserSid}:(OI)(CI)F"; $systemGrant = '*S-1-5-18:(OI)(CI)F' }
    else { $userGrant = "*${UserSid}:F"; $systemGrant = '*S-1-5-18:F' }
    Invoke-PrestoIcacls $Icacls @($Path, '/inheritance:r', '/grant:r', $userGrant, $systemGrant)
    # Remove any pre-existing explicit allow entries for other identities.
    $acl = Get-PrestoWindowsAcl $Path $Directory
    $others = @($acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]) |
        Where-Object { $_.AccessControlType -eq [Security.AccessControl.AccessControlType]::Allow -and $_.IdentityReference.Value -notin @($UserSid, 'S-1-5-18') } |
        ForEach-Object { $_.IdentityReference.Value } | Select-Object -Unique)
    foreach ($sid in $others) { Invoke-PrestoIcacls $Icacls @($Path, '/remove', "*$sid") }
    if (-not (Test-PrestoPrivateAcl $Path $Directory $UserSid)) { throw 'La verificación de permisos privados falló.' }
}

function Assert-PrestoNoReparse {
    param([string]$Root, [string]$Path)
    $rootFull = [IO.Path]::GetFullPath($Root).TrimEnd('\')
    $full = [IO.Path]::GetFullPath($Path)
    if (-not $full.StartsWith($rootFull + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Ruta privada fuera de Core.' }
    $cursor = $rootFull
    foreach ($part in $full.Substring($rootFull.Length + 1).Split('\')) {
        $cursor = [IO.Path]::Combine($cursor, $part)
        if ([IO.File]::Exists($cursor) -or [IO.Directory]::Exists($cursor)) {
            if (([IO.File]::GetAttributes($cursor) -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'No se admiten enlaces en la ruta privada.' }
        }
    }
}

function Get-PrestoSandboxLocation {
    param([string]$CorePath)
    if ($env:OS -ne 'Windows_NT' -or $PSVersionTable.PSVersion -lt [version]'5.1') { throw 'Se requiere Windows PowerShell 5.1 o PowerShell 7 en Windows.' }
    $root = [IO.Path]::GetFullPath($CorePath).TrimEnd('\')
    if (-not [IO.File]::Exists("$root\artisan") -or -not [IO.File]::Exists("$root\app\Services\Commercial\WorkspaceStatusProof.php")) { throw 'La ruta no corresponde al Core de desarrollo de esta fase.' }
    $git = @(Get-Command git.exe -CommandType Application -ErrorAction Stop)[0].Source
    $remote = & $git -c "safe.directory=$root" -C $root remote get-url origin 2>$null
    if ($LASTEXITCODE -ne 0 -or $remote -notmatch '^(https://github\.com/|git@github\.com:)JorgeTonos28/caonalabs_web_portal(\.git)?$') { throw 'El remoto de Core no coincide con el repositorio autorizado.' }
    $relative = 'storage/framework/testing/presto-phase4-sandbox/stripe-test-key.dpapi'
    & $git -c "safe.directory=$root" -C $root check-ignore --no-index --quiet -- $relative
    if ($LASTEXITCODE -ne 0) { throw 'La ubicación privada no está excluida de Git.' }
    $branch = & $git -c "safe.directory=$root" -C $root branch --show-current 2>$null
    if ($LASTEXITCODE -ne 0 -or $branch -ne 'codex/workspace-status-service-phase-4') { throw 'La rama de Core no es la rama de desarrollo autorizada.' }
    $icacls = [IO.Path]::Combine($env:SystemRoot, 'System32', 'icacls.exe')
    if (-not [IO.File]::Exists($icacls)) { throw 'icacls.exe no está disponible.' }
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    Initialize-PrestoDpapi
    $directory = "$root\storage\framework\testing\presto-phase4-sandbox"
    $file = "$directory\stripe-test-key.dpapi"
    Assert-PrestoNoReparse $root $file
    [void][IO.Directory]::CreateDirectory($directory)
    Assert-PrestoNoReparse $root $file
    $wasPrivate = $false
    if ([IO.File]::Exists($file)) { $wasPrivate = Test-PrestoPrivateAcl $file $false $sid }
    Protect-PrestoPath $directory $true $sid $icacls
    if ([IO.File]::Exists($file)) { Protect-PrestoPath $file $false $sid $icacls }
    $artifacts = @([IO.Directory]::GetFiles($directory, 'backup-*.dpapi')) + @([IO.Directory]::GetFiles($directory, 'key-*.tmp'))
    foreach ($artifact in $artifacts) {
        Assert-PrestoNoReparse $root $artifact
        Protect-PrestoPath $artifact $false $sid $icacls
    }
    $probe = "$directory\probe-$([Guid]::NewGuid().ToString('N')).tmp"
    try {
        $stream = [IO.File]::Open($probe, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        $stream.Dispose()
        Protect-PrestoPath $probe $false $sid $icacls
    } finally { if ([IO.File]::Exists($probe)) { [IO.File]::Delete($probe) } }
    return @{ Directory = $directory; File = $file; Sid = $sid; Icacls = $icacls; WasPrivate = $wasPrivate; Artifacts = $artifacts.Count }
}

function New-PrestoStripeClient {
    $assembly = if ($PSVersionTable.PSEdition -eq 'Desktop') {
        [Runtime.InteropServices.RuntimeEnvironment]::GetRuntimeDirectory() + 'System.Net.Http.dll'
    } else { [IO.Path]::Combine($PSHOME, 'System.Net.Http.dll') }
    [void][Reflection.Assembly]::LoadFrom($assembly)
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [TimeSpan]::FromSeconds(25)
    return $client
}

function Test-PrestoStripeCredential {
    param([Security.SecureString]$Credential)
    $script:PrestoStripeCheckStage = 'formato de clave restringida Test'
    $script:PrestoStripeHttpStatus = $null
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($Credential)
    $client = $null
    try {
        $secret = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
        if ($secret -notmatch '^rk_test_[A-Za-z0-9]+$') { throw 'Se requiere una clave restringida rk_test_.' }
        $client = New-PrestoStripeClient
        $client.DefaultRequestHeaders.Authorization = [Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $secret)
        $resources = @(
            @{ Path = 'products/prod_Vt6kLQ2MJLmcka'; Id = 'prod_Vt6kLQ2MJLmcka' },
            @{ Path = 'prices/price_1UrKXO3zeQolFQK8ONvsBIDV'; Id = 'price_1UrKXO3zeQolFQK8ONvsBIDV'; Amount = 3900; Interval = 'month'; Count = 1 },
            @{ Path = 'prices/price_1UrKXS3zeQolFQK8Gf3Rfd0h'; Id = 'price_1UrKXS3zeQolFQK8Gf3Rfd0h'; Amount = 11115; Interval = 'month'; Count = 3 },
            @{ Path = 'prices/price_1UrKXW3zeQolFQK8kfsEBH1J'; Id = 'price_1UrKXW3zeQolFQK8kfsEBH1J'; Amount = 19890; Interval = 'month'; Count = 6 },
            @{ Path = 'prices/price_1UrKXZ3zeQolFQK81t3fh8cD'; Id = 'price_1UrKXZ3zeQolFQK81t3fh8cD'; Amount = 37440; Interval = 'year'; Count = 1 },
            @{ Path = 'billing_portal/configurations/bpc_1UrKXk3zeQolFQK8hsCdI9eL'; Id = 'bpc_1UrKXk3zeQolFQK8hsCdI9eL' }
        )
        foreach ($resource in $resources) {
            $script:PrestoStripeCheckStage = if ($resource.Path.StartsWith('products/')) { 'lectura del producto Test autorizado' } elseif ($resource.Path.StartsWith('prices/')) { 'lectura de precios Test autorizados' } else { 'lectura del portal Test autorizado' }
            $response = $client.GetAsync("https://api.stripe.com/v1/$($resource.Path)").GetAwaiter().GetResult()
            try {
                $script:PrestoStripeHttpStatus = [int]$response.StatusCode
                if (-not $response.IsSuccessStatusCode) { throw 'La clave no tiene acceso de lectura a los recursos Test requeridos.' }
                $data = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
                if ($data.id -ne $resource.Id) { throw 'La cuenta o el catálogo Test no coincide con el autorizado.' }
                if ($null -eq $data.PSObject.Properties['livemode'] -or $data.livemode -ne $false) { throw 'No se pudo confirmar el modo Test.' }
                if ($resource.Path.StartsWith('products/') -and ($data.metadata.caona_app -ne 'presto' -or $data.metadata.environment -ne 'sandbox' -or -not $data.active)) {
                    throw 'El producto no pertenece al Sandbox autorizado de Presto.'
                }
                $isPrice = $resource.Path.StartsWith('prices/')
                if ($isPrice -and ($data.product -ne 'prod_Vt6kLQ2MJLmcka' -or -not $data.active -or $data.currency -ne 'usd' -or $data.unit_amount -ne $resource.Amount -or $data.recurring.interval -ne $resource.Interval -or $data.recurring.interval_count -ne $resource.Count -or $data.tax_behavior -ne 'exclusive')) {
                    throw 'El precio Test no coincide con el catálogo autorizado.'
                }
                if ($resource.Path.StartsWith('billing_portal/') -and ($data.name -ne 'Presto Sandbox' -or -not $data.active)) {
                    throw 'El portal Test no coincide con el autorizado.'
                }
            } finally { $response.Dispose() }
        }
    } finally {
        if ($null -ne $client) { $client.Dispose() }
        $secret = $null; $data = $null
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    }
}

function Save-PrestoStripeTestKey {
    param([Security.SecureString]$Credential, [hashtable]$Location, [switch]$Replace)
    $mutex = [Threading.Mutex]::new($false, "Local\CaonaLabs.Presto.StripeSandbox.$($Location.Sid)")
    $locked = $false
    try { $locked = $mutex.WaitOne(0) } catch [Threading.AbandonedMutexException] { $locked = $true }
    if (-not $locked) { $mutex.Dispose(); throw 'Otra operación de almacenamiento está en curso.' }
    $ptr = [IntPtr]::Zero
    $bytes = $null
    $tmp = "$($Location.Directory)\key-$([Guid]::NewGuid().ToString('N')).tmp"
    $backup = "$($Location.Directory)\backup-$([Guid]::NewGuid().ToString('N')).dpapi"
    $installed = $false
    $committed = $false
    $hadFile = [IO.File]::Exists($Location.File)
    try {
        if ($hadFile -and -not $Replace) { throw 'Ya existe una credencial protegida. Use -Replace para sustituirla.' }
        $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($Credential)
        $bytes = [byte[]]::new($Credential.Length * 2)
        [Runtime.InteropServices.Marshal]::Copy($ptr, $bytes, 0, $bytes.Length)
        $entropy = [Text.Encoding]::UTF8.GetBytes('CaonaLabs.Presto.StripeSandbox.v1')
        $cipher = [Security.Cryptography.ProtectedData]::Protect($bytes, $entropy, [Security.Cryptography.DataProtectionScope]::CurrentUser)
        $stream = [IO.File]::Open($tmp, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        try { $stream.Write($cipher, 0, $cipher.Length); $stream.Flush($true) } finally { $stream.Dispose() }
        Protect-PrestoPath $tmp $false $Location.Sid $Location.Icacls
        if ($hadFile) { [IO.File]::Replace($tmp, $Location.File, $backup) }
        else { [IO.File]::Move($tmp, $Location.File) }
        $installed = $true
        if (-not (Test-PrestoPrivateAcl $Location.File $false $Location.Sid)) { throw 'No se pudo confirmar la protección final del archivo.' }
        $committed = $true
    } catch {
        # Restore the previous encrypted file if installation or ACL verification failed.
        if ([IO.File]::Exists($backup)) {
            try {
                if ([IO.File]::Exists($Location.File)) { [IO.File]::Replace($backup, $Location.File, [Management.Automation.Language.NullString]::Value) }
                else { [IO.File]::Move($backup, $Location.File) }
                Protect-PrestoPath $Location.File $false $Location.Sid $Location.Icacls
            } catch {
                if ([IO.File]::Exists($backup)) { Protect-PrestoPath $backup $false $Location.Sid $Location.Icacls }
                throw 'La recuperación requiere revisión de los archivos cifrados en la carpeta privada.'
            }
        } elseif ($installed -and -not $hadFile -and [IO.File]::Exists($Location.File)) {
            [IO.File]::Delete($Location.File)
        }
        throw
    } finally {
        try {
            if ($null -ne $bytes) { [Array]::Clear($bytes, 0, $bytes.Length) }
            if ($ptr -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
            if ([IO.File]::Exists($tmp)) { [IO.File]::Delete($tmp) }
            if ($committed -and [IO.File]::Exists($backup)) {
                try { [IO.File]::Delete($backup) } catch { Write-Warning 'Quedó un respaldo cifrado en la carpeta privada.' }
            }
        } finally { $mutex.ReleaseMutex(); $mutex.Dispose() }
    }
}

function Read-PrestoStripeTestKey {
    param([hashtable]$Location)
    if (-not (Test-PrestoPrivateAcl $Location.File $false $Location.Sid)) { throw 'El archivo privado no tiene los permisos requeridos.' }
    $entropy = [Text.Encoding]::UTF8.GetBytes('CaonaLabs.Presto.StripeSandbox.v1')
    $cipher = [IO.File]::ReadAllBytes($Location.File)
    $plain = [Security.Cryptography.ProtectedData]::Unprotect($cipher, $entropy, [Security.Cryptography.DataProtectionScope]::CurrentUser)
    try {
        $secure = [Security.SecureString]::new()
        for ($i = 0; $i -lt $plain.Length; $i += 2) { $secure.AppendChar([char]([int]$plain[$i] -bor ([int]$plain[$i + 1] -shl 8))) }
        $secure.MakeReadOnly()
        return $secure
    } finally { [Array]::Clear($plain, 0, $plain.Length) }
}
