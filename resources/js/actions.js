/**
 * Ersatz für Inline-Handler (Modul 7.2).
 *
 * Alles hier hängt an genau einem Listener auf `document` und wertet
 * data-Attribute aus. Der Grund ist die CSP: ein `onclick="…"` im HTML ist für
 * den Browser ein Inline-Skript und fällt, sobald eine Nonce im script-src
 * steht. Ein data-Attribut ist Text und bleibt unberührt.
 *
 * Verfügbare Attribute:
 *   data-confirm="Frage"   an <form>  → fragt vor dem Absenden
 *                          an <button>/<a> → fragt vor der Aktion
 *   data-submit="form-id"  zusätzlich an <button> → sendet dieses Formular ab
 *                          (für Knöpfe, die außerhalb ihres Formulars stehen)
 *   data-submit-on-change  an <select>/<input> → sendet das eigene Formular
 *                          ab, sobald sich der Wert ändert (Filterleisten)
 *   data-navigate-on-change  an <select> → lädt die Seite mit geändertem
 *                          Abfrageparameter neu; dazu:
 *   data-param="name"      der Parameter, der den Wert bekommt
 *   data-url="…"           optionale Basis-Adresse; ohne sie die aktuelle
 *   data-modal-open="id"   blendet das Element mit dieser id ein,
 *   data-modal-close="id"  blendet es aus,
 *   data-modal-toggle="id" schaltet um (jeweils über die Klasse `hidden`)
 *   data-submit-parent     an <a> → schickt statt der Verlinkung das
 *                          umgebende Formular ab (Abmelden, Zeitraumwechsel)
 *   data-busy="Text"       an einem Absendeknopf (oder [data-submit]) → nach dem
 *                          Klick sind die Knöpfe des Formulars gesperrt und
 *                          dieser zeigt den Wartetext; ein zweites Absenden
 *                          fällt weg
 *   data-busy-download     zusätzlich, wenn die Antwort ein Download ist: Die
 *                          Seite bleibt dann stehen, der Knopf wird wieder frei
 *   data-download-hinweis="Dateiname"  an einem Download-Link → meldet sofort,
 *                          dass die Datei geladen wird
 */

// Formulare, die gerade abgeschickt sind: Formular → Funktion zum Freigeben.
const abgeschickt = new Map();

function sperren(formular, knopf) {
    if (!knopf?.dataset.busy) {
        return;
    }

    // Erst nach dem Absenden sperren: Ein gesperrter Knopf schickt weder sein
    // name/value noch seine formaction mit.
    const uhr = setTimeout(() => {
        const knoepfe = [...formular.elements].filter((feld) => feld.type === 'submit');
        if (!knoepfe.includes(knopf)) {
            knoepfe.push(knopf);
        }
        const vorher = knoepfe.map((feld) => [feld, feld.disabled]);
        const inhalt = [...knopf.childNodes];

        knoepfe.forEach((feld) => { feld.disabled = true; });
        knopf.setAttribute('aria-busy', 'true');

        const kreis = document.createElement('span');
        kreis.className = 'inline-block h-4 w-4 mr-2 align-[-2px] rounded-full border-2 border-current border-t-transparent animate-spin';
        kreis.setAttribute('aria-hidden', 'true');
        knopf.replaceChildren(kreis, knopf.dataset.busy);

        abgeschickt.set(formular, () => {
            vorher.forEach(([feld, gesperrt]) => { feld.disabled = gesperrt; });
            knopf.removeAttribute('aria-busy');
            knopf.replaceChildren(...inhalt);
        });
    }, 0);

    abgeschickt.set(formular, () => clearTimeout(uhr));

    if ('busyDownload' in knopf.dataset) {
        setTimeout(() => freigeben(formular), 4000);
    }
}

function freigeben(formular) {
    abgeschickt.get(formular)?.();
    abgeschickt.delete(formular);
}

// Zurück-Taste: Der Browser zeigt die Seite, wie sie beim Verlassen war.
window.addEventListener('pageshow', () => {
    [...abgeschickt.keys()].forEach(freigeben);
});

// Download-Links: Ein Download ändert die Seite nicht, ohne Hinweis wirkt der
// Klick wirkungslos.
let hinweisUhr = null;

document.addEventListener('click', (ereignis) => {
    const link = ereignis.target.closest('[data-download-hinweis]');

    if (!link) {
        return;
    }

    let hinweis = document.getElementById('download-hinweis');
    if (!hinweis) {
        hinweis = document.createElement('div');
        hinweis.id = 'download-hinweis';
        hinweis.setAttribute('role', 'status');
        hinweis.className = 'fixed bottom-6 left-1/2 -translate-x-1/2 z-50 max-w-md px-5 py-3 rounded-lg bg-gray-900 text-white text-sm shadow-lg';
        document.body.append(hinweis);
    }
    hinweis.textContent = `„${link.dataset.downloadHinweis}“ wird heruntergeladen. Sie finden die Datei im Ordner „Downloads“.`;

    clearTimeout(hinweisUhr);
    hinweisUhr = setTimeout(() => hinweis.remove(), 6000);
});

// Formulare: die Frage hängt am <form> selbst.
document.addEventListener('submit', (ereignis) => {
    // Doppelklick: Das Formular ist schon unterwegs.
    if (abgeschickt.has(ereignis.target)) {
        ereignis.preventDefault();

        return;
    }

    const traeger = ereignis.target.closest('[data-confirm]');

    if (traeger && !window.confirm(traeger.dataset.confirm)) {
        ereignis.preventDefault();
    }

    // Auch die Seite selbst kann abgelehnt haben (eigener submit-Handler).
    if (!ereignis.defaultPrevented) {
        sperren(ereignis.target, ereignis.submitter);
    }
});

// Knöpfe und Links: die Frage hängt am Element selbst.
document.addEventListener('click', (ereignis) => {
    const traeger = ereignis.target.closest('[data-confirm], [data-submit]');

    if (!traeger) {
        return;
    }

    // Ein Klick irgendwo in einem Formular mit data-confirm findet über
    // closest() das Formular — dort fragt aber schon der submit-Listener.
    // Ohne diese Weiche käme die Frage bei jedem Klick ins Eingabefeld.
    if (traeger.tagName === 'FORM') {
        return;
    }

    if (traeger.dataset.confirm && !window.confirm(traeger.dataset.confirm)) {
        ereignis.preventDefault();
        ereignis.stopPropagation();

        return;
    }

    if (traeger.dataset.submit) {
        ereignis.preventDefault();

        const formular = document.getElementById(traeger.dataset.submit);

        // submit() löst kein submit-Ereignis aus, deshalb hier sperren.
        if (formular && !abgeschickt.has(formular)) {
            formular.submit();
            sperren(formular, traeger);
        }
    }
});

// Filterleisten: eine Auswahl ändern heißt, das Formular abzuschicken.
document.addEventListener('change', (ereignis) => {
    const traeger = ereignis.target.closest('[data-submit-on-change]');

    if (!traeger) {
        return;
    }

    // Bewusst submit() und nicht requestSubmit(): Der frühere Inline-Handler
    // hat ebenfalls direkt abgeschickt, ohne submit-Ereignis und ohne
    // HTML-Validierung. requestSubmit() würde beides einschalten und könnte
    // Filterleisten stillstehen lassen, die ein Pflichtfeld enthalten.
    const formular = traeger.form ?? traeger.closest('form');

    formular?.submit();
});

// Auswahlfelder, die statt eines Formulars nur die Adresse ändern.
document.addEventListener('change', (ereignis) => {
    const traeger = ereignis.target.closest('[data-navigate-on-change]');

    if (!traeger || !traeger.dataset.param) {
        return;
    }

    const ziel = new URL(traeger.dataset.url || window.location.href, window.location.href);

    ziel.searchParams.set(traeger.dataset.param, traeger.value);
    window.location.href = ziel.toString();
});

// Links, die in Wahrheit ein Formular abschicken (Abmelden, Zeitraumwechsel).
document.addEventListener('click', (ereignis) => {
    const ausloeser = ereignis.target.closest('[data-submit-parent]');

    if (!ausloeser) {
        return;
    }

    ereignis.preventDefault();
    ausloeser.closest('form')?.submit();
});

// Ein- und Ausblenden von Dialogen über die Klasse `hidden`.
document.addEventListener('click', (ereignis) => {
    const traeger = ereignis.target.closest(
        '[data-modal-open], [data-modal-close], [data-modal-toggle]'
    );

    if (!traeger) {
        return;
    }

    const { modalOpen, modalClose, modalToggle } = traeger.dataset;
    const dialog = document.getElementById(modalOpen || modalClose || modalToggle);

    if (dialog === null) {
        return;
    }

    if (modalOpen) {
        dialog.classList.remove('hidden');
    } else if (modalClose) {
        dialog.classList.add('hidden');
    } else {
        dialog.classList.toggle('hidden');
    }
});
