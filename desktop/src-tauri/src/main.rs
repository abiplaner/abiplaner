// Abiplaner Desktop — Tauri-Hülle um die Laravel-Anwendung.
//
// Ablauf: Die eingebaute Startseite (src/index.html) ruft `starten` auf. Die
// App startet dann die mitgelieferte PHP-Laufzeit (FrankenPHP) auf 127.0.0.1
// und beendet sie beim Schließen. Der Schulserver (Docker) läuft im Browser;
// wer bis 1.0.4 hier einen eingetragen hatte, bekommt einen Hinweis.
// Parallel sucht sie nach einer neuen Programmversion (aktualisierung.rs).
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

mod aktualisierung;
mod download;
mod laufzeit;
mod neues_fenster;

use tauri::Manager;

fn main() {
    let app = tauri::Builder::default()
        // Muss das erste Plugin sein: Ein zweiter Start (Doppelklick, Dock,
        // Startmenü) startet keinen zweiten PHP-Server auf derselben Datenbank,
        // sondern holt nur das vorhandene Fenster nach vorn.
        .plugin(tauri_plugin_single_instance::init(|app, _argumente, _ordner| {
            if let Some(fenster) = app.get_webview_window("main") {
                let _ = fenster.unminimize();
                let _ = fenster.show();
                let _ = fenster.set_focus();
            }
        }))
        .plugin(tauri_plugin_dialog::init())
        .plugin(tauri_plugin_updater::Builder::new().build())
        .manage(laufzeit::Zustand::default())
        .manage(download::Laufend::default())
        .invoke_handler(tauri::generate_handler![
            laufzeit::frueherer_schulserver,
            laufzeit::schulserver_im_browser,
            laufzeit::starten,
        ])
        .setup(|app| {
            #[cfg(target_os = "macos")]
            menue_mit_aktualisierung(app)?;
            fenster_oeffnen(app)?;
            aktualisierung::beim_start(app.handle());
            Ok(())
        })
        .build(tauri::generate_context!())
        .expect("Abiplaner konnte nicht gestartet werden");

    app.run(|handle, ereignis| {
        if let tauri::RunEvent::Exit = ereignis {
            laufzeit::beenden(handle);
        }
    });
}

/// Das Hauptfenster aus tauri.conf.json. Dort steht `"create": false`, weil sich
/// Download-Rückmeldung und neue Fenster nur beim Erzeugen anmelden lassen.
/// `"dragDropEnabled": false`: Sonst fängt Tauri unter Windows jedes Ziehen und
/// Ablegen ab, und Prüfungen lassen sich nicht verschieben (Stoppsymbol).
fn fenster_oeffnen(app: &tauri::App) -> tauri::Result<()> {
    let einstellungen = app
        .config()
        .app
        .windows
        .iter()
        .find(|f| f.label == "main")
        .ok_or(tauri::Error::WindowNotFound)?;
    let griff = app.handle().clone();
    let suchgriff = app.handle().clone();
    tauri::WebviewWindowBuilder::from_config(app.handle(), einstellungen)?
        .on_download(download::ereignis)
        .on_navigation(move |url| {
            // „Nach Updates suchen“ in der Verwaltung: Die Laravel-Seiten dürfen
            // keine App-Befehle aufrufen, deshalb meldet sich der Knopf als Link.
            let suche = aktualisierung::ist_suche(url);
            if suche {
                aktualisierung::auf_wunsch(&suchgriff);
            }
            !suche
        })
        .on_new_window(move |url, _merkmale| neues_fenster::anfrage(&griff, url))
        .build()?;
    Ok(())
}

/// macOS: Standardmenü plus „Nach Updates suchen …“ im Programm-Menü.
/// (Windows und Linux haben kein Programm-Menü; dort und auf dem Mac gibt es
/// zusätzlich „Verwaltung → Nach Updates suchen“.)
#[cfg(target_os = "macos")]
fn menue_mit_aktualisierung(app: &mut tauri::App) -> tauri::Result<()> {
    use tauri::menu::{Menu, MenuItem, PredefinedMenuItem};

    let menue = Menu::default(app.handle())?;
    let eintrag = MenuItem::with_id(app, "nach-updates-suchen", "Nach Updates suchen …", true, None::<&str>)?;
    // Das erste Untermenü ist auf dem Mac das Programm-Menü („Abiplaner“).
    if let Some(programm) = menue.items()?.into_iter().next().and_then(|e| e.as_submenu().cloned()) {
        programm.insert(&eintrag, 1)?;
        programm.insert(&PredefinedMenuItem::separator(app)?, 2)?;
    }
    app.set_menu(menue)?;
    app.on_menu_event(|app, ereignis| {
        if ereignis.id().as_ref() == "nach-updates-suchen" {
            aktualisierung::auf_wunsch(app);
        }
    });
    Ok(())
}
