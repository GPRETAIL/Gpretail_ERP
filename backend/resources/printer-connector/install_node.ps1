# Installs Node.js (current LTS) from nodejs.org when this PC does not have it.
# Called by install_autostart.bat and run.bat. Exit code 0 = Node.js is installed.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

function Write-Step($text) { Write-Host $text }

if ([Environment]::OSVersion.Version.Major -lt 10) {
    Write-Host '[ERROR] Node.js needs Windows 10 or newer. Install Node.js from https://nodejs.org/ by hand.'
    exit 1
}

$arch = if ($env:PROCESSOR_ARCHITEW6432) { $env:PROCESSOR_ARCHITEW6432 } else { $env:PROCESSOR_ARCHITECTURE }
$arch = switch ($arch) { 'ARM64' { 'arm64' } 'x86' { 'x86' } default { 'x64' } }

try {
    Write-Step 'Node.js is not installed. Finding the current LTS version on nodejs.org...'
    $releases = Invoke-RestMethod -Uri 'https://nodejs.org/dist/index.json' -UseBasicParsing
    $release = $releases | Where-Object { $_.lts -and ($_.files -contains "win-$arch-msi") -and ([int]($_.version.TrimStart('v').Split('.')[0]) -ge 20) } | Select-Object -First 1
    if (-not $release) { throw "No Node.js LTS installer was found for Windows $arch." }

    $version = $release.version
    $msiName = "node-$version-$arch.msi"
    $base = "https://nodejs.org/dist/$version"
    $msiPath = Join-Path $env:TEMP $msiName

    Write-Step "Downloading Node.js $version ($arch)..."
    Invoke-WebRequest -Uri "$base/$msiName" -OutFile $msiPath -UseBasicParsing

    # Check the download against the checksum nodejs.org publishes for this release.
    $sums = (Invoke-WebRequest -Uri "$base/SHASUMS256.txt" -UseBasicParsing).Content
    $line = ($sums -split "`n") | Where-Object { $_ -match "\s$([regex]::Escape($msiName))\s*$" } | Select-Object -First 1
    if (-not $line) { throw 'The Node.js checksum list does not include this installer.' }
    $expected = ($line -split '\s+')[0].ToLower()
    $actual = (Get-FileHash -Path $msiPath -Algorithm SHA256).Hash.ToLower()
    if ($expected -ne $actual) {
        Remove-Item $msiPath -Force -ErrorAction SilentlyContinue
        throw 'The downloaded Node.js installer did not match its checksum, so it was not installed.'
    }

    Write-Step 'Installing Node.js. Choose Yes if Windows asks for permission...'
    $process = Start-Process -FilePath 'msiexec.exe' -ArgumentList @('/i', "`"$msiPath`"", '/qb', '/norestart') -Verb RunAs -Wait -PassThru
    Remove-Item $msiPath -Force -ErrorAction SilentlyContinue
    if ($process.ExitCode -eq 1602) { throw 'Node.js was not installed because the Windows permission prompt was cancelled.' }
    if ($process.ExitCode -ne 0 -and $process.ExitCode -ne 3010) { throw "The Node.js installer stopped with code $($process.ExitCode)." }

    Write-Step "Node.js $version is installed."
    exit 0
}
catch {
    Write-Host "[ERROR] $($_.Exception.Message)"
    Write-Host 'Check the internet connection and try again, or install Node.js from https://nodejs.org/ by hand.'
    exit 1
}
