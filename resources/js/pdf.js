/**
 * Rückmeldung, während der Server ein großes PDF erzeugt.
 *
 *   data-pdf-stand         an einem Link zu einem PDF
 *   window.pdfErzeugen(url)  aus Alpine heraus; das Promise endet, sobald das
 *                          PDF da ist (oder gescheitert)
 *
 * Der Aufruf bekommt eine Kennung, mit der die Seite den Stand abfragt
 * (App\Support\PdfStand). Läuft dasselbe PDF schon, startet kein zweites.
 */
const laufend = new Set();
let meldung = null;
let uhr = null;

function zeigen(text, dauer = 0) {
    if (!meldung) {
        meldung = document.createElement('div');
        meldung.id = 'pdf-meldung';
        meldung.setAttribute('role', 'status');
        meldung.className = 'fixed bottom-6 left-1/2 -translate-x-1/2 z-50 max-w-md px-5 py-3 rounded-lg bg-gray-900 text-white text-sm shadow-lg';
        document.body.append(meldung);
    }

    const kreis = document.createElement('span');
    kreis.className = 'inline-block h-4 w-4 mr-2 align-[-2px] rounded-full border-2 border-current border-t-transparent animate-spin';
    kreis.setAttribute('aria-hidden', 'true');
    meldung.replaceChildren(...(dauer ? [] : [kreis]), text);

    clearTimeout(uhr);
    if (dauer) {
        uhr = setTimeout(() => { meldung?.remove(); meldung = null; }, dauer);
    }
}

const warten = (ms) => new Promise((fertig) => setTimeout(fertig, ms));

async function verfolgen(kennung) {
    let ausfaelle = 0;

    while (ausfaelle < 10) {
        await warten(700);

        try {
            const antwort = await fetch(`/pdf-stand/${kennung}`, { headers: { Accept: 'application/json' } });
            if (!antwort.ok) {
                throw new Error(String(antwort.status));
            }
            const stand = await antwort.json();
            ausfaelle = 0;

            if (stand.ende) {
                return stand.ende;
            }
            if (stand.gesamt > 0) {
                zeigen(`Das PDF wird erzeugt: ${stand.fertig} von ${stand.gesamt} …`);
            }
        } catch {
            ausfaelle++;
        }
    }

    return 'unbekannt';
}

window.pdfErzeugen = async (url, neuesFenster = true) => {
    const ziel = new URL(url, window.location.href);
    const schluessel = ziel.pathname + ziel.search;

    if (laufend.has(schluessel)) {
        zeigen('Dieses PDF wird gerade erzeugt. Einen Moment noch …');

        return;
    }

    const kennung = [...crypto.getRandomValues(new Uint8Array(12))].map((b) => b.toString(16).padStart(2, '0')).join('');
    ziel.searchParams.set('pdf_stand', kennung);
    laufend.add(schluessel);
    zeigen('Das PDF wird erzeugt …');

    if (neuesFenster) {
        window.open(ziel.toString(), '_blank');
    } else {
        window.location.href = ziel.toString();
    }

    const ende = await verfolgen(kennung);
    laufend.delete(schluessel);

    if (ende === 'fertig') {
        zeigen('Das PDF ist fertig. Sie finden es im Ordner „Downloads“.', 6000);
    } else if (ende === 'fehler') {
        zeigen('Das PDF konnte nicht erzeugt werden. Bitte versuchen Sie es mit einer kleineren Auswahl.', 10000);
    } else {
        zeigen('Der Stand des PDFs ist nicht bekannt. Bitte sehen Sie im Ordner „Downloads“ nach.', 10000);
    }
};

document.addEventListener('click', (ereignis) => {
    const link = ereignis.target.closest('a[data-pdf-stand]');

    if (!link || ereignis.defaultPrevented || ereignis.metaKey || ereignis.ctrlKey || ereignis.shiftKey) {
        return;
    }

    ereignis.preventDefault();
    window.pdfErzeugen(link.href, link.target === '_blank');
});
