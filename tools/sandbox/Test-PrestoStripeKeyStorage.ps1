param([Parameter(Mandatory = $true)][string]$CorePath)

# Exercises only a new, randomly named synthetic file. Never opens the real key file.
$ErrorActionPreference = 'Stop'
$oldModulePath = $env:PSModulePath
$testDirectory = $null
$testFile = $null
$first = $null
$second = $null
$read = $null
try {
    $env:PSModulePath = if ($PSVersionTable.PSEdition -eq 'Desktop') {
        [IO.Path]::Combine($env:SystemRoot, 'System32', 'WindowsPowerShell', 'v1.0', 'Modules')
    } else { [IO.Path]::Combine($PSHOME, 'Modules') }
    . "$PSScriptRoot\PrestoStripeTestKey.ps1"
    $location = Get-PrestoSandboxLocation $CorePath
    $testDirectory = "$($location.Directory)\synthetic-test-$([Guid]::NewGuid().ToString('N'))"
    [void][IO.Directory]::CreateDirectory($testDirectory)
    Protect-PrestoPath $testDirectory $true $location.Sid $location.Icacls
    $testFile = "$testDirectory\synthetic.dpapi"
    $testLocation = @{ Directory = $testDirectory; File = $testFile; Sid = $location.Sid; Icacls = $location.Icacls }
    $first = [Security.SecureString]::new()
    foreach ($char in 'synthetic-first'.ToCharArray()) { $first.AppendChar($char) }
    $second = [Security.SecureString]::new()
    foreach ($char in 'synthetic-second'.ToCharArray()) { $second.AppendChar($char) }
    Save-PrestoStripeTestKey $first $testLocation
    if (-not (Test-PrestoPrivateAcl $testFile $false $location.Sid)) { throw 'ACL sintética inválida.' }
    $read = Read-PrestoStripeTestKey $testLocation
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($read)
    try { if ([Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) -ne 'synthetic-first') { throw 'DPAPI sintético inválido.' } }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr); $read.Dispose(); $read = $null }
    $blocked = $false
    try { Save-PrestoStripeTestKey $second $testLocation } catch { $blocked = $true }
    if (-not $blocked) { throw 'El reemplazo no autorizado no fue bloqueado.' }
    Save-PrestoStripeTestKey $second $testLocation -Replace
    $read = Read-PrestoStripeTestKey $testLocation
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($read)
    try { if ([Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) -ne 'synthetic-second') { throw 'Reemplazo sintético inválido.' } }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
    Write-Host 'DPAPI, ACL, rechazo de reemplazo y reemplazo atómico verificados con datos sintéticos.'
} finally {
    if ($null -ne $read) { $read.Dispose() }
    if ($null -ne $first) { $first.Dispose() }
    if ($null -ne $second) { $second.Dispose() }
    if ($null -ne $testFile -and [IO.File]::Exists($testFile)) { [IO.File]::Delete($testFile) }
    if ($null -ne $testDirectory -and [IO.Directory]::Exists($testDirectory)) { [IO.Directory]::Delete($testDirectory) }
    $env:PSModulePath = $oldModulePath
}
