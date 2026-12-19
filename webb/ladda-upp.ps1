<#
  Laddar upp webb/site till one.com med SFTP (OpenSSH, ingår i Windows).
  Du skriver lösenordet själv när sftp frågar – det sparas ingenstans.

  Exempel:
    .\ladda-upp.ps1 -MedInstall   # första gången
    .\ladda-upp.ps1               # uppdateringar

  Standardvärdena kommer från one.com:s kontrollpanel (2026-12-07): SFTP-värd och användare under
  Hosting > SSH & SFTP, och mappen för veckotipset.cedconab.se under Domän > PHP & underdomäner.
  SFTP-lösenordet skapas via "Skicka" på sidan SSH & SFTP.
#>
param(
    [string]$Vard = 'ssh.crbamknpu.service.one',
    [string]$Anvandare = 'crbamknpu_ssh',
    [string]$Mapp = 'webroots/a02f217e',
    [switch]$MedInstall, # ta med install.php (bara första gången)
    [switch]$BaraZip     # skapa bara site-uppladdning.zip för one.com:s filhanterare, ingen SFTP
)

$ErrorActionPreference = 'Stop'
$kalla = Join-Path $PSScriptRoot 'site'
if (-not (Test-Path (Join-Path $kalla 'config\config.php'))) {
    throw 'site\config\config.php saknas. Fyll i den först (se README.md).'
}
$konfigText = Get-Content (Join-Path $kalla 'config\config.php') -Raw
if ($konfigText -match "'namn' => '',") {
    Write-Warning "Databasens namn är tomt i config.php – fyll i 'db' innan du kör install.php."
}
if ($konfigText -match "'losen' => '',") {
    Write-Warning "Databasens lösenord är tomt i config.php – fyll i 'losen' under 'db' innan du laddar upp."
}

# Filer som inte ska upp: uppladdade bilder, loggar, mallen
$filer = Get-ChildItem $kalla -Recurse -File -Force | Where-Object {
    $rel = $_.FullName.Substring($kalla.Length + 1) -replace '\\', '/'
    -not ($rel -match '^data/(bilder|logg|swish)/' -or ($rel -match '^media/' -and $_.Name -ne '.htaccess') -or $rel -eq 'config/config.example.php' -or (-not $MedInstall -and $rel -eq 'install.php'))
}

if ($BaraZip) {
    # För one.com:s filhanterare: en zip att ladda upp och packa upp i underdomänens mapp
    $zip = Join-Path $PSScriptRoot 'site-uppladdning.zip'
    if (Test-Path $zip) { Remove-Item $zip }
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    $arkiv = [System.IO.Compression.ZipFile]::Open($zip, 'Create')
    foreach ($f in $filer) {
        $rel = $f.FullName.Substring($kalla.Length + 1) -replace '\\', '/'
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($arkiv, $f.FullName, $rel)
    }
    $arkiv.Dispose()
    Write-Host "Skapade $zip ($($filer.Count) filer). Den innehåller config.php med lösenord – dela den inte."
    return
}

$rader = @("-mkdir $Mapp")
$mappar = $filer | ForEach-Object { Split-Path ($_.FullName.Substring($kalla.Length + 1) -replace '\\', '/') -Parent } |
    Where-Object { $_ } | ForEach-Object { $_ -replace '\\', '/' } | Sort-Object -Unique
foreach ($m in @('data', 'data/bilder', 'data/logg', 'media') + $mappar) { $rader += "-mkdir `"$Mapp/$m`"" }
foreach ($f in $filer) {
    $rel = $f.FullName.Substring($kalla.Length + 1) -replace '\\', '/'
    $rader += "put `"$($f.FullName)`" `"$Mapp/$rel`""
}
$batch = New-TemporaryFile
Set-Content -Path $batch -Value $rader -Encoding ascii
Write-Host "Laddar upp $($filer.Count) filer till $Anvandare@$Vard`:$Mapp …"
# Inte "sftp -b": batchläget stänger av lösenordsinloggning. Kommandona skickas via stdin i stället,
# och sftp frågar efter lösenordet som vanligt. ("-mkdir" ger fel om mappen redan finns – det gör inget.)
Get-Content $batch | sftp "$Anvandare@$Vard"
Remove-Item $batch
Write-Host 'Klart. Läs igenom utskriften ovan – rader med "not found" eller "denied" betyder att något inte kom upp.'
if ($MedInstall) { Write-Host 'Kör install.php i webbläsaren och ta sedan bort den från servern.' }
