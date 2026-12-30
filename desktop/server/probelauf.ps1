# Installiert den Abiplaner-Server auf DIESEM Rechner, prueft ihn und entfernt
# ihn wieder MIT ALLEN DATEN. Nur fuer Wegwerf-Rechner (GitHub Actions).
#
#   powershell -File desktop\server\probelauf.ps1 -Wegwerfrechner
#
# Ohne Umlaute, siehe desktop\bauen.ps1.
#Requires -RunAsAdministrator
param([switch]$Wegwerfrechner)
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
function Installiere([string[]]$Argumente) {
    $p = Start-Process -FilePath $Setup -ArgumentList (@('/S') + $Argumente) -Wait -PassThru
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

try {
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

    # Update ohne Angaben: Einstellungen, Daten und Zertifikat bleiben
    $Schluessel = Get-Content (Join-Path $Daten 'app-key') -Raw
    $Zertifikat = (Get-FileHash (Join-Path $Daten 'https\abiplaner-ca.crt')).Hash
    Ok 'Update' ((Installiere @()) -eq 0)
    Ok 'Update behaelt Adresse und Port' (WarteAuf "https://${Name}:8443/up")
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
    exit 1
} finally {
    if (Test-Path $Exe) { & $Exe entfernen --mit-daten }
}
