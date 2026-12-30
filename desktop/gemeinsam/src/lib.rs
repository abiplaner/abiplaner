//! Umgang mit der mitgelieferten PHP-Laufzeit, gemeinsam für die Desktop-App
//! (desktop/src-tauri) und den Windows-Server (desktop/server).

use std::fs::{self, OpenOptions};
use std::path::{Path, PathBuf};
use std::process::Command;

use base64::Engine;

/// Das FrankenPHP im Laufzeit-Ordner (Webserver und PHP).
pub fn frankenphp(laufzeit: &Path) -> PathBuf {
    laufzeit.join(if cfg!(target_os = "windows") { "frankenphp.exe" } else { "frankenphp" })
}

/// Legt im Datenordner an, was Laravel und Caddy erwarten.
pub fn ordner_anlegen(daten: &Path) -> Result<(), String> {
    for unter in ["storage/app", "storage/logs", "storage/framework/cache", "storage/framework/sessions", "storage/framework/views", "caddy"] {
        fs::create_dir_all(daten.join(unter)).map_err(|f| format!("Datenordner: {f}"))?;
    }
    Ok(())
}

/// Ordner für den OPcache-Dateicache (siehe desktop/laufzeit/php.ini), je
/// Programmversion getrennt, damit nach Updates kein Ballast liegen bleibt:
/// Ordner früherer Versionen werden entfernt. In Entwicklungs-Builds aus.
pub fn opcache_ordner(version: &str, daten: &Path) -> String {
    if cfg!(debug_assertions) {
        return String::new();
    }
    let basis = daten.join("opcache");
    if let Ok(eintraege) = fs::read_dir(&basis) {
        for eintrag in eintraege.flatten() {
            if eintrag.file_name().to_string_lossy() != version {
                let _ = fs::remove_dir_all(eintrag.path());
            }
        }
    }
    let ordner = basis.join(version);
    match fs::create_dir_all(&ordner) {
        Ok(()) => ordner.to_string_lossy().to_string(),
        Err(_) => String::new(), // ohne Cache geht es auch, nur langsamer
    }
}

pub fn zufall_bytes<const N: usize>() -> Result<[u8; N], String> {
    let mut puffer = [0u8; N];
    getrandom::fill(&mut puffer).map_err(|f| format!("Zufallszahlen: {f}"))?;
    Ok(puffer)
}

/// Windows liefert Programmpfade teils als `\\?\C:\…`. PHP, Caddy und
/// Laravel kommen mit diesem Präfix nicht zurecht.
pub fn ohne_unc(pfad: PathBuf) -> PathBuf {
    let gekuerzt = pfad
        .to_string_lossy()
        .strip_prefix(r"\\?\")
        .filter(|rest| !rest.starts_with("UNC\\"))
        .map(PathBuf::from);
    gekuerzt.unwrap_or(pfad)
}

/// APP_KEY einmal erzeugen und im Datenordner aufheben — ein neuer Schlüssel
/// machte alle 2FA-Einrichtungen und Sitzungen unbrauchbar.
pub fn app_schluessel(daten: &Path) -> Result<String, String> {
    let datei = daten.join("app-key");
    if let Ok(vorhanden) = fs::read_to_string(&datei) {
        let vorhanden = vorhanden.trim().to_string();
        if vorhanden.starts_with("base64:") {
            return Ok(vorhanden);
        }
    }
    let neu = format!(
        "base64:{}",
        base64::engine::general_purpose::STANDARD.encode(zufall_bytes::<32>()?)
    );
    fs::write(&datei, &neu).map_err(|f| format!("Schlüssel: {f}"))?;
    Ok(neu)
}

pub fn protokoll(ordner: &Path, name: &str) -> Result<fs::File, String> {
    OpenOptions::new()
        .create(true)
        .append(true)
        .open(ordner.join(name))
        .map_err(|f| format!("Protokoll {name}: {f}"))
}

/// Programmaufruf ohne aufblitzendes Konsolenfenster.
pub fn kommando(programm: &Path) -> Command {
    #[allow(unused_mut)]
    let mut befehl = Command::new(programm);
    #[cfg(target_os = "windows")]
    {
        use std::os::windows::process::CommandExt;
        const CREATE_NO_WINDOW: u32 = 0x0800_0000;
        befehl.creation_flags(CREATE_NO_WINDOW);
    }
    befehl
}
