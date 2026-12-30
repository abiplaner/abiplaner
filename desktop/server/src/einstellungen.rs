//! server.conf im Datenordner: Zeilen NAME=Wert, dieselben ABIPLANER_*-Namen
//! wie bei Docker (App\Support\ServerHttps prüft und verwendet sie).

use std::collections::BTreeMap;
use std::fs;
use std::path::Path;

pub const DATEI: &str = "server.conf";

const KOPF: &str = "\
# Einstellungen des Abiplaner-Servers. Einfacher ändern: das Installationsprogramm
# noch einmal ausführen. Nach Änderungen hier den Dienst neu starten.
";

/// Was gesetzt werden darf. Alles andere in der Datei bleibt ohne Wirkung —
/// vor allem ABIPLANER_DESKTOP_TOKEN, das die Anmeldung abschalten würde.
const ERLAUBT: [&str; 11] = [
    "ABIPLANER_HTTPS",
    "ABIPLANER_NAMEN",
    "ABIPLANER_URL",
    "ABIPLANER_LAUSCHEN_HTTP",
    "ABIPLANER_LAUSCHEN_HTTPS",
    "ABIPLANER_HTTPS_PORT",
    "ABIPLANER_ZERTIFIKAT",
    "ABIPLANER_SCHLUESSEL",
    "ABIPLANER_EMAIL",
    "ABIPLANER_PROXYS",
    INTERNET_PROXY,
];

/// Proxy der Schule für ausgehende Verbindungen (Suche nach neuen Versionen).
/// Fragt der Installer nicht ab; ein Eintrag von Hand übersteht Updates.
pub const INTERNET_PROXY: &str = "HTTPS_PROXY";

pub type Werte = BTreeMap<String, String>;

pub fn aus_text(text: &str) -> Werte {
    text.trim_start_matches('\u{feff}')
        .lines()
        .map(str::trim)
        .filter(|z| !z.starts_with('#'))
        .filter_map(|z| z.split_once('='))
        .map(|(name, wert)| (name.trim().to_string(), wert.trim().to_string()))
        .filter(|(name, wert)| ERLAUBT.contains(&name.as_str()) && !wert.is_empty())
        .collect()
}

pub fn lesen(daten: &Path) -> Result<Werte, String> {
    let datei = daten.join(DATEI);
    fs::read_to_string(&datei)
        .map(|t| aus_text(&t))
        .map_err(|f| format!("{}: {f}", datei.display()))
}

pub fn als_text(werte: &Werte) -> String {
    let mut text = KOPF.to_string();
    for (name, wert) in werte {
        text.push_str(&format!("{name}={wert}\r\n"));
    }
    text
}

/// Eingaben des Installationsprogramms.
#[derive(Debug, Default, Clone, PartialEq)]
pub struct Eingaben {
    /// intern | eigen | letsencrypt | proxy | aus
    pub art: String,
    pub namen: String,
    pub port: u16,
    pub zertifikat: String,
    pub schluessel: String,
    pub email: String,
    pub proxys: String,
}

impl Eingaben {
    /// `--name=wert` …; Unbekanntes ist ein Fehler, damit ein Tippfehler bei
    /// der stillen Installation nicht untergeht.
    pub fn aus_argumenten(argumente: &[String]) -> Result<Self, String> {
        let mut e = Eingaben { art: "intern".into(), ..Default::default() };
        let mut port = None;
        for argument in argumente {
            let (name, wert) = argument
                .strip_prefix("--")
                .and_then(|a| a.split_once('='))
                .ok_or_else(|| format!("Unbekannte Angabe: {argument}"))?;
            let wert = wert.trim().to_string();
            if wert.contains(['\r', '\n']) {
                return Err(format!("--{name}: Zeilenumbruch"));
            }
            match name {
                "https" => e.art = wert,
                "namen" => e.namen = wert,
                "port" if !wert.is_empty() => {
                    port = Some(wert.parse::<u16>().ok().filter(|p| *p > 0).ok_or("Der Port ist eine Zahl von 1 bis 65535.")?)
                }
                "port" => {}
                "zertifikat" => e.zertifikat = wert,
                "schluessel" => e.schluessel = wert,
                "email" => e.email = wert,
                "proxys" => e.proxys = wert,
                _ => return Err(format!("Unbekannte Angabe: --{name}")),
            }
        }
        e.port = port.unwrap_or(if matches!(e.art.as_str(), "aus" | "proxy") { 8080 } else { 443 });
        e.pruefen()?;
        Ok(e)
    }

    fn ersten_namen(&self) -> Option<&str> {
        self.namen.split([' ', ',', ';']).find(|n| !n.is_empty())
    }

    fn pruefen(&self) -> Result<(), String> {
        if !["intern", "eigen", "letsencrypt", "proxy", "aus"].contains(&self.art.as_str()) {
            return Err(format!("Diese HTTPS-Art gibt es nicht: {}", self.art));
        }
        if self.ersten_namen().is_none() {
            return Err("Bitte den Rechnernamen angeben, unter dem der Server erreichbar ist.".into());
        }
        for name in self.namen.split([' ', ',', ';']).filter(|n| !n.is_empty()) {
            if !name.chars().all(|z| z.is_ascii_alphanumeric() || z == '-' || z == '.') {
                return Err(format!("„{name}“ ist kein gültiger Rechnername (erlaubt: Buchstaben ohne Umlaute, Ziffern, - und .)."));
            }
        }
        if self.art == "eigen" && (self.zertifikat.is_empty() || self.schluessel.is_empty()) {
            return Err("Bitte Zertifikats- und Schlüsseldatei angeben.".into());
        }
        if self.art == "proxy" && self.proxys.is_empty() {
            return Err("Bitte die IP-Adresse des Proxys angeben.".into());
        }
        Ok(())
    }

    /// `http_frei`: Port 80 lässt sich für die Weiterleitung auf HTTPS nutzen.
    pub fn werte(&self, http_frei: bool) -> Werte {
        let name = self.ersten_namen().unwrap_or_default().to_ascii_lowercase();
        let mut w = Werte::new();
        let mut setze = |n: &str, v: String| {
            if !v.is_empty() {
                w.insert(n.to_string(), v);
            }
        };
        setze("ABIPLANER_NAMEN", self.namen.clone());
        match self.art.as_str() {
            "aus" | "proxy" => {
                setze("ABIPLANER_HTTPS", "aus".into());
                setze("ABIPLANER_LAUSCHEN_HTTP", self.port.to_string());
                if self.art == "proxy" {
                    setze("ABIPLANER_URL", format!("https://{name}"));
                    setze("ABIPLANER_PROXYS", self.proxys.clone());
                } else {
                    let port = if self.port == 80 { String::new() } else { format!(":{}", self.port) };
                    setze("ABIPLANER_URL", format!("http://{name}{port}"));
                }
            }
            art => {
                setze("ABIPLANER_HTTPS", art.to_string());
                setze("ABIPLANER_LAUSCHEN_HTTPS", self.port.to_string());
                setze("ABIPLANER_HTTPS_PORT", self.port.to_string());
                if self.port == 443 && http_frei {
                    setze("ABIPLANER_LAUSCHEN_HTTP", "80".into());
                }
                if art == "eigen" {
                    setze("ABIPLANER_ZERTIFIKAT", self.zertifikat.clone());
                    setze("ABIPLANER_SCHLUESSEL", self.schluessel.clone());
                }
                if art == "letsencrypt" {
                    setze("ABIPLANER_EMAIL", self.email.clone());
                }
            }
        }
        w
    }
}

/// Die Art, wie sie im Installationsprogramm heißt.
pub fn art(werte: &Werte) -> &str {
    match werte.get("ABIPLANER_HTTPS").map(String::as_str) {
        Some("aus") | None if werte.contains_key("ABIPLANER_PROXYS") => "proxy",
        Some(art) => art,
        None => "aus",
    }
}

/// Der Port, unter dem die Seite erreichbar ist (nicht der der Weiterleitung).
pub fn hauptport(werte: &Werte) -> u16 {
    let zahl = |name: &str| werte.get(name).and_then(|w| w.parse().ok());
    if matches!(art(werte), "aus" | "proxy") {
        zahl("ABIPLANER_LAUSCHEN_HTTP").unwrap_or(8080)
    } else {
        zahl("ABIPLANER_LAUSCHEN_HTTPS").unwrap_or(8443)
    }
}

/// Alle Ports, auf denen der Webserver lauscht.
pub fn ports(werte: &Werte) -> Vec<u16> {
    let mut ports = vec![hauptport(werte)];
    if let Some(p) = werte.get("ABIPLANER_LAUSCHEN_HTTP").and_then(|w| w.parse().ok()) {
        if !ports.contains(&p) {
            ports.push(p);
        }
    }
    ports
}

/// Adresse für den Browser.
pub fn adresse(werte: &Werte) -> String {
    if let Some(url) = werte.get("ABIPLANER_URL") {
        return url.clone();
    }
    let name = werte
        .get("ABIPLANER_NAMEN")
        .and_then(|n| n.split([' ', ',', ';']).find(|n| !n.is_empty()))
        .unwrap_or("localhost")
        .to_ascii_lowercase();
    match hauptport(werte) {
        443 => format!("https://{name}"),
        port => format!("https://{name}:{port}"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn eingaben(teile: &[&str]) -> Result<Eingaben, String> {
        Eingaben::aus_argumenten(&teile.iter().map(|t| t.to_string()).collect::<Vec<_>>())
    }

    #[test]
    fn vorgabe_ist_https_mit_eigener_zertifizierungsstelle() {
        let w = eingaben(&["--namen=SERVER01 server01.schule.local"]).unwrap().werte(true);
        assert_eq!(art(&w), "intern");
        assert_eq!(ports(&w), [443, 80]);
        assert_eq!(adresse(&w), "https://server01");
        assert!(!w.contains_key("ABIPLANER_PROXYS"));
    }

    #[test]
    fn belegter_port_80_verhindert_nur_die_weiterleitung() {
        let w = eingaben(&["--namen=a"]).unwrap().werte(false);
        assert_eq!(ports(&w), [443]);
        let w = eingaben(&["--namen=a", "--port=8443"]).unwrap().werte(true);
        assert_eq!((ports(&w), adresse(&w)), (vec![8443], "https://a:8443".to_string()));
    }

    #[test]
    fn proxy_und_http() {
        let w = eingaben(&["--https=proxy", "--namen=abi.schule.de", "--proxys=192.168.1.10"]).unwrap().werte(true);
        assert_eq!((art(&w), hauptport(&w), adresse(&w).as_str()), ("proxy", 8080, "https://abi.schule.de"));
        let w = eingaben(&["--https=aus", "--namen=a", "--port=80"]).unwrap().werte(true);
        assert_eq!((art(&w), ports(&w), adresse(&w).as_str()), ("aus", vec![80], "http://a"));
    }

    #[test]
    fn falsche_angaben_werden_abgelehnt() {
        for falsch in [
            &["--namen="][..],
            &["--namen=a b{c"],
            &["--namen=a", "--port=0"],
            &["--namen=a", "--port=70000"],
            &["--namen=a", "--https=ja"],
            &["--namen=a", "--https=eigen", "--zertifikat=c:\\x.crt"],
            &["--namen=a", "--https=proxy"],
            &["--namen=a", "--unbekannt=1"],
            &["--namen=a", "--email=x\nABIPLANER_URL=y"],
        ] {
            assert!(eingaben(falsch).is_err(), "{falsch:?}");
        }
    }

    #[test]
    fn datei_uebersteht_hin_und_zurueck_und_nimmt_nur_erlaubtes() {
        let w = eingaben(&["--https=eigen", "--namen=a", "--zertifikat=C:\\Zertifikate\\Schüler.crt", "--schluessel=C:\\k=1.key"])
            .unwrap()
            .werte(true);
        assert_eq!(aus_text(&als_text(&w)), w);
        let fremd = aus_text("\u{feff}ABIPLANER_DESKTOP_TOKEN=x\nAPP_DEBUG=true\n# ABIPLANER_NAMEN=b\nABIPLANER_NAMEN = a \n");
        assert_eq!(fremd.into_iter().collect::<Vec<_>>(), [("ABIPLANER_NAMEN".to_string(), "a".to_string())]);
    }
}
