//! Links und `window.open` mit Ziel „neues Fenster“.
//!
//! Ohne eigene Behandlung verwirft der WebView sie stillschweigend: Der Klick
//! auf „Prüfungsplan (PDF)“ tat in der App nichts.
//!
//! - Exporte (PDF, Excel) lädt das Hauptfenster. Die Antwort ist ein Download,
//!   die Seite bleibt also stehen, und download.rs meldet das Ende.
//! - Andere Seiten der Anwendung (etwa die Hilfe) bekommen ein eigenes Fenster.
//! - Fremde Adressen öffnet der Browser des Systems.

use std::process::Command;
use std::sync::atomic::{AtomicUsize, Ordering};

use tauri::webview::NewWindowResponse;
use tauri::{AppHandle, Manager, Url, WebviewUrl, WebviewWindowBuilder};

use crate::download;

static NUMMER: AtomicUsize = AtomicUsize::new(1);

#[derive(Debug, PartialEq)]
enum Ziel {
    Hauptfenster,
    EigenesFenster,
    Browser,
    Keines,
}

fn ziel(url: &Url, seite: &Url) -> Ziel {
    if !matches!(url.scheme(), "http" | "https") {
        return Ziel::Keines;
    }
    if url.origin() != seite.origin() {
        return Ziel::Browser;
    }
    let pfad = url.path();
    if pfad.contains("pdf") || pfad.contains("export") {
        Ziel::Hauptfenster
    } else {
        Ziel::EigenesFenster
    }
}

/// Für `WebviewWindowBuilder::on_new_window`. Lehnt das Fenster des WebViews
/// immer ab und öffnet die Adresse selbst, in einem eigenen Thread: Fenster aus
/// einem Ereignis heraus zu erzeugen, kann unter Windows hängen bleiben.
pub fn anfrage(app: &AppHandle, url: Url) -> NewWindowResponse<tauri::Wry> {
    let app = app.clone();
    std::thread::spawn(move || {
        if let Err(fehler) = oeffnen(&app, url) {
            eprintln!("Neues Fenster: {fehler}");
        }
    });
    NewWindowResponse::Deny
}

fn oeffnen(app: &AppHandle, url: Url) -> tauri::Result<()> {
    let Some(haupt) = app.get_webview_window("main") else { return Ok(()) };
    match ziel(&url, &haupt.url()?) {
        Ziel::Hauptfenster => haupt.navigate(url)?,
        Ziel::EigenesFenster => {
            let label = format!("neben-{}", NUMMER.fetch_add(1, Ordering::Relaxed));
            WebviewWindowBuilder::new(app, label, WebviewUrl::External(url))
                .title("Abiplaner")
                .inner_size(1100.0, 800.0)
                .on_download(download::ereignis)
                .build()?;
        }
        Ziel::Browser => im_browser(&url),
        Ziel::Keines => {}
    }
    Ok(())
}

pub fn im_browser(url: &Url) {
    let programm = if cfg!(target_os = "windows") {
        "explorer.exe"
    } else if cfg!(target_os = "macos") {
        "open"
    } else {
        "xdg-open"
    };
    if let Err(fehler) = Command::new(programm).arg(url.as_str()).spawn() {
        eprintln!("Browser öffnen: {fehler}");
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn fuer(url: &str) -> Ziel {
        ziel(&Url::parse(url).unwrap(), &Url::parse("http://127.0.0.1:8123/planning").unwrap())
    }

    #[test]
    fn exporte_laedt_das_hauptfenster() {
        assert_eq!(fuer("http://127.0.0.1:8123/planning/1/export-colloquium-pdf?day_ids[]=2027-05-31"), Ziel::Hauptfenster);
        assert_eq!(fuer("http://127.0.0.1:8123/abiturfeier/pdf/gesamt"), Ziel::Hauptfenster);
    }

    #[test]
    fn seiten_bekommen_ein_eigenes_fenster() {
        assert_eq!(fuer("http://127.0.0.1:8123/hilfe/kurse"), Ziel::EigenesFenster);
    }

    #[test]
    fn fremdes_geht_an_den_browser_oder_nirgendwohin() {
        assert_eq!(fuer("https://example.org/plan.pdf"), Ziel::Browser);
        assert_eq!(fuer("http://127.0.0.1:9999/export"), Ziel::Browser);
        assert_eq!(fuer("file:///etc/passwd"), Ziel::Keines);
    }
}
