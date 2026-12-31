# Installiert den Abiplaner-Server auf DIESEM Rechner, prueft ihn und entfernt
# ihn wieder MIT ALLEN DATEN. Nur fuer Wegwerf-Rechner (GitHub Actions).
#
#   powershell -File desktop\server\probelauf.ps1 -Wegwerfrechner [-Vorgaenger alt\Abiplaner-Server-Setup.exe]
#
# -Vorgaenger: zuerst diesen aelteren Installer ausfuehren und mit dem neuen
# aktualisieren.
#
# Ohne Umlaute, siehe desktop\bauen.ps1.
#Requires -RunAsAdministrator
param([switch]$Wegwerfrechner, [string]$Vorgaenger = '')
$ErrorActionPreference = 'Stop'
if (-not $Wegwerfrechner) { throw 'Loescht am Ende alle Daten des Abiplaner-Servers. Nur mit -Wegwerfrechner.' }

$Setup = Join-Path $PSScriptRoot 'Abiplaner-Server-Setup.exe'
$Programm = Join-Path $env:ProgramFiles 'Abiplaner-Server'
$Exe = Join-Path $Programm 'abiplaner-server.exe'
$Daten = Join-Path $env:ProgramData 'Abiplaner-Server'
$Dienst = 'AbiplanerServer'
$Name = $env:COMPUTERNAME.ToLower()

function Ok([string]$Was, [bool]$Bedingung) {
    if (-not $Bedingung) { throw "FEHLGESCHLAGEN: $Was" }
    Write-Host "ok  $Was" -ForegroundColor Green
}
function Installiere([string[]]$Argumente, [string]$Datei = $Setup) {
    $p = Start-Process -FilePath $Datei -ArgumentList (@('/S') + $Argumente) -Wait -PassThru
    return $p.ExitCode
}
function Antwort([string]$Url) {
    # curl.exe prueft gegen den Zertifikatspeicher von Windows (Schannel).
    # Ohne Sperrlisten: Die eigene Zertifizierungsstelle hat keine.
    $Code = & curl.exe -s -o NUL --ssl-no-revoke --max-time 20 -w '%{http_code}' $Url
    return "$Code"
}
function WarteAuf([string]$Url) {
    foreach ($i in 1..60) {
        if ((Antwort $Url) -eq '200') { return $true }
        Start-Sleep 1
    }
    return $false
}

# PHP mit der Umgebung des Dienstes (umgebung() in dienst.rs), nur mit Ausgabe hier.
function ServerPhp([string[]]$Argumente) {
    $env:APP_ENV = 'production'
    $env:APP_KEY = (Get-Content (Join-Path $Daten 'app-key') -Raw).Trim()
    $env:ABIPLANER_DATENBANK = Join-Path $Daten 'abiplaner.sqlite'
    $env:ABIPLANER_WINDOWS_DIENST = 'true'
    $env:LARAVEL_STORAGE_PATH = Join-Path $Daten 'storage'
    $env:CACHE_STORE = 'file'
    $env:PHPRC = Join-Path $Programm 'laufzeit'
    Push-Location (Join-Path $Programm 'app')
    try { return (& (Join-Path $Programm 'laufzeit\php.exe') @Argumente | Out-String) }
    finally {
        Pop-Location
        foreach ($v in 'APP_ENV', 'APP_KEY', 'ABIPLANER_DATENBANK', 'ABIPLANER_WINDOWS_DIENST', 'LARAVEL_STORAGE_PATH', 'CACHE_STORE', 'PHPRC') {
            Remove-Item "Env:$v" -ErrorAction SilentlyContinue
        }
    }
}
function Artisan([string[]]$Argumente) { return ServerPhp (@('artisan') + $Argumente + @('--no-interaction', '--no-ansi')) }

try {
    if ($Vorgaenger) {
        Ok 'Vorgaenger installiert' ((Installiere @("/NAMEN=$Name", '/PORT=8443') $Vorgaenger) -eq 0)
        Ok 'Vorgaenger laeuft' (WarteAuf "https://${Name}:8443/up")
        $Alt = @{
            Stand = Get-Content (Join-Path $Programm 'app\VERSION') -Raw
            Exe = (Get-FileHash $Exe).Hash
            Db = (Get-Item (Join-Path $Daten 'abiplaner.sqlite')).CreationTimeUtc
            Key = Get-Content (Join-Path $Daten 'app-key') -Raw
            Ca = (Get-FileHash (Join-Path $Daten 'https\abiplaner-ca.crt')).Hash
            Code = Get-Content (Join-Path $Daten 'storage\app\private\einrichtungscode.txt') -Raw
            Conf = Get-Content (Join-Path $Daten 'server.conf') -Raw
        }
        Set-Content (Join-Path $Programm 'app\veraltet.txt') 'x'
        Ok 'Update vom Vorgaenger' ((Installiere @()) -eq 0)
        Ok 'nach dem Update erreichbar, Zertifikat gilt' (WarteAuf "https://${Name}:8443/up")
        Ok 'Dienst laeuft nach dem Update' ((Get-Service $Dienst).Status -eq 'Running')
        $Stand = Get-Content (Join-Path $Programm 'app\VERSION') -Raw
        Write-Host "    $($Alt.Stand.Trim()) -> $($Stand.Trim())"
        Ok 'Anwendung ersetzt' ($Stand -ne $Alt.Stand)
        Ok 'Dienstprogramm ersetzt' ((Get-FileHash $Exe).Hash -ne $Alt.Exe)
        Ok 'keine alten Dateien uebrig' (-not (Test-Path (Join-Path $Programm 'app\veraltet.txt')))
        Ok 'Schluessel erhalten' ((Get-Content (Join-Path $Daten 'app-key') -Raw) -eq $Alt.Key)
        Ok 'Stammzertifikat erhalten' ((Get-FileHash (Join-Path $Daten 'https\abiplaner-ca.crt')).Hash -eq $Alt.Ca)
        Ok 'Einrichtungscode erhalten' ((Get-Content (Join-Path $Daten 'storage\app\private\einrichtungscode.txt') -Raw) -eq $Alt.Code)
        Ok 'Datenbank nicht neu angelegt' ((Get-Item (Join-Path $Daten 'abiplaner.sqlite')).CreationTimeUtc -eq $Alt.Db)
        Ok 'Einstellungen erhalten' ((Get-Content (Join-Path $Daten 'server.conf') -Raw) -eq $Alt.Conf)
        $Migrationen = Artisan @('migrate:status')
        Ok 'Datenbank auf dem neuen Stand' ($Migrationen -match 'add_verteilung_id_to_supervisions' -and $Migrationen -notmatch 'Pending')
        Ok 'Status nennt den Programmstand' ((& $Exe status | Out-String) -match [regex]::Escape($Stand.Trim()))
        & $Exe entfernen --mit-daten
        Ok 'Vorgaenger wieder entfernt' ($LASTEXITCODE -eq 0 -and -not (Test-Path $Daten))
    }

    # Fehler muessen gemeldet werden, ohne etwas zu veraendern
    Ok 'falsche Angaben werden abgelehnt' ((Installiere @('/HTTPS=quatsch')) -ne 0)
    $Lauscher = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Any, 8443)
    $Lauscher.Start()
    Ok 'belegter Port wird abgelehnt' ((Installiere @('/PORT=8443')) -ne 0)
    $Lauscher.Stop()
    Ok 'danach ist nichts eingerichtet' (-not (Get-Service $Dienst -ErrorAction SilentlyContinue))

    Ok 'Installation' ((Installiere @("/NAMEN=$Name", '/PORT=8443')) -eq 0)
    $s = Get-CimInstance Win32_Service -Filter "Name='$Dienst'"
    Ok 'Dienst laeuft' ($s.State -eq 'Running')
    Ok 'Dienst startet mit Windows' ($s.StartMode -eq 'Auto')
    Ok 'Dienst hat ein eigenes Konto ohne Adminrechte' ($s.StartName -eq "NT SERVICE\$Dienst")
    Ok 'HTTPS mit vertrautem Zertifikat' (WarteAuf "https://${Name}:8443/ersteinrichtung")

    $Rechte = (Get-Acl $Daten).Access | ForEach-Object { $_.IdentityReference.Value }
    Write-Host "    Zugriff: $($Rechte -join ', ')"
    Ok 'Datenordner: keine gewoehnlichen Benutzer' (-not ($Rechte -match 'Users|Benutzer|Everyone|Jeder'))
    Ok 'Datenordner: drei Berechtigte' (@($Rechte | Sort-Object -Unique).Count -eq 3)

    $Regel = Get-NetFirewallRule -DisplayName 'Abiplaner-Server'
    Ok 'Firewall nur Domaene und privat' ("$($Regel.Profile)" -eq 'Domain, Private')
    $Status = & $Exe status | Out-String
    Write-Host $Status
    Ok 'Status zeigt den Einrichtungscode' ($Status -match 'Einrichtungscode: [A-Z0-9]{5}-[A-Z0-9]{5}')

    # Startmenue: beide Eintraege fragen selbst nach Adminrechten (sonst zwei Fenster)
    $Menue = Join-Path $env:ProgramData 'Microsoft\Windows\Start Menu\Programs\Abiplaner-Server'
    foreach ($Eintrag in 'Status und Einrichtungscode', 'Passwort neu setzen') {
        $Bytes = [System.IO.File]::ReadAllBytes((Join-Path $Menue "$Eintrag.lnk"))
        Ok "Startmenue: $Eintrag als Administrator" (($Bytes[0x15] -band 0x20) -ne 0)
        $Ziel = (New-Object -ComObject WScript.Shell).CreateShortcut((Join-Path $Menue "$Eintrag.lnk")).TargetPath
        Ok "Startmenue: $Eintrag zeigt auf das Programm" ($Ziel -eq $Exe)
    }

    # Verdeckte Passworteingabe unter Windows (von "Passwort neu setzen" gebraucht)
    Ok 'Hilfsprogramm fuer die Passworteingabe liegt bei' (Test-Path (Join-Path $Programm 'app\vendor\symfony\console\Resources\bin\hiddeninput.exe'))

    # Oeffentliches Netz: Status warnt, privat nicht
    Get-NetConnectionProfile | Set-NetConnectionProfile -NetworkCategory Public
    Ok 'Status warnt bei oeffentlichem Netz' ((& $Exe status | Out-String) -match 'ACHTUNG')
    Get-NetConnectionProfile | Set-NetConnectionProfile -NetworkCategory Private
    Ok 'Status warnt nicht bei privatem Netz' ((& $Exe status | Out-String) -notmatch 'ACHTUNG')

    # Geordnetes Ende: FrankenPHP darf nicht abgeschossen werden muessen
    $Beginn = Get-Date
    & $Exe anhalten
    Ok 'Anhalten' ($LASTEXITCODE -eq 0)
    $Dauer = ((Get-Date) - $Beginn).TotalSeconds
    Write-Host "    Dauer: $Dauer s"
    Ok 'Anhalten gelingt geordnet' ($Dauer -lt 14)
    Ok 'kein Webserver uebrig' (-not (Get-Process frankenphp -ErrorAction SilentlyContinue))
    & $Exe starten
    Ok 'Starten' (WarteAuf "https://${Name}:8443/up")

    # Abstuerze
    Get-Process frankenphp | Stop-Process -Force
    Start-Sleep 5
    Ok 'Webserver kommt nach Absturz wieder' (WarteAuf "https://${Name}:8443/up")
    Get-Process abiplaner-server | Stop-Process -Force
    Start-Sleep 3
    Ok 'Webserver endet mit dem Dienst' (-not (Get-Process frankenphp -ErrorAction SilentlyContinue))
    Start-Sleep 12
    Ok 'Windows startet den Dienst neu' (WarteAuf "https://${Name}:8443/up")

    # Geplante Aufgaben
    Start-Sleep 65
    Ok 'geplante Aufgaben laufen' (Test-Path (Join-Path $Daten 'protokolle\aufgaben.txt'))
    $Fehler = Select-String -Path (Join-Path $Daten 'protokolle\aufgaben.txt') -Pattern 'Exception|Fatal' -Quiet
    Ok 'geplante Aufgaben ohne Fehler' (-not $Fehler)

    # Hinweis auf neue Versionen: echte Abfrage ueber HTTPS
    $Hinweis = Artisan @('abiplaner:version-pruefen', '--sofort')
    Write-Host "    $($Hinweis.Trim())"
    Ok 'Suche nach neuen Versionen erreicht abiplaner-bayern.de' ($Hinweis -match 'ist aktuell|Neue Version')

    # Umzug: Sicherung vom Einzelplatz einspielen, Passwort setzen, anmelden
    $Php = Join-Path $Programm 'laufzeit\php.exe'
    $Probe = Join-Path $PSScriptRoot 'umzug-probe.php'
    $App = Join-Path $Programm 'app'
    $Ca = Join-Path $Daten 'https\abiplaner-ca.crt'
    $Adresse = "https://${Name}:8443"
    $Ablage = Join-Path $env:TEMP 'abiplaner-umzug'
    New-Item -ItemType Directory -Force $Ablage | Out-Null
    $Code = (Get-Content (Join-Path $Daten 'storage\app\private\einrichtungscode.txt') -Raw).Trim()
    $env:PHPRC = Join-Path $Programm 'laufzeit'
    & $Php $Probe umziehen $App $Ablage $Adresse $Code $Ca
    Ok 'Umzug: Sicherung vom Einzelplatz eingespielt' ($LASTEXITCODE -eq 0)
    Remove-Item Env:PHPRC
    Write-Host (ServerPhp @($Probe, 'passwort', $App))
    Ok 'Umzug: Passwort neu gesetzt' ($LASTEXITCODE -eq 0)
    $env:PHPRC = Join-Path $Programm 'laufzeit'
    & $Php $Probe anmelden $App $Adresse $Ca
    Ok 'Umzug: Anmeldung am Schulserver' ($LASTEXITCODE -eq 0)
    Remove-Item Env:PHPRC

    # Grosses PDF: 200 Niederschriften mit den Grenzen des Windows-Servers
    Write-Host (ServerPhp @($Probe, 'kolloquien', $App))
    Ok '200 Kolloquien angelegt' ($LASTEXITCODE -eq 0)
    $env:PHPRC = Join-Path $Programm 'laufzeit'
    & $Php $Probe niederschriften $App $Adresse $Ca
    Ok '200 Niederschriften in einem PDF' ($LASTEXITCODE -eq 0)
    Remove-Item Env:PHPRC

    # Update ohne Angaben: Einstellungen, Daten und Zertifikat bleiben
    $Schluessel = Get-Content (Join-Path $Daten 'app-key') -Raw
    $Zertifikat = (Get-FileHash (Join-Path $Daten 'https\abiplaner-ca.crt')).Hash
    Ok 'Update' ((Installiere @()) -eq 0)
    Ok 'Update behaelt Adresse und Port' (WarteAuf "https://${Name}:8443/up")
    $env:PHPRC = Join-Path $Programm 'laufzeit'
    & $Php $Probe anmelden $App $Adresse $Ca
    Ok 'Umgezogene Daten nach dem Update noch da' ($LASTEXITCODE -eq 0)
    Remove-Item Env:PHPRC
    Ok 'Update behaelt den Schluessel' ((Get-Content (Join-Path $Daten 'app-key') -Raw) -eq $Schluessel)
    Ok 'Update behaelt das Stammzertifikat' ((Get-FileHash (Join-Path $Daten 'https\abiplaner-ca.crt')).Hash -eq $Zertifikat)

    # Deinstallation: ohne Fenster bleiben die Daten
    Start-Process -FilePath (Join-Path $Programm 'deinstallieren.exe') -ArgumentList '/S', "_?=$Programm" -Wait
    Ok 'Dienst entfernt' (-not (Get-Service $Dienst -ErrorAction SilentlyContinue))
    Ok 'Firewall-Regel entfernt' (-not (Get-NetFirewallRule -DisplayName 'Abiplaner-Server' -ErrorAction SilentlyContinue))
    Ok 'Stammzertifikat entfernt' (-not (Get-ChildItem Cert:\LocalMachine\Root | Where-Object Subject -like '*Abiplaner-Server*'))
    Ok 'Daten erhalten' (Test-Path (Join-Path $Daten 'abiplaner.sqlite'))

    # Neu installieren mit den alten Daten (Dienstkonto hat dieselbe Kennung)
    Ok 'erneute Installation' ((Installiere @()) -eq 0)
    Ok 'erneute Installation laeuft mit alten Daten' (WarteAuf "https://${Name}:8443/up")
    Ok 'alter Schluessel gilt weiter' ((Get-Content (Join-Path $Daten 'app-key') -Raw) -eq $Schluessel)
    Write-Host "`nAlles in Ordnung" -ForegroundColor Green
} catch {
    Write-Host "::error::$_"
    foreach ($Datei in 'dienst.txt', 'start.txt', 'webserver.txt', 'aufgaben.txt') {
        $Pfad = Join-Path $Daten "protokolle\$Datei"
        if (Test-Path $Pfad) { Write-Host "--- $Datei"; Get-Content $Pfad -Tail 40 }
    }
    Get-ChildItem (Join-Path $Daten 'storage\logs') -Filter *.log -ErrorAction SilentlyContinue | ForEach-Object {
        Write-Host "--- $($_.Name)"; Get-Content $_.FullName -Tail 15 | ForEach-Object { $_.Substring(0, [Math]::Min(400, $_.Length)) }
    }
    exit 1
} finally {
    if (Test-Path $Exe) { & $Exe entfernen --mit-daten }
}
