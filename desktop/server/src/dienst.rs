//! Der eigentliche Betrieb: Datenbank vorbereiten, Webserver starten und
//! überwachen, jede Minute die geplanten Aufgaben (nächtliche Sicherung).
//! Gegenstück zu docker/schule/start.sh. Läuft als Windows-Dienst und zum
//! Ausprobieren auf jedem System im Vordergrund.

use std::fs;
use std::io::Write;
use std::net::{SocketAddr, TcpStream};
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use abiplaner_gemeinsam::{app_schluessel, frankenphp, kommando, opcache_ordner, ordner_anlegen, protokoll};

use crate::einstellungen::{self, Werte};

/// So oft darf der Webserver in `ABSTURZ_FRIST` abstürzen, bevor der Dienst aufgibt.
const ABSTUERZE: usize = 5;
const ABSTURZ_FRIST: Duration = Duration::from_secs(600);
/// So lange hat der Webserver Zeit, laufende Anfragen zu beenden.
const STOPP_FRIST: Duration = Duration::from_secs(15);
/// Ab dieser Größe wird ein Protokoll beim Start beiseitegelegt.
const PROTOKOLL_GRENZE: u64 = 5 * 1024 * 1024;

pub struct Orte {
    /// Programmordner mit app/, laufzeit/ und Caddyfile
    pub programm: PathBuf,
    pub daten: PathBuf,
}

impl Orte {
    pub fn ermitteln() -> Result<Self, String> {
        let programm = match std::env::var_os("ABIPLANER_SERVER_PROGRAMM") {
            // Nur zum Ausprobieren aus dem Quelltext; im fertigen Programm
            // bestimmt allein der Speicherort, was ausgeführt wird.
            Some(ordner) if cfg!(debug_assertions) => PathBuf::from(ordner),
            _ => abiplaner_gemeinsam::ohne_unc(std::env::current_exe().map_err(|f| f.to_string())?)
                .parent()
                .ok_or("Programmordner unbekannt")?
                .to_path_buf(),
        };
        Ok(Self { programm, daten: datenordner()? })
    }

    pub fn protokolle(&self) -> PathBuf {
        self.daten.join("protokolle")
    }

    pub fn einrichtungscode(&self) -> Option<String> {
        fs::read_to_string(self.daten.join("storage/app/private/einrichtungscode.txt"))
            .ok()
            .map(|t| t.trim().to_string())
            .filter(|t| !t.is_empty())
    }
}

fn datenordner() -> Result<PathBuf, String> {
    #[cfg(not(windows))]
    return std::env::var_os("ABIPLANER_DATEN").map(PathBuf::from).ok_or_else(|| "ABIPLANER_DATEN fehlt".into());
    #[cfg(windows)]
    {
        if let (true, Some(ordner)) = (cfg!(debug_assertions), std::env::var_os("ABIPLANER_DATEN")) {
            return Ok(PathBuf::from(ordner));
        }
        std::env::var_os("ProgramData")
            .map(|p| PathBuf::from(p).join("Abiplaner-Server"))
            .ok_or_else(|| "%ProgramData% fehlt".into())
    }
}

/// Eine Zeile mit Zeitstempel (UTC) in protokolle/dienst.txt.
pub fn melde(orte: &Orte, text: &str) {
    if let Ok(mut datei) = protokoll(&orte.protokolle(), "dienst.txt") {
        let _ = writeln!(datei, "{} {text}", zeitstempel());
    }
    if cfg!(debug_assertions) {
        eprintln!("{text}");
    }
}

fn zeitstempel() -> String {
    let s = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0);
    let (tag, rest) = ((s / 86400) as i64, s % 86400);
    // Tage seit 1970 → Datum (Howard Hinnant, civil_from_days)
    let z = tag + 719_468;
    let ära = z.div_euclid(146_097);
    let doe = z.rem_euclid(146_097);
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    let j = yoe + ära * 400 + i64::from(m <= 2);
    format!("{j:04}-{m:02}-{d:02} {:02}:{:02}:{:02}Z", rest / 3600, rest / 60 % 60, rest % 60)
}

/// Läuft, bis `stopp` gesetzt ist (Ok) oder etwas nicht mehr zu retten ist (Err).
pub fn betreiben(orte: &Orte, stopp: &AtomicBool) -> Result<(), String> {
    fs::create_dir_all(orte.protokolle()).map_err(|f| format!("Protokollordner: {f}"))?;
    protokolle_kuerzen(&orte.protokolle());
    melde(orte, &format!("Abiplaner-Server {} startet", env!("CARGO_PKG_VERSION")));

    let ergebnis = starten_und_ueberwachen(orte, stopp);
    match &ergebnis {
        Ok(()) => melde(orte, "Beendet"),
        Err(f) => melde(orte, &format!("FEHLER: {f}")),
    }
    ergebnis
}

fn starten_und_ueberwachen(orte: &Orte, stopp: &AtomicBool) -> Result<(), String> {
    let werte = einstellungen::lesen(&orte.daten)?;
    ordner_anlegen(&orte.daten)?;
    for unter in ["temp", "https"] {
        fs::create_dir_all(orte.daten.join(unter)).map_err(|f| format!("Datenordner: {f}"))?;
    }
    let mut umgebung = umgebung(orte, &werte)?;

    // Beides läuft immer bis zum Ende, auch wenn der Dienst inzwischen gestoppt
    // wird: Eine Datenbank-Migration bricht man nicht mittendrin ab.
    artisan_abwarten(orte, &umgebung, "abiplaner:vorbereiten", "Die Datenbank ließ sich nicht vorbereiten")?;
    artisan_abwarten(orte, &umgebung, "abiplaner:https", "Adresse oder HTTPS ist falsch eingestellt")?;
    let ergaenzung = fs::read_to_string(orte.daten.join("https/umgebung")).map_err(|f| format!("https/umgebung: {f}"))?;
    for (name, wert) in ergaenzung.lines().filter_map(|z| z.split_once('=')) {
        umgebung.retain(|(n, _)| n != name);
        umgebung.push((name.to_string(), wert.to_string()));
    }

    let mut webserver = webserver_starten(orte, &umgebung)?;
    melde(orte, &format!("Webserver gestartet: {}", einstellungen::adresse(&werte)));
    let mut abstuerze: Vec<Instant> = Vec::new();
    let mut aufgaben: Option<Child> = None;
    let mut minute = minute_jetzt();

    while !stopp.load(Ordering::SeqCst) {
        std::thread::sleep(Duration::from_millis(500));

        if let Ok(Some(status)) = webserver.try_wait() {
            abstuerze.retain(|z| z.elapsed() < ABSTURZ_FRIST);
            abstuerze.push(Instant::now());
            if abstuerze.len() >= ABSTUERZE {
                aufgaben_abwarten(aufgaben);
                return Err(format!("Der Webserver beendet sich immer wieder ({status}). Einzelheiten: webserver.txt"));
            }
            melde(orte, &format!("Webserver unerwartet beendet ({status}), Neustart"));
            std::thread::sleep(Duration::from_secs(2));
            webserver = webserver_starten(orte, &umgebung)?;
        }

        // Zu jeder vollen Minute, nicht alle 60 Sekunden: Sonst verschiebt sich
        // der Takt, und die Minute der nächtlichen Sicherung fiele mal aus.
        if minute_jetzt() != minute && aufgaben.as_mut().is_none_or(|a| !matches!(a.try_wait(), Ok(None))) {
            minute = minute_jetzt();
            aufgaben = artisan(orte, &umgebung, "schedule:run", "aufgaben.txt").and_then(|mut b| b.spawn().map_err(|f| f.to_string())).ok();
        }
    }

    melde(orte, "Wird beendet");
    webserver_beenden(&mut webserver);
    aufgaben_abwarten(aufgaben);
    Ok(())
}

fn minute_jetzt() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs() / 60).unwrap_or(0)
}

/// Eine laufende Sicherung noch fertig werden lassen.
fn aufgaben_abwarten(aufgaben: Option<Child>) {
    if let Some(mut kind) = aufgaben {
        let _ = kind.wait();
    }
}

fn umgebung(orte: &Orte, werte: &Werte) -> Result<Vec<(String, String)>, String> {
    // Schrägstriche: Die Pfade landen im Caddyfile, dort wäre „\\“ ein Sonderzeichen.
    let pfad = |p: PathBuf| p.to_string_lossy().replace('\\', "/");
    let daten = &orte.daten;
    let mut u: Vec<(String, String)> = [
        ("APP_ENV", "production".to_string()),
        ("APP_DEBUG", "false".into()),
        ("APP_KEY", app_schluessel(daten)?),
        ("APP_URL", einstellungen::adresse(werte)),
        ("SESSION_SECURE_COOKIE", "false".into()),
        ("ABIPLANER_APP", pfad(orte.programm.join("app"))),
        ("ABIPLANER_DATENBANK", pfad(daten.join("abiplaner.sqlite"))),
        ("ABIPLANER_HTTPS_ORDNER", pfad(daten.join("https"))),
        ("ABIPLANER_WINDOWS_DIENST", "true".into()),
        ("ABIPLANER_PROXYS", "keine".into()),
        ("LARAVEL_STORAGE_PATH", pfad(daten.join("storage"))),
        ("LOG_CHANNEL", "daily".into()),
        ("LOG_LEVEL", "warning".into()),
        ("SESSION_DRIVER", "database".into()),
        ("CACHE_STORE", "file".into()),
        ("QUEUE_CONNECTION", "sync".into()),
        ("MAIL_MAILER", "log".into()),
        ("XDG_CONFIG_HOME", pfad(daten.join("caddy"))),
        ("XDG_DATA_HOME", pfad(daten.join("caddy"))),
        ("PHPRC", pfad(orte.programm.join("laufzeit"))),
        ("ABIPLANER_OPCACHE", opcache_ordner(env!("CARGO_PKG_VERSION"), daten)),
        ("TEMP", daten.join("temp").to_string_lossy().to_string()),
        ("TMP", daten.join("temp").to_string_lossy().to_string()),
    ]
    .into_iter()
    .map(|(n, w)| (n.to_string(), w))
    .collect();
    for (name, wert) in werte {
        u.retain(|(n, _)| n != name);
        u.push((name.clone(), wert.clone()));
    }
    Ok(u)
}

fn befehl_umgebung(befehl: &mut Command, umgebung: &[(String, String)]) {
    // Ein zufällig systemweit gesetztes Token schaltete die Anmeldung ab.
    befehl.env_remove("ABIPLANER_DESKTOP_TOKEN");
    befehl.envs(umgebung.iter().map(|(n, w)| (n.as_str(), w.as_str())));
}

fn artisan(orte: &Orte, umgebung: &[(String, String)], aufruf: &str, protokolldatei: &str) -> Result<Command, String> {
    let laufzeit = orte.programm.join("laufzeit");
    // Unter Windows liegt ein vollständiges php.exe bei; der Scheduler ruft
    // sich darüber selbst auf. Das statische FrankenPHP bringt nur php-cli mit.
    let mut befehl = if cfg!(windows) {
        kommando(&laufzeit.join("php.exe"))
    } else {
        let mut b = kommando(&frankenphp(&laufzeit));
        b.arg("php-cli");
        b
    };
    befehl
        .args(["artisan", aufruf, "--no-interaction"])
        .current_dir(orte.programm.join("app"))
        .stdin(Stdio::null())
        .stdout(protokoll(&orte.protokolle(), protokolldatei)?)
        .stderr(protokoll(&orte.protokolle(), protokolldatei)?);
    befehl_umgebung(&mut befehl, umgebung);
    Ok(befehl)
}

/// Neues Passwort im Konsolenfenster abfragen (vergessenes Admin-Passwort).
pub fn passwort_setzen(orte: &Orte, argumente: &[String]) -> Result<(), String> {
    let umgebung = umgebung(orte, &einstellungen::lesen(&orte.daten)?)?;
    let mut befehl = Command::new(orte.programm.join("laufzeit").join("php.exe"));
    befehl.args(["artisan", "abiplaner:passwort"]).args(argumente).current_dir(orte.programm.join("app"));
    befehl_umgebung(&mut befehl, &umgebung);
    match befehl.status() {
        Ok(status) if status.success() => Ok(()),
        Ok(_) => Err("Das Passwort wurde nicht geändert.".into()),
        Err(f) => Err(format!("PHP startet nicht: {f}")),
    }
}

fn artisan_abwarten(orte: &Orte, umgebung: &[(String, String)], aufruf: &str, fehler: &str) -> Result<(), String> {
    let datei = orte.protokolle().join("start.txt");
    let vorher = fs::metadata(&datei).map(|m| m.len()).unwrap_or(0) as usize;
    let status = artisan(orte, umgebung, aufruf, "start.txt")?.status().map_err(|f| format!("PHP startet nicht: {f}"))?;
    if status.success() {
        return Ok(());
    }
    let ausgabe = fs::read(&datei).unwrap_or_default();
    let letzte = String::from_utf8_lossy(ausgabe.get(vorher..).unwrap_or_default())
        .lines()
        .map(str::trim)
        .filter(|z| !z.is_empty())
        .next_back()
        .unwrap_or("siehe start.txt")
        .to_string();
    Err(format!("{fehler}: {letzte}"))
}

fn webserver_starten(orte: &Orte, umgebung: &[(String, String)]) -> Result<Child, String> {
    let mut befehl = Command::new(frankenphp(&orte.programm.join("laufzeit")));
    #[cfg(windows)]
    {
        // Eigene Prozessgruppe in der (unsichtbaren) Konsole des Dienstes: nur
        // so lässt sich FrankenPHP später geordnet beenden (Strg+Untbr).
        use std::os::windows::process::CommandExt;
        befehl.creation_flags(windows_sys::Win32::System::Threading::CREATE_NEW_PROCESS_GROUP);
    }
    befehl
        .arg("run")
        .arg("--config")
        .arg(orte.programm.join("Caddyfile"))
        .current_dir(orte.programm.join("app"))
        .stdin(Stdio::null())
        .stdout(protokoll(&orte.protokolle(), "webserver.txt")?)
        .stderr(protokoll(&orte.protokolle(), "webserver.txt")?);
    befehl_umgebung(&mut befehl, umgebung);
    befehl.spawn().map_err(|f| format!("Webserver nicht gestartet: {f}"))
}

/// Erst geordnet, nach `STOPP_FRIST` hart.
fn webserver_beenden(kind: &mut Child) {
    #[cfg(windows)]
    unsafe {
        use windows_sys::Win32::System::Console::{GenerateConsoleCtrlEvent, CTRL_BREAK_EVENT};
        GenerateConsoleCtrlEvent(CTRL_BREAK_EVENT, kind.id());
    }
    #[cfg(not(windows))]
    let _ = Command::new("kill").arg(kind.id().to_string()).status();

    let beginn = Instant::now();
    while beginn.elapsed() < STOPP_FRIST {
        if !matches!(kind.try_wait(), Ok(None)) {
            return;
        }
        std::thread::sleep(Duration::from_millis(100));
    }
    let _ = kind.kill();
    let _ = kind.wait();
}

fn protokolle_kuerzen(ordner: &Path) {
    for eintrag in fs::read_dir(ordner).into_iter().flatten().flatten() {
        let datei = eintrag.path();
        let gross = eintrag.metadata().is_ok_and(|m| m.len() > PROTOKOLL_GRENZE);
        if gross && datei.extension().is_some_and(|e| e == "txt") {
            let _ = fs::rename(&datei, datei.with_extension("alt"));
        }
    }
}

/// Nimmt auf diesem Port jemand Verbindungen an?
pub fn antwortet(port: u16) -> bool {
    let adresse: SocketAddr = ([127, 0, 0, 1], port).into();
    TcpStream::connect_timeout(&adresse, Duration::from_millis(500)).is_ok()
}

/// Lässt sich der Port öffnen? Sonst der Grund.
pub fn port_frei(port: u16) -> Result<(), String> {
    if antwortet(port) {
        return Err(format!("Port {port} ist schon von einem anderen Programm belegt (unter Windows Server oft IIS)."));
    }
    // Nur belegen, nicht lauschen: Sobald ein Programm lauscht, fragt die
    // Windows-Firewall, ob sie es zulassen soll.
    let adresse = SocketAddr::from(([0, 0, 0, 0], port));
    socket2::Socket::new(socket2::Domain::IPV4, socket2::Type::STREAM, None)
        .and_then(|s| s.bind(&adresse.into()))
        .map_err(|f| format!("Port {port} lässt sich nicht öffnen: {f}"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn zeitstempel_hat_die_uebliche_form() {
        let z = zeitstempel();
        assert_eq!(z.len(), 20);
        assert!(z.starts_with("20") && z.ends_with('Z'), "{z}");
    }

    #[test]
    fn belegter_port_wird_erkannt() {
        let lauscher = std::net::TcpListener::bind("0.0.0.0:0").unwrap();
        let port = lauscher.local_addr().unwrap().port();
        assert!(port_frei(port).is_err());
        drop(lauscher);
        assert!(port_frei(port).is_ok());
    }

    #[test]
    fn umgebung_enthaelt_nie_das_desktop_token() {
        let daten = std::env::temp_dir().join(format!("abiplaner-server-test-{}", std::process::id()));
        fs::create_dir_all(&daten).unwrap();
        let orte = Orte { programm: PathBuf::from("/p"), daten: daten.clone() };
        let werte = einstellungen::aus_text("ABIPLANER_NAMEN=server01\nABIPLANER_HTTPS=intern\nABIPLANER_LAUSCHEN_HTTPS=443\nABIPLANER_DESKTOP_TOKEN=x");
        let u = umgebung(&orte, &werte).unwrap();
        fs::remove_dir_all(&daten).unwrap();
        assert!(!u.iter().any(|(n, _)| n == "ABIPLANER_DESKTOP_TOKEN"));
        let wert = |name: &str| u.iter().filter(|(n, _)| n == name).map(|(_, w)| w.as_str()).collect::<Vec<_>>();
        assert_eq!(wert("APP_URL"), ["https://server01"]);
        assert_eq!(wert("ABIPLANER_PROXYS"), ["keine"]);
    }
}
