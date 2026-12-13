$ErrorActionPreference = 'Stop'
$folder = Join-Path (Split-Path (Split-Path $PSScriptRoot -Parent) -Parent) '..\private\AgriSphere2'
$folder = (Resolve-Path -LiteralPath $folder).Path
$secret = Read-Host 'Enter the 16-character Gmail app password for agrisphere0@gmail.com' -AsSecureString
$ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
try {
    $value = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) -replace '\s',''
    if ($value -notmatch '^[A-Za-z0-9]{16}$') { throw 'Expected a 16-character app password.' }
    [IO.File]::WriteAllText((Join-Path $folder 'gmail.password'),$value,[Text.UTF8Encoding]::new($false))
    Write-Host 'Saved to the private XAMPP directory. No email has been sent.'
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    $secret.Dispose()
    Remove-Variable value -ErrorAction SilentlyContinue
}
