// Startseite der Desktop-App: startet Abiplaner und zeigt den Fortschritt.
const { invoke } = window.__TAURI__.core;

const zeige = (id) => {
  for (const s of ['laden', 'schulserver', 'fehler', 'aktualisierung']) {
    document.getElementById(s).hidden = s !== id;
  }
};

// Startanzeige: laufzeit.rs meldet jeden Schritt als Ereignis „start“. Die
// erledigten Schritte stehen mit Haken darunter, der laufende mit Sekunden —
// so sieht man auch bei einem langen ersten Start, dass etwas passiert.
let startBeginn = 0;
let schrittBeginn = 0;
let uhr = null;

function sekunden(ab) {
  return Math.max(0, Math.round((Date.now() - ab) / 1000));
}

function schrittMelden(text) {
  const liste = document.getElementById('laden-schritte');
  const laufend = liste.querySelector('li.laufend');
  if (laufend) {
    laufend.classList.remove('laufend');
    laufend.classList.add('erledigt');
    laufend.querySelector('.dauer').textContent = `${sekunden(schrittBeginn)} s`;
  }
  const eintrag = document.createElement('li');
  eintrag.className = 'laufend';
  const name = document.createElement('span');
  name.textContent = text;
  const dauer = document.createElement('span');
  dauer.className = 'dauer';
  eintrag.append(name, dauer);
  liste.append(eintrag);
  schrittBeginn = Date.now();
  document.getElementById('laden-text').textContent = `${text} …`;
}

function uhrStarten() {
  startBeginn = Date.now();
  schrittBeginn = startBeginn;
  clearInterval(uhr);
  uhr = setInterval(() => {
    const laufend = document.querySelector('#laden-schritte li.laufend .dauer');
    if (laufend) laufend.textContent = `${sekunden(schrittBeginn)} s`;
    if (sekunden(startBeginn) >= 10) document.getElementById('laden-hinweis').hidden = false;
  }, 1000);
}

window.__TAURI__.event.listen('start', ({ payload }) => schrittMelden(String(payload)));

async function starte() {
  zeige('laden');
  document.getElementById('laden-schritte').replaceChildren();
  document.getElementById('laden-hinweis').hidden = true;
  document.getElementById('laden-text').textContent = 'Abiplaner wird gestartet …';
  uhrStarten();
  try {
    const adresse = await invoke('starten');
    window.location.replace(adresse);
  } catch (fehler) {
    clearInterval(uhr);
    document.getElementById('fehler-text').textContent = String(fehler);
    zeige('fehler');
  }
}

document.getElementById('einzelplatz').addEventListener('click', starte);
document.getElementById('schulserver-oeffnen').addEventListener('click', () => invoke('schulserver_im_browser'));
document.getElementById('nochmal').addEventListener('click', () => location.reload());

// Während einer Programm-Aktualisierung zeigt das Fenster nur den Fortschritt
// (aktualisierung.rs navigiert hierher, nachdem der Webserver beendet ist).
function aktualisierungAnzeigen() {
  zeige('aktualisierung');
  const text = document.getElementById('aktualisierung-text');
  const balken = document.getElementById('aktualisierung-balken');
  const mb = (b) => (b / 1048576).toFixed(0);
  window.__TAURI__.event.listen('aktualisierung', ({ payload }) => {
    if (payload.phase === 'installieren') {
      text.textContent = 'Neue Version wird installiert …';
      balken.removeAttribute('value');
    } else if (payload.gesamt) {
      balken.value = Math.round((payload.geladen / payload.gesamt) * 100);
      text.textContent = `Neue Version wird geladen … ${mb(payload.geladen)} von ${mb(payload.gesamt)} MB`;
    } else {
      text.textContent = `Neue Version wird geladen … ${mb(payload.geladen)} MB`;
    }
  });
}

(async () => {
  if (new URLSearchParams(location.search).has('aktualisierung')) {
    aktualisierungAnzeigen();
    return;
  }
  const schulserver = await invoke('frueherer_schulserver');
  if (schulserver) {
    document.getElementById('schulserver-adresse').textContent = schulserver;
    zeige('schulserver');
  } else {
    starte();
  }
})();
