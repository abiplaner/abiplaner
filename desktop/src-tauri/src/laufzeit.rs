//! Start und Stopp der eingebauten Laravel-Instanz.

use std::fs;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{SocketAddr, TcpListener, TcpStream};
use std::path::{Path, PathBuf};
use std::process::{Child, Stdio};
#[cfg(not(target_os = "windows"))]
use std::process::Command;
use std::sync::Mutex;
use std::time::{Duration, Instant};

use abiplaner_gemeinsam::{
    app_schluessel, frankenphp, kommando, ohne_unc, opcache_ordner, ordner_anlegen, protokoll, zufall_bytes,
};
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Emitter, Manager, Url};

#[derive(Default)]
pub struct Zustand {
    server: Mutex<Option<Child>>,
    /// Wird für die ganze Dauer eines Starts (Vorbereitung + Webserver)
    /// gehalten, damit eine Aktualisierung nicht mitten in eine Migration fällt.
    start: Mutex<()>,
    /// Gesetzt, sobald eine Aktualisierung läuft: danach kein neuer Start mehr.
    aktualisierung: std::sync::atomic::AtomicBool,
}

/// einstellungen.json im Datenordner. Bis Version 1.0.4 konnte die App auch
/// einen Schulserver anzeigen ("server" samt Adresse); der läuft jetzt im
/// Browser. Gelesen wird die Datei nur noch, um solche Rechner zu erkennen.
#[derive(Serialize, Deserialize, Default, Clone)]
struct Einstellungen {
    /// "einzelplatz" | "server" (bis 1.0.4) | None
    modus: Option<String>,
    server_url: Option<String>,
}

impl Einstellungen {
    /// Die eingetragene Adresse, wenn dieser Rechner mit einem Schulserver
    /// verbunden war. Nur http(s): Sie geht an den Browser des Systems.
    fn schulserver(&self) -> Option<Url> {
        if self.modus.as_deref() != Some("server") {
            return None;
        }
        let url = Url::parse(self.server_url.as_deref()?.trim()).ok()?;
        matches!(url.scheme(), "http" | "https").then_some(url)
    }
}

/// Datenordner — bewusst NICHT der App-Datenordner von Tauri (benannt nach
/// dem identifier): Den bietet die Windows-Deinstallation zum Löschen an.
/// Ein falscher Haken dort wäre ein Totalverlust.
pub fn datenordner() -> PathBuf {
    if let Ok(eigener) = std::env::var("ABIPLANER_DATEN") {
        return PathBuf::from(eigener);
    }
    #[cfg(target_os = "windows")]
    let basis = dirs::data_local_dir();
    #[cfg(not(target_os = "windows"))]
    let basis = dirs::data_dir();
    basis
        .unwrap_or_else(|| PathBuf::from("."))
        .join(if cfg!(target_os = "linux") { "abiplaner-daten" } else { "Abiplaner-Daten" })
}

fn einstellungen_datei() -> PathBuf {
    datenordner().join("einstellungen.json")
}

fn lies_einstellungen() -> Einstellungen {
    fs::read_to_string(einstellungen_datei())
        .ok()
        .and_then(|text| serde_json::from_str(&text).ok())
        .unwrap_or_default()
}

fn schreib_einstellungen(e: &Einstellungen) -> Result<(), String> {
    fs::create_dir_all(datenordner()).map_err(|f| format!("Datenordner: {f}"))?;
    let text = serde_json::to_string_pretty(e).map_err(|f| f.to_string())?;
    fs::write(einstellungen_datei(), text).map_err(|f| format!("Einstellungen: {f}"))
}

/// Adresse des früher eingetragenen Schulservers, sonst null. Die Startseite
/// fragt dann nach, statt stillschweigend mit einer leeren Schule zu beginnen.
#[tauri::command]
pub fn frueherer_schulserver() -> Option<String> {
    lies_einstellungen().schulserver().map(String::from)
}

/// Öffnet den früher eingetragenen Schulserver im Browser des Systems.
#[tauri::command]
pub fn schulserver_im_browser() {
    if let Some(url) = lies_einstellungen().schulserver() {
        crate::neues_fenster::im_browser(&url);
    }
}

/// Startet Abiplaner auf diesem Rechner und liefert die Adresse, die das
/// Fenster öffnen soll.
#[tauri::command]
pub async fn starten(app: AppHandle) -> Result<String, String> {
    schreib_einstellungen(&Einstellungen { modus: Some("einzelplatz".into()), server_url: None })?;
    tauri::async_runtime::spawn_blocking(move || einzelplatz_starten(&app))
        .await
        .map_err(|f| f.to_string())?
}

/// Vor einer Aktualisierung: einen laufenden Start abwarten, dann den
/// Webserver beenden. Die Sperre bleibt nicht bestehen – nach der Installation
/// startet die App ohnehin neu.
pub fn anhalten_fuer_aktualisierung(app: &AppHandle) {
    if let Some(zustand) = app.try_state::<Zustand>() {
        let _warten = zustand.start.lock();
        zustand.aktualisierung.store(true, std::sync::atomic::Ordering::SeqCst);
        beenden(app);
    }
}

pub fn beenden(app: &AppHandle) {
    if let Some(zustand) = app.try_state::<Zustand>() {
        if let Ok(mut server) = zustand.server.lock() {
            if let Some(mut kind) = server.take() {
                let _ = kind.kill();
                let _ = kind.wait();
                // Nur die eigene Nummer austragen – sonst ginge beim Start
                // (der zuerst beenden() ruft) die Spur eines verwaisten Servers verloren.
                let _ = fs::remove_file(pid_datei());
            }
        }
    }
}

/// Merkt sich die Prozessnummer des laufenden Webservers. Stürzt die App ab
/// oder wird sie hart beendet (Task-Manager, Aktivitätsanzeige), läuft ihr
/// FrankenPHP sonst verwaist weiter – beim nächsten Start räumt
/// `verwaisten_server_beenden` ihn weg.
fn pid_datei() -> PathBuf {
    datenordner().join("webserver.pid")
}

fn verwaisten_server_beenden(laufzeit: &Path) {
    let Some(pid) = fs::read_to_string(pid_datei()).ok().and_then(|t| t.trim().parse::<u32>().ok()) else {
        return;
    };
    // Nur beenden, wenn hinter der Nummer wirklich unser FrankenPHP steckt –
    // nach einem Neustart des Rechners kann sie längst ein anderes Programm haben.
    if ist_unsere_laufzeit(pid, laufzeit) {
        #[cfg(target_os = "windows")]
        let _ = kommando(Path::new("taskkill")).args(["/PID", &pid.to_string(), "/T", "/F"]).status();
        #[cfg(not(target_os = "windows"))]
        let _ = Command::new("kill").arg(pid.to_string()).status();
        // Kurz warten, bis Port und Datenbank frei sind.
        for _ in 0..20 {
            if !ist_unsere_laufzeit(pid, laufzeit) {
                break;
            }
            std::thread::sleep(Duration::from_millis(100));
        }
    }
    let _ = fs::remove_file(pid_datei());
}

#[cfg(not(target_os = "windows"))]
fn ist_unsere_laufzeit(pid: u32, laufzeit: &Path) -> bool {
    Command::new("ps")
        .args(["-p", &pid.to_string(), "-o", "command="])
        .output()
        .map(|a| String::from_utf8_lossy(&a.stdout).contains(&*laufzeit.join("frankenphp").to_string_lossy()))
        .unwrap_or(false)
}

#[cfg(target_os = "windows")]
fn ist_unsere_laufzeit(pid: u32, _laufzeit: &Path) -> bool {
    // tasklist liefert keinen Pfad; der Name frankenphp.exe genügt hier.
    kommando(Path::new("tasklist"))
        .args(["/FI", &format!("PID eq {pid}"), "/FO", "CSV", "/NH"])
        .output()
        .map(|a| String::from_utf8_lossy(&a.stdout).to_ascii_lowercase().contains("\"frankenphp.exe\""))
        .unwrap_or(false)
}

fn freier_port() -> Result<u16, String> {
    let lauscher = TcpListener::bind("127.0.0.1:0").map_err(|f| format!("Kein freier Port: {f}"))?;
    let port = lauscher.local_addr().map_err(|f| f.to_string())?.port();
    Ok(port)
}

fn einzelplatz_starten(app: &AppHandle) -> Result<String, String> {
    let zustand = app.try_state::<Zustand>().ok_or("Zustand fehlt")?;
    let _start = zustand.start.lock().map_err(|_| "Zustand gesperrt".to_string())?;
    if zustand.aktualisierung.load(std::sync::atomic::Ordering::SeqCst) {
        return Err("Abiplaner wird gerade aktualisiert und startet gleich neu.".into());
    }

    // Läuft schon (z. B. Seite neu geladen)? Dann nicht zweimal starten.
    beenden(app);

    let ressourcen = ohne_unc(app.path().resource_dir().map_err(|f| format!("Programmordner: {f}"))?);
    let anwendung = ressourcen.join("app");
    let laufzeit = ressourcen.join("laufzeit");
    let php = frankenphp(&laufzeit);
    if !php.exists() {
        return Err(format!("PHP-Laufzeit fehlt: {}", php.display()));
    }

    verwaisten_server_beenden(&laufzeit);

    let daten = datenordner();
    ordner_anlegen(&daten)?;

    let port = freier_port()?;
    let token: String = zufall_bytes::<24>()?.iter().map(|b| format!("{b:02x}")).collect();
    let schluessel = app_schluessel(&daten)?;
    let pfad = |p: &Path| p.to_string_lossy().to_string();

    let umgebung: Vec<(&str, String)> = vec![
        ("APP_ENV", "production".into()),
        ("APP_DEBUG", "false".into()),
        ("APP_KEY", schluessel),
        ("APP_URL", format!("http://127.0.0.1:{port}")),
        ("ABIPLANER_APP", pfad(&anwendung)),
        ("ABIPLANER_PORT", port.to_string()),
        ("ABIPLANER_DATENBANK", pfad(&daten.join("abiplaner.sqlite"))),
        ("ABIPLANER_DESKTOP_TOKEN", token.clone()),
        ("LARAVEL_STORAGE_PATH", pfad(&daten.join("storage"))),
        ("LOG_CHANNEL", "daily".into()),
        ("LOG_LEVEL", "warning".into()),
        ("SESSION_DRIVER", "database".into()),
        ("CACHE_STORE", "file".into()),
        ("QUEUE_CONNECTION", "sync".into()),
        ("MAIL_MAILER", "log".into()),
        ("XDG_CONFIG_HOME", pfad(&daten.join("caddy"))),
        ("XDG_DATA_HOME", pfad(&daten.join("caddy"))),
        ("PHPRC", pfad(&laufzeit)),
        ("ABIPLANER_OPCACHE", opcache_ordner(&app.package_info().version.to_string(), &daten)),
    ];

    // 1. Datenbank vorbereiten (sichert vor Updates, migriert, Stammdaten).
    //    Die Ausgabe geht ins Protokoll; Zeilen „[schritt] …“ (Vorbereiten.php)
    //    erscheinen zusätzlich im Startfenster.
    melde(app, "PHP-Laufzeit wird geladen");
    let mut vorbereitung = kommando(&php)
        .arg("php-cli")
        .arg("artisan")
        .arg("abiplaner:vorbereiten")
        .arg("--no-interaction")
        .current_dir(&anwendung)
        .envs(umgebung.iter().map(|(k, v)| (*k, v.as_str())))
        .stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(protokoll(&daten, "start-protokoll.txt")?)
        .spawn()
        .map_err(|f| format!("Vorbereitung nicht gestartet: {f}"))?;
    if let Some(ausgabe) = vorbereitung.stdout.take() {
        let mut log = protokoll(&daten, "start-protokoll.txt")?;
        for zeile in BufReader::new(ausgabe).lines().map_while(Result::ok) {
            let _ = writeln!(log, "{zeile}");
            if let Some(text) = zeile.strip_prefix("[schritt] ") {
                melde(app, text);
            }
        }
    }
    let status = vorbereitung
        .wait()
        .map_err(|f| format!("Vorbereitung: {f}"))?;
    if !status.success() {
        return Err(format!(
            "Die Datenbank konnte nicht vorbereitet werden. Einzelheiten: {}",
            daten.join("start-protokoll.txt").display()
        ));
    }

    // 2. Webserver nur auf 127.0.0.1 starten.
    melde(app, "Webserver wird gestartet");
    let kind = kommando(&php)
        .arg("run")
        .arg("--config")
        .arg(laufzeit.join("Caddyfile"))
        .current_dir(&anwendung)
        .envs(umgebung.iter().map(|(k, v)| (*k, v.as_str())))
        .stdin(Stdio::null())
        .stdout(protokoll(&daten, "webserver-protokoll.txt")?)
        .stderr(protokoll(&daten, "webserver-protokoll.txt")?)
        .spawn()
        .map_err(|f| format!("Webserver nicht gestartet: {f}"))?;
    let _ = fs::write(pid_datei(), kind.id().to_string());

    if let Some(zustand) = app.try_state::<Zustand>() {
        *zustand.server.lock().map_err(|_| "Zustand gesperrt".to_string())? = Some(kind);
    }

    // 3. Warten, bis er antwortet.
    let adresse: SocketAddr = ([127, 0, 0, 1], port).into();
    let beginn = Instant::now();
    while TcpStream::connect_timeout(&adresse, Duration::from_millis(200)).is_err() {
        if beginn.elapsed() > Duration::from_secs(30) {
            beenden(app);
            return Err(format!(
                "Der Webserver antwortet nicht. Einzelheiten: {}",
                daten.join("webserver-protokoll.txt").display()
            ));
        }
        std::thread::sleep(Duration::from_millis(150));
    }

    // 4. Die erste Seite einmal abrufen, solange noch die Startanzeige steht:
    //    Der erste Aufruf übersetzt PHP-Dateien und Vorlagen und dauert —
    //    sonst stünde das Fenster in dieser Zeit scheinbar still.
    melde(app, "Oberfläche wird vorbereitet");
    if let Some(cookie) = abrufen(adresse, &format!("/desktop/start?token={token}"), None) {
        let _ = abrufen(adresse, "/login", Some(&cookie));
    }

    melde(app, "Abiplaner wird geöffnet");
    Ok(format!("http://127.0.0.1:{port}/desktop/start?token={token}"))
}

/// Schritt des Starts an die Startseite melden (src/start.js).
fn melde(app: &AppHandle, text: &str) {
    let _ = app.emit("start", text.to_string());
}

/// Einfacher HTTP-GET an den eigenen Webserver (Vorwärmen). Liefert das
/// Desktop-Cookie aus der Antwort, falls eines gesetzt wurde. Fehler sind
/// egal — dann lädt eben das Fenster die Seite zum ersten Mal.
fn abrufen(adresse: SocketAddr, pfad: &str, cookie: Option<&str>) -> Option<String> {
    let mut verbindung = TcpStream::connect_timeout(&adresse, Duration::from_secs(2)).ok()?;
    let _ = verbindung.set_read_timeout(Some(Duration::from_secs(90)));
    let kopf_cookie = cookie.map(|c| format!("Cookie: {c}\r\n")).unwrap_or_default();
    let anfrage = format!(
        "GET {pfad} HTTP/1.1\r\nHost: 127.0.0.1:{}\r\n{kopf_cookie}Connection: close\r\n\r\n",
        adresse.port()
    );
    verbindung.write_all(anfrage.as_bytes()).ok()?;
    let mut antwort = Vec::new();
    let _ = verbindung.read_to_end(&mut antwort);
    let text = String::from_utf8_lossy(&antwort);
    text.lines()
        .take_while(|z| !z.is_empty())
        .filter_map(|z| {
            let (name, wert) = z.split_once(':')?;
            name.eq_ignore_ascii_case("set-cookie").then(|| wert.trim().to_string())
        })
        .find(|c| c.starts_with("abiplaner_desktop="))
        .and_then(|c| c.split(';').next().map(str::to_string))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn aus(text: &str) -> Option<String> {
        serde_json::from_str::<Einstellungen>(text).unwrap().schulserver().map(String::from)
    }

    #[test]
    fn nur_ein_eingetragener_schulserver_wird_erkannt() {
        assert_eq!(
            aus(r#"{"modus":"server","server_url":"http://abiplaner.schule:8080"}"#).as_deref(),
            Some("http://abiplaner.schule:8080/")
        );
        assert_eq!(aus(r#"{"modus":"einzelplatz","server_url":null}"#), None);
        assert_eq!(aus(r#"{"modus":"einzelplatz","server_url":"http://alt"}"#), None);
        assert_eq!(aus("{}"), None);
    }

    #[test]
    fn nur_webadressen_gehen_an_den_browser() {
        assert_eq!(aus(r#"{"modus":"server","server_url":"file:///etc/passwd"}"#), None);
        assert_eq!(aus(r#"{"modus":"server","server_url":"unsinn"}"#), None);
        assert_eq!(aus(r#"{"modus":"server","server_url":null}"#), None);
    }
}
