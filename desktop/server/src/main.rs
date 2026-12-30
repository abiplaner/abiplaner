//! Abiplaner als Schulserver unter Windows, ohne Docker.
//!
//!   dienst          startet die Windows-Diensteverwaltung
//!   vordergrund     derselbe Betrieb im Fenster (zum Ausprobieren, jedes System)
//!   pruefen …       Eingaben und Ports prüfen (Installationsprogramm)
//!   einrichten …    Dienst, Rechte, Firewall; danach starten
//!   vorgaben DATEI  bisherige Einstellungen für das Installationsprogramm
//!   status          Zustand, Adresse und Einrichtungscode
//!   passwort [E-Mail] [--admin]  vergessenes Passwort neu setzen
//!   starten | anhalten
//!   entfernen [--mit-daten]
//!
//! `pruefen` und `einrichten` schreiben mit --ergebnis=DATEI eine INI-Datei
//! (Fehler bzw. Adresse und Code).
//!
//! Das Installationsprogramm (installer.nsi) fragt nur ab und ruft dies hier auf.

#![cfg_attr(not(windows), allow(dead_code))]

mod dienst;
mod einstellungen;
#[cfg(windows)]
mod windows;

use std::sync::atomic::AtomicBool;

fn main() {
    let argumente: Vec<String> = std::env::args().skip(1).collect();
    let ergebnis = ausfuehren(&argumente);
    if let Err(fehler) = &ergebnis {
        println!("{fehler}");
        // Das Installationsprogramm liest Umlaute nur aus einer Datei richtig.
        #[cfg(windows)]
        if let Some(datei) = windows::ergebnisdatei(&argumente) {
            let _ = windows::ini_schreiben(&datei, &[("Fehler", fehler)]);
        }
    }
    #[cfg(windows)]
    if argumente.iter().any(|a| a == "--warten") {
        println!("\nZum Schließen die Eingabetaste drücken.");
        let _ = std::io::stdin().read_line(&mut String::new());
    }
    std::process::exit(i32::from(ergebnis.is_err()));
}

fn ausfuehren(argumente: &[String]) -> Result<(), String> {
    let befehl = argumente.first().map(String::as_str).unwrap_or("status");
    let rest = argumente.get(1..).unwrap_or_default();
    match befehl {
        "vordergrund" => {
            let orte = dienst::Orte::ermitteln()?;
            static STOPP: AtomicBool = AtomicBool::new(false);
            // Eingabeende oder Eingabetaste beendet geordnet.
            std::thread::spawn(|| {
                let _ = std::io::stdin().read_line(&mut String::new());
                STOPP.store(true, std::sync::atomic::Ordering::SeqCst);
            });
            dienst::betreiben(&orte, &STOPP)
        }
        #[cfg(windows)]
        _ => windows::ausfuehren(befehl, rest),
        #[cfg(not(windows))]
        _ => {
            let _ = rest;
            Err("Hier geht nur „vordergrund“; alles andere gibt es nur unter Windows.".into())
        }
    }
}
