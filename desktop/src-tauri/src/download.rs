//! Rückmeldung nach einem Download.
//!
//! Das Fenster hat keine Download-Leiste wie ein Browser: Ohne Meldung sieht
//! es aus, als wäre nach dem Klick auf „Vorlage“ nichts passiert. Dass ein
//! Download beginnt, zeigt die Seite selbst (resources/js/actions.js); hier
//! folgt das Ende, mit Speicherort und „Ordner öffnen“.
//!
//! Den Ordner und eine Nummer bei gleichem Namen vergibt der WebView.

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::process::Command;
use std::sync::Mutex;

use tauri::webview::DownloadEvent;
use tauri::{AppHandle, Manager, Webview};
use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};

/// Laufende Downloads: Adresse → Ziel. macOS nennt am Ende keinen Pfad.
#[derive(Default)]
pub struct Laufend(Mutex<HashMap<String, PathBuf>>);

/// Für `WebviewWindowBuilder::on_download`; `true` lässt den Download zu.
pub fn ereignis(webview: Webview, ereignis: DownloadEvent<'_>) -> bool {
    let app = webview.app_handle();
    let laufend = app.state::<Laufend>();

    match ereignis {
        DownloadEvent::Requested { url, destination } => {
            if let Ok(mut ziele) = laufend.0.lock() {
                ziele.insert(url.to_string(), destination.clone());
            }
        }
        DownloadEvent::Finished { url, path, success } => {
            let gemerkt = laufend.0.lock().ok().and_then(|mut ziele| ziele.remove(url.as_str()));
            melden(app, path.or(gemerkt), success);
        }
        _ => {}
    }
    true
}

/// Eigener Thread: Der Dialog wartet auf eine Antwort, das Fenster darf
/// solange nicht stehen.
fn melden(app: &AppHandle, ziel: Option<PathBuf>, erfolg: bool) {
    let app = app.clone();
    std::thread::spawn(move || {
        if !erfolg {
            app.dialog()
                .message("Die Datei konnte nicht heruntergeladen werden.")
                .title("Download fehlgeschlagen")
                .kind(MessageDialogKind::Error)
                .blocking_show();
            return;
        }

        let Some(ordner) = ziel.as_deref().and_then(Path::parent) else { return };
        let name = ziel
            .as_deref()
            .and_then(Path::file_name)
            .map(|n| n.to_string_lossy().to_string())
            .unwrap_or_default();

        let oeffnen = app
            .dialog()
            .message(format!("„{name}“ ist gespeichert in:\n{}", ordner.display()))
            .title("Download abgeschlossen")
            .kind(MessageDialogKind::Info)
            .buttons(MessageDialogButtons::OkCancelCustom("Ordner öffnen".into(), "OK".into()))
            .blocking_show();
        if oeffnen {
            ordner_oeffnen(ordner);
        }
    });
}

fn ordner_oeffnen(ordner: &Path) {
    let programm = if cfg!(target_os = "windows") {
        "explorer.exe"
    } else if cfg!(target_os = "macos") {
        "open"
    } else {
        "xdg-open"
    };
    if let Err(fehler) = Command::new(programm).arg(ordner).spawn() {
        eprintln!("Ordner öffnen: {fehler}");
    }
}
