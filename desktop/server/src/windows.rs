//! Windows: Dienst, Rechte, Firewall, Stammzertifikat.

use std::ffi::{OsStr, OsString};
use std::fs;
use std::os::windows::ffi::OsStrExt;
use std::os::windows::fs::MetadataExt;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};

use abiplaner_gemeinsam::kommando;
use windows_service::service::{
    ServiceAccess, ServiceAction, ServiceActionType, ServiceControl, ServiceControlAccept, ServiceErrorControl,
    ServiceExitCode, ServiceFailureActions, ServiceFailureResetPeriod, ServiceInfo, ServiceStartType, ServiceState,
    ServiceStatus, ServiceType,
};
use windows_service::service_control_handler::{self, ServiceControlHandlerResult};
use windows_service::service_manager::{ServiceManager, ServiceManagerAccess};
use windows_service::{define_windows_service, service_dispatcher};

use crate::dienst::{self, Orte};
use crate::einstellungen::{self, Eingaben, Werte};

const DIENST: &str = "AbiplanerServer";
const ANZEIGENAME: &str = "Abiplaner-Server";
/// Virtuelles Dienstkonto: ohne Kennwort, ohne Adminrechte, nur für diesen Dienst.
const KONTO: &str = "NT SERVICE\\AbiplanerServer";
const REGEL: &str = "Abiplaner-Server";
const SID_ADMINS: &str = "S-1-5-32-544";
const SID_SYSTEM: &str = "S-1-5-18";

pub fn ausfuehren(befehl: &str, rest: &[String]) -> Result<(), String> {
    match befehl {
        "dienst" => service_dispatcher::start(DIENST, ffi_dienst).map_err(|f| format!("Nur für die Diensteverwaltung: {f}")),
        "pruefen" => pruefen(rest),
        "vorgaben" => vorgaben(Path::new(rest.first().ok_or("Zieldatei fehlt")?)),
        "einrichten" => einrichten(rest),
        "status" => status(rest),
        "passwort" => passwort(rest),
        "starten" => starten(),
        "anhalten" => anhalten(),
        "entfernen" => entfernen(rest.iter().any(|a| a == "--mit-daten")),
        _ => Err(format!("Unbekannter Befehl: {befehl}")),
    }
}

// --- Dienst -----------------------------------------------------------------

define_windows_service!(ffi_dienst, dienst_main);

static STOPP: AtomicBool = AtomicBool::new(false);

fn dienst_main(_argumente: Vec<OsString>) {
    let Ok(griff) = service_control_handler::register(DIENST, |ereignis| match ereignis {
        ServiceControl::Stop | ServiceControl::Shutdown => {
            STOPP.store(true, Ordering::SeqCst);
            ServiceControlHandlerResult::NoError
        }
        ServiceControl::Interrogate => ServiceControlHandlerResult::NoError,
        _ => ServiceControlHandlerResult::NotImplemented,
    }) else {
        return;
    };
    let zustand = |current_state, exit_code, wait_hint| {
        let _ = griff.set_service_status(ServiceStatus {
            service_type: ServiceType::OWN_PROCESS,
            current_state,
            controls_accepted: if current_state == ServiceState::Running {
                ServiceControlAccept::STOP | ServiceControlAccept::SHUTDOWN
            } else {
                ServiceControlAccept::empty()
            },
            exit_code,
            checkpoint: 0,
            wait_hint,
            process_id: None,
        });
    };

    // Schon jetzt „läuft“: Nach einem Update kann die Datenbank Minuten brauchen,
    // so lange wartet Windows auf einen startenden Dienst nicht.
    zustand(ServiceState::Running, ServiceExitCode::Win32(0), Duration::ZERO);
    kindprozesse_binden();

    let ergebnis = Orte::ermitteln().and_then(|orte| dienst::betreiben(&orte, &STOPP));
    zustand(
        ServiceState::Stopped,
        // Ungleich 0 löst die Wiederherstellung aus (Neustart durch Windows).
        if ergebnis.is_ok() { ServiceExitCode::Win32(0) } else { ServiceExitCode::ServiceSpecific(1) },
        Duration::ZERO,
    );
}

/// Kindprozesse enden mit dem Dienst, auch wenn er abstürzt oder abgeschossen
/// wird; und sie teilen sich eine Konsole, über die sie sich beenden lassen.
fn kindprozesse_binden() {
    use windows_sys::Win32::System::Console::AllocConsole;
    use windows_sys::Win32::System::JobObjects::*;
    use windows_sys::Win32::System::Threading::GetCurrentProcess;
    unsafe {
        AllocConsole();
        let job = CreateJobObjectW(std::ptr::null(), std::ptr::null());
        if job.is_null() {
            return;
        }
        let mut grenzen: JOBOBJECT_EXTENDED_LIMIT_INFORMATION = std::mem::zeroed();
        grenzen.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
        SetInformationJobObject(
            job,
            JobObjectExtendedLimitInformation,
            std::ptr::from_ref(&grenzen).cast(),
            size_of::<JOBOBJECT_EXTENDED_LIMIT_INFORMATION>() as u32,
        );
        // Der Griff bleibt absichtlich offen: Er schließt sich mit dem Prozess.
        AssignProcessToJobObject(job, GetCurrentProcess());
    }
}

fn verwaltung(rechte: ServiceManagerAccess) -> Result<ServiceManager, String> {
    ServiceManager::local_computer(None::<&str>, rechte).map_err(|f| format!("Diensteverwaltung: {f} (Als Administrator ausführen?)"))
}

/// None, wenn es den Dienst nicht gibt.
fn oeffnen(rechte: ServiceAccess) -> Result<Option<windows_service::service::Service>, String> {
    match verwaltung(ServiceManagerAccess::CONNECT)?.open_service(DIENST, rechte) {
        Ok(dienst) => Ok(Some(dienst)),
        Err(windows_service::Error::Winapi(f)) if f.raw_os_error() == Some(1060) => Ok(None),
        Err(f) => Err(format!("Dienst {DIENST}: {}", genau(&f))),
    }
}

fn genau(f: &windows_service::Error) -> String {
    match f {
        windows_service::Error::Winapi(w) => w.to_string(),
        f => f.to_string(),
    }
}

fn starten() -> Result<(), String> {
    let dienst = oeffnen(ServiceAccess::START | ServiceAccess::QUERY_STATUS)?.ok_or("Der Abiplaner-Server ist nicht installiert.")?;
    if dienst.query_status().is_ok_and(|s| s.current_state == ServiceState::Running) {
        return Ok(());
    }
    dienst.start::<&OsStr>(&[]).map_err(|f| format!("Der Dienst startet nicht: {}", genau(&f)))
}

fn anhalten() -> Result<(), String> {
    let Some(dienst) = oeffnen(ServiceAccess::STOP | ServiceAccess::QUERY_STATUS)? else {
        return Ok(());
    };
    let laeuft = || dienst.query_status().map(|s| s.current_state != ServiceState::Stopped).map_err(|f| genau(&f));
    if !laeuft()? {
        return Ok(());
    }
    let _ = dienst.stop();
    // Eine laufende Datenbank-Aktualisierung oder Sicherung wird abgewartet.
    let beginn = Instant::now();
    while laeuft()? {
        if beginn.elapsed() > Duration::from_secs(600) {
            return Err("Der Abiplaner-Server lässt sich nicht anhalten.".into());
        }
        std::thread::sleep(Duration::from_millis(300));
    }
    Ok(())
}

// --- Installationsprogramm --------------------------------------------------

pub fn ergebnisdatei(argumente: &[String]) -> Option<PathBuf> {
    argumente.iter().find_map(|a| a.strip_prefix("--ergebnis=")).map(PathBuf::from)
}

fn nur_eingaben(argumente: &[String]) -> Vec<String> {
    argumente.iter().filter(|a| !a.starts_with("--vertrauen=") && !a.starts_with("--ergebnis=")).cloned().collect()
}

/// Eingaben prüfen, bevor etwas verändert wird. Läuft der eigene Dienst,
/// belegt er seine Ports selbst — die gelten dann als frei.
fn pruefen(argumente: &[String]) -> Result<(), String> {
    let eingaben = Eingaben::aus_argumenten(&nur_eingaben(argumente))?;
    for datei in [&eingaben.zertifikat, &eingaben.schluessel] {
        if eingaben.art == "eigen" && !Path::new(datei).is_file() {
            return Err(format!("Diese Datei gibt es nicht: {datei}"));
        }
    }
    let eigene = laeuft_und_werte().map(|w| einstellungen::ports(&w)).unwrap_or_default();
    if eigene.contains(&eingaben.port) {
        return Ok(());
    }
    dienst::port_frei(eingaben.port)
}

fn laeuft_und_werte() -> Option<Werte> {
    let dienst = oeffnen(ServiceAccess::QUERY_STATUS).ok()??;
    if dienst.query_status().ok()?.current_state != ServiceState::Running {
        return None;
    }
    einstellungen::lesen(&Orte::ermitteln().ok()?.daten).ok()
}

fn einrichten(argumente: &[String]) -> Result<(), String> {
    let vertrauen = argumente.iter().any(|a| a == "--vertrauen=1");
    let eingaben = Eingaben::aus_argumenten(&nur_eingaben(argumente))?;
    let orte = Orte::ermitteln()?;

    schritt("Ein vorhandener Dienst wird angehalten");
    anhalten()?;
    dienst::port_frei(eingaben.port)?;
    let mut werte = eingaben.werte(dienst::port_frei(80).is_ok());
    if let Some(proxy) = einstellungen::lesen(&orte.daten).ok().and_then(|mut alt| alt.remove(einstellungen::INTERNET_PROXY)) {
        werte.insert(einstellungen::INTERNET_PROXY.into(), proxy);
    }

    schritt("Dienst wird eingetragen");
    dienst_eintragen(&orte)?;

    schritt("Zugriff auf den Datenordner wird eingestellt");
    datenordner_schuetzen(&orte.daten)?;
    if eingaben.art == "eigen" {
        // Kopie im geschützten Ordner: Das Dienstkonto käme an die Vorlage oft
        // nicht heran, und dort könnte sie jemand austauschen.
        let https = orte.daten.join("https");
        fs::create_dir_all(&https).map_err(|f| f.to_string())?;
        for (name, quelle, ziel) in [
            ("ABIPLANER_ZERTIFIKAT", &eingaben.zertifikat, "eigen.crt"),
            ("ABIPLANER_SCHLUESSEL", &eingaben.schluessel, "eigen.key"),
        ] {
            let ziel = https.join(ziel);
            if Path::new(quelle) != ziel {
                // Lesen und schreiben statt kopieren: So erbt die Datei die
                // Rechte des Ordners und nicht die der Vorlage.
                let inhalt = fs::read(quelle).map_err(|f| format!("{quelle}: {f}"))?;
                fs::write(&ziel, inhalt).map_err(|f| format!("{}: {f}", ziel.display()))?;
            }
            werte.insert(name.into(), ziel.to_string_lossy().to_string());
        }
    }
    fs::write(orte.daten.join(einstellungen::DATEI), einstellungen::als_text(&werte)).map_err(|f| format!("Einstellungen: {f}"))?;

    schritt("Firewall wird eingestellt");
    firewall_oeffnen(&orte, &einstellungen::ports(&werte))?;

    schritt("Dienst startet; das kann einige Minuten dauern");
    starten()?;
    warten_bis_bereit(&orte, einstellungen::hauptport(&werte))?;

    if eingaben.art == "intern" {
        stammzertifikat_bereitlegen(&orte, vertrauen)?;
    } else {
        vertrauen_entziehen(&orte);
        let _ = fs::remove_file(orte.programm.join("abiplaner-ca.crt"));
    }

    if let Some(datei) = ergebnisdatei(argumente) {
        ini_schreiben(&datei, &[
            ("Adresse", &einstellungen::adresse(&werte)),
            ("Code", &orte.einrichtungscode().unwrap_or_default()),
            ("Netz", &oeffentliches_netz().unwrap_or_default()),
        ])?;
    }
    println!("Fertig: {}", einstellungen::adresse(&werte));
    Ok(())
}

/// Ohne Umlaute: Das Installationsprogramm zeigt die Ausgabe an und liest sie als ANSI.
fn schritt(text: &str) {
    println!("{text} ...");
}

fn dienst_eintragen(orte: &Orte) -> Result<(), String> {
    let info = ServiceInfo {
        name: DIENST.into(),
        display_name: ANZEIGENAME.into(),
        service_type: ServiceType::OWN_PROCESS,
        start_type: ServiceStartType::AutoStart,
        error_control: ServiceErrorControl::Normal,
        executable_path: orte.programm.join("abiplaner-server.exe"),
        launch_arguments: vec!["dienst".into()],
        dependencies: vec![],
        account_name: Some(KONTO.into()),
        account_password: None,
    };
    let rechte = ServiceAccess::CHANGE_CONFIG | ServiceAccess::START | ServiceAccess::QUERY_STATUS;
    let dienst = match oeffnen(rechte)? {
        Some(dienst) => {
            dienst.change_config(&info).map_err(|f| format!("Dienst ändern: {}", genau(&f)))?;
            dienst
        }
        None => verwaltung(ServiceManagerAccess::CONNECT | ServiceManagerAccess::CREATE_SERVICE)?
            .create_service(&info, rechte)
            .map_err(|f| format!("Dienst eintragen: {}", genau(&f)))?,
    };
    let fehler = |f: windows_service::Error| format!("Dienst einstellen: {}", genau(&f));
    dienst.set_description("Planung der Abiturprüfungen: Webserver für die Rechner der Schule").map_err(fehler)?;
    let neustart = |s| ServiceAction { action_type: ServiceActionType::Restart, delay: Duration::from_secs(s) };
    dienst
        .update_failure_actions(ServiceFailureActions {
            reset_period: ServiceFailureResetPeriod::After(Duration::from_secs(86_400)),
            reboot_msg: None,
            command: None,
            // Danach aufgeben: Ein Fehler in den Einstellungen heilt nicht von selbst.
            actions: Some(vec![neustart(10), neustart(60), ServiceAction { action_type: ServiceActionType::None, delay: Duration::ZERO }]),
        })
        .map_err(fehler)?;
    dienst.set_failure_actions_on_non_crash_failures(true).map_err(fehler)
}

fn warten_bis_bereit(orte: &Orte, port: u16) -> Result<(), String> {
    let dienst = oeffnen(ServiceAccess::QUERY_STATUS)?.ok_or("Der Dienst fehlt.")?;
    let beginn = Instant::now();
    loop {
        if dienst::antwortet(port) {
            return Ok(());
        }
        let beendet = dienst.query_status().is_ok_and(|s| s.current_state == ServiceState::Stopped);
        if beendet || beginn.elapsed() > Duration::from_secs(600) {
            let protokoll = orte.protokolle().join("dienst.txt");
            let letzte = fs::read_to_string(&protokoll).unwrap_or_default();
            let letzte = letzte.lines().rfind(|z| z.contains("FEHLER")).unwrap_or("Der Webserver antwortet nicht.").to_string();
            // Sonst versuchte Windows es weiter, während hier der Fehler steht.
            let _ = anhalten();
            return Err(format!("{letzte}\nProtokolle: {}", orte.protokolle().display()));
        }
        std::thread::sleep(Duration::from_millis(500));
    }
}

fn system32(programm: &str) -> PathBuf {
    // Voller Pfad: Sonst fände Windows zuerst ein gleichnamiges Programm neben dem Installer.
    PathBuf::from(std::env::var_os("SystemRoot").unwrap_or_else(|| "C:\\Windows".into())).join("System32").join(programm)
}

fn aufrufen(programm: &str, argumente: &[&OsStr], was: &str) -> Result<(), String> {
    let ausgabe = kommando(&system32(programm)).args(argumente).output().map_err(|f| format!("{was}: {f}"))?;
    if ausgabe.status.success() {
        return Ok(());
    }
    Err(format!(
        "{was}: {}{}",
        String::from_utf8_lossy(&ausgabe.stdout).trim(),
        String::from_utf8_lossy(&ausgabe.stderr).trim()
    ))
}

/// Zugriff nur für Administratoren, System und das Dienstkonto.
///
/// In %ProgramData% darf jeder Benutzer Ordner anlegen. Ein vorbereiteter Ordner
/// (mit eigener Datenbank oder als Verknüpfung woandershin) darf deshalb nicht
/// übernommen werden: Er muss einem Administrator oder dem System gehören.
fn datenordner_schuetzen(daten: &Path) -> Result<(), String> {
    const VERWEIS: u32 = 0x400; // FILE_ATTRIBUTE_REPARSE_POINT
    match fs::symlink_metadata(daten) {
        Ok(m) if !m.is_dir() || m.file_attributes() & VERWEIS != 0 => {
            return Err(format!("{} ist kein gewöhnlicher Ordner. Bitte umbenennen und erneut installieren.", daten.display()));
        }
        Ok(_) => {
            let besitzer = besitzer_sid(daten)?;
            if besitzer != SID_ADMINS && besitzer != SID_SYSTEM {
                return Err(format!(
                    "Der Ordner {} gehört nicht den Administratoren. Er wurde nicht von diesem Installationsprogramm angelegt; bitte prüfen, umbenennen und erneut installieren.",
                    daten.display()
                ));
            }
        }
        Err(_) => fs::create_dir(daten).map_err(|f| format!("{}: {f}", daten.display()))?,
    }

    let pfad = daten.as_os_str();
    let recht = |konto: &str, art: &str| OsString::from(format!("{konto}:(OI)(CI){art}"));
    aufrufen("icacls.exe", &[pfad, "/setowner".as_ref(), format!("*{SID_ADMINS}").as_ref(), "/Q".as_ref()], "Besitzer des Datenordners")?;
    aufrufen(
        "icacls.exe",
        &[
            pfad,
            "/inheritance:r".as_ref(),
            "/grant:r".as_ref(),
            &recht(&format!("*{SID_ADMINS}"), "F"),
            &recht(&format!("*{SID_SYSTEM}"), "F"),
            &recht(KONTO, "M"),
            "/Q".as_ref(),
        ],
        "Rechte des Datenordners",
    )?;
    // Nach einer Neuinstallation: Vorhandenes erbt wieder vom Ordner.
    if fs::read_dir(daten).is_ok_and(|mut e| e.next().is_some()) {
        aufrufen("icacls.exe", &[daten.join("*").as_os_str(), "/reset".as_ref(), "/T".as_ref(), "/L".as_ref(), "/C".as_ref(), "/Q".as_ref()], "Rechte der vorhandenen Daten")?;
    }
    Ok(())
}

fn breit(text: &OsStr) -> Vec<u16> {
    text.encode_wide().chain([0]).collect()
}

fn besitzer_sid(pfad: &Path) -> Result<String, String> {
    use windows_sys::Win32::Foundation::LocalFree;
    use windows_sys::Win32::Security::Authorization::{ConvertSidToStringSidW, GetNamedSecurityInfoW, SE_FILE_OBJECT};
    use windows_sys::Win32::Security::OWNER_SECURITY_INFORMATION;
    unsafe {
        let mut sid = std::ptr::null_mut();
        let mut beschreibung = std::ptr::null_mut();
        let code = GetNamedSecurityInfoW(
            breit(pfad.as_os_str()).as_ptr(),
            SE_FILE_OBJECT,
            OWNER_SECURITY_INFORMATION,
            &mut sid,
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            &mut beschreibung,
        );
        if code != 0 {
            return Err(format!("Besitzer von {}: Fehler {code}", pfad.display()));
        }
        let mut text: *mut u16 = std::ptr::null_mut();
        let ok = ConvertSidToStringSidW(sid, &mut text);
        let ergebnis = if ok != 0 {
            let laenge = (0..).take_while(|i| *text.add(*i) != 0).count();
            Ok(String::from_utf16_lossy(std::slice::from_raw_parts(text, laenge)))
        } else {
            Err(format!("Besitzer von {} unbekannt", pfad.display()))
        };
        if !text.is_null() {
            LocalFree(text.cast());
        }
        LocalFree(beschreibung);
        ergebnis
    }
}

/// Nur Domänen- und privates Netz, nur für diesen Webserver.
fn firewall_oeffnen(orte: &Orte, ports: &[u16]) -> Result<(), String> {
    firewall_schliessen();
    let ports = ports.iter().map(u16::to_string).collect::<Vec<_>>().join(",");
    let programm = abiplaner_gemeinsam::frankenphp(&orte.programm.join("laufzeit"));
    let mut befehl = kommando(&system32("netsh.exe"));
    befehl
        .args(["advfirewall", "firewall", "add", "rule"])
        .arg(format!("name={REGEL}"))
        .args(["dir=in", "action=allow", "protocol=TCP", "profile=domain,private"])
        .arg(format!("localport={ports}"))
        .arg(format!("program={}", programm.display()));
    let ausgabe = befehl.output().map_err(|f| format!("Firewall: {f}"))?;
    if ausgabe.status.success() {
        Ok(())
    } else {
        Err(format!("Firewall: {}", String::from_utf8_lossy(&ausgabe.stdout).trim()))
    }
}

/// Name des Netzes, wenn Windows es als „öffentlich“ einstuft: Dann gilt die
/// Firewall-Regel dort nicht, und kein anderer Rechner erreicht den Server.
/// Betrachtet werden nur Netze mit Standardgateway, denn virtuelle Adapter
/// (Hyper-V u. a.) gelten oft als öffentlich, ohne dass es etwas ausmacht.
fn oeffentliches_netz() -> Option<String> {
    const ABFRAGE: &str = "[Console]::OutputEncoding = [Text.Encoding]::UTF8; \
        $weg = @(Get-NetRoute -DestinationPrefix '0.0.0.0/0','::/0' -ErrorAction SilentlyContinue).InterfaceIndex; \
        Get-NetConnectionProfile | Where-Object { [int]$_.NetworkCategory -eq 0 -and (-not $weg -or $weg -contains $_.InterfaceIndex) } | \
        Select-Object -First 1 -ExpandProperty Name";
    let ausgabe = kommando(&system32("WindowsPowerShell\\v1.0\\powershell.exe"))
        .args(["-NoProfile", "-NonInteractive", "-Command", ABFRAGE])
        .output()
        .ok()?;
    let name = String::from_utf8_lossy(&ausgabe.stdout).trim_start_matches('\u{feff}').trim().to_string();
    (!name.is_empty()).then_some(name)
}

fn firewall_schliessen() {
    // Scheitert, wenn es die Regel noch nicht gibt.
    let _ = kommando(&system32("netsh.exe"))
        .args(["advfirewall", "firewall", "delete", "rule"])
        .arg(format!("name={REGEL}"))
        .output();
}

/// Das öffentliche Stammzertifikat in den Programmordner legen (dort darf es
/// jeder lesen) und auf Wunsch auf diesem Rechner eintragen.
fn stammzertifikat_bereitlegen(orte: &Orte, vertrauen: bool) -> Result<(), String> {
    let quelle = orte.daten.join("https/abiplaner-ca.crt");
    let ziel = orte.programm.join("abiplaner-ca.crt");
    let inhalt = fs::read(&quelle).map_err(|f| format!("Stammzertifikat: {f}"))?;
    let geaendert = fs::read(&ziel).ok().as_ref() != Some(&inhalt);
    fs::write(&ziel, inhalt).map_err(|f| format!("Stammzertifikat: {f}"))?;

    if geaendert || !vertrauen {
        vertrauen_entziehen(orte);
    }
    if vertrauen {
        aufrufen("certutil.exe", &["-f".as_ref(), "-addstore".as_ref(), "Root".as_ref(), ziel.as_os_str()], "Stammzertifikat eintragen")?;
        let namen = fs::read_to_string(orte.daten.join("https/abiplaner-ca.namen")).unwrap_or_default();
        let _ = fs::write(vermerk(orte), format!("Abiplaner-Server {}", namen.lines().next().unwrap_or_default()));
    }
    Ok(())
}

/// Merkt sich, unter welchem Namen das Zertifikat auf diesem Rechner eingetragen ist.
fn vermerk(orte: &Orte) -> PathBuf {
    orte.daten.join("https/eingetragen.txt")
}

fn vertrauen_entziehen(orte: &Orte) {
    if let Ok(name) = fs::read_to_string(vermerk(orte)) {
        let name = name.trim();
        if name.starts_with("Abiplaner-Server ") {
            let _ = kommando(&system32("certutil.exe")).args(["-delstore", "Root", name]).output();
        }
        let _ = fs::remove_file(vermerk(orte));
    }
}

/// Bisherige Einstellungen für die Eingabeseite; leer beim ersten Mal.
fn vorgaben(ziel: &Path) -> Result<(), String> {
    let orte = Orte::ermitteln()?;
    let vorhanden = oeffnen(ServiceAccess::QUERY_STATUS)?.is_some();
    let werte = einstellungen::lesen(&orte.daten).unwrap_or_default();
    let wert = |name: &str| werte.get(name).cloned().unwrap_or_default();
    let port = if werte.is_empty() { String::new() } else { einstellungen::hauptport(&werte).to_string() };
    ini_schreiben(ziel, &[
        ("Installiert", if vorhanden { "1" } else { "0" }),
        ("Art", if werte.is_empty() { "" } else { einstellungen::art(&werte) }),
        ("Namen", &wert("ABIPLANER_NAMEN")),
        ("Port", &port),
        ("Zertifikat", &wert("ABIPLANER_ZERTIFIKAT")),
        ("Schluessel", &wert("ABIPLANER_SCHLUESSEL")),
        ("Email", &wert("ABIPLANER_EMAIL")),
        ("Proxys", &wert("ABIPLANER_PROXYS")),
    ])
}

/// UTF-16 mit BOM: Nur so liest NSIS Umlaute aus einer INI-Datei richtig.
pub fn ini_schreiben(datei: &Path, werte: &[(&str, &str)]) -> Result<(), String> {
    let mut text = String::from("\u{feff}[Abiplaner]\r\n");
    for (name, wert) in werte {
        text.push_str(&format!("{name}={}\r\n", wert.replace("\r\n", " ").replace('\n', " ")));
    }
    let bytes: Vec<u8> = text.encode_utf16().flat_map(u16::to_le_bytes).collect();
    fs::write(datei, bytes).map_err(|f| format!("{}: {f}", datei.display()))
}

fn kein_zugriff(orte: &Orte) -> bool {
    fs::File::open(orte.daten.join(einstellungen::DATEI)).is_err_and(|f| f.kind() == std::io::ErrorKind::PermissionDenied)
}

fn passwort(argumente: &[String]) -> Result<(), String> {
    let orte = Orte::ermitteln()?;
    let erhoeht = argumente.iter().any(|a| a == "--erhoeht");
    if kein_zugriff(&orte) {
        return if erhoeht { Err("Kein Zugriff auf den Datenordner.".into()) } else { als_administrator("passwort --erhoeht --warten") };
    }
    let rest: Vec<String> = argumente.iter().filter(|a| !["--erhoeht", "--warten"].contains(&a.as_str())).cloned().collect();
    konsole_vorbereiten();
    println!("Neues Passwort setzen – einen Moment bitte ...\n");
    dienst::passwort_setzen(&orte, &rest)
}

/// Ein Mausklick ins Fenster hielte sonst die Ausgabe an („Auswählen“ im
/// Titel), und PHP schreibt UTF-8.
fn konsole_vorbereiten() {
    use windows_sys::Win32::System::Console::{
        GetConsoleMode, GetStdHandle, SetConsoleMode, SetConsoleOutputCP, SetConsoleTitleW, ENABLE_EXTENDED_FLAGS,
        ENABLE_QUICK_EDIT_MODE, STD_INPUT_HANDLE,
    };
    unsafe {
        SetConsoleTitleW(breit("Abiplaner-Server: Passwort neu setzen".as_ref()).as_ptr());
        SetConsoleOutputCP(65001);
        let eingabe = GetStdHandle(STD_INPUT_HANDLE);
        let mut modus = 0;
        if GetConsoleMode(eingabe, &mut modus) != 0 {
            SetConsoleMode(eingabe, (modus & !ENABLE_QUICK_EDIT_MODE) | ENABLE_EXTENDED_FLAGS);
        }
    }
}

fn status(argumente: &[String]) -> Result<(), String> {
    let orte = Orte::ermitteln()?;
    if kein_zugriff(&orte) {
        if argumente.iter().any(|a| a == "--erhoeht") {
            return Err("Kein Zugriff auf den Datenordner.".into());
        }
        return als_administrator("status --erhoeht --warten");
    }
    let Some(dienst) = oeffnen(ServiceAccess::QUERY_STATUS)? else {
        return Err("Der Abiplaner-Server ist nicht installiert.".into());
    };
    let werte = einstellungen::lesen(&orte.daten)?;
    let laeuft = dienst.query_status().is_ok_and(|s| s.current_state == ServiceState::Running);
    let bereit = laeuft && dienst::antwortet(einstellungen::hauptport(&werte));
    println!("Abiplaner-Server {}", env!("CARGO_PKG_VERSION"));
    // Unterscheidet Testbuilds mit gleicher Versionsnummer (git describe).
    if let Ok(stand) = fs::read_to_string(orte.programm.join("app/VERSION")) {
        println!("Programmstand:    {}", stand.trim());
    }
    println!("Zustand:          {}", match (laeuft, bereit) {
        (true, true) => "läuft",
        (true, false) => "startet gerade oder hat ein Problem",
        _ => "angehalten",
    });
    println!("Adresse:          {}", einstellungen::adresse(&werte));
    match orte.einrichtungscode() {
        Some(code) => println!("Einrichtungscode: {code}"),
        None if bereit => println!("Einrichtungscode: keiner nötig, die Schule ist eingerichtet"),
        None => println!("Einrichtungscode: noch unbekannt, der Server ist nicht bereit"),
    }
    if let Some(netz) = oeffentliches_netz() {
        println!();
        println!("ACHTUNG: Windows stuft das Netz „{netz}“ als öffentlich ein.");
        println!("Andere Rechner erreichen den Server so nicht. Umstellen: Windows-Einstellungen,");
        println!("Netzwerk und Internet, Eigenschaften der Verbindung, „Privates Netzwerk“.");
        println!();
    }
    println!("Daten:            {}", orte.daten.display());
    println!("Protokolle:       {}", orte.protokolle().display());
    if !bereit {
        let text = fs::read_to_string(orte.protokolle().join("dienst.txt")).unwrap_or_default();
        if let Some(zeile) = text.lines().rfind(|z| z.contains("FEHLER")) {
            println!("Letzter Fehler:   {zeile}");
        }
    }
    Ok(())
}

/// Sich selbst mit der Windows-Abfrage „Als Administrator“ noch einmal starten.
fn als_administrator(argumente: &str) -> Result<(), String> {
    use windows_sys::Win32::UI::Shell::ShellExecuteW;
    use windows_sys::Win32::UI::WindowsAndMessaging::SW_SHOWNORMAL;
    let programm = std::env::current_exe().map_err(|f| f.to_string())?;
    let code = unsafe {
        ShellExecuteW(
            std::ptr::null_mut(),
            breit("runas".as_ref()).as_ptr(),
            breit(programm.as_os_str()).as_ptr(),
            breit(argumente.as_ref()).as_ptr(),
            std::ptr::null(),
            SW_SHOWNORMAL,
        )
    };
    if code as usize > 32 {
        // Alles Weitere steht im neuen Fenster; dieses hier soll nicht mit
        // „Zum Schließen …“ stehen bleiben.
        std::process::exit(0)
    } else {
        Err("Dafür sind Administratorrechte nötig.".into())
    }
}

fn entfernen(mit_daten: bool) -> Result<(), String> {
    let orte = Orte::ermitteln()?;
    anhalten()?;
    vertrauen_entziehen(&orte);
    firewall_schliessen();
    if let Some(dienst) = oeffnen(ServiceAccess::DELETE)? {
        dienst.delete().map_err(|f| format!("Dienst entfernen: {}", genau(&f)))?;
    }
    if mit_daten && orte.daten.exists() {
        fs::remove_dir_all(&orte.daten).map_err(|f| format!("Daten löschen: {f}"))?;
    }
    Ok(())
}
