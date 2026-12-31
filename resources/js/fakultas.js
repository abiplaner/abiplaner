/**
 * Eine Lehrkräfte-Auswahl auf die Fakultas eines Fachs eingrenzen.
 *
 * Unpassende Einträge werden entfernt und nicht nur ausgeblendet: Safari und
 * damit die Desktop-App am Mac zeigen <option hidden> trotzdem an.
 *
 * Erwartet je Option data-faecher="1,2,3", am Feld data-fach (gespeichertes
 * Fach) und data-gespeichert (gespeicherte Lehrkraft). Diese bleibt beim
 * gespeicherten Fach auch ohne Fakultas in der Liste, aber gekennzeichnet:
 * Sonst verschwände eine Zuweisung beim nächsten Speichern unbemerkt.
 *
 * Vertritt niemand das Fach, erscheint das Element #<Feld-ID>-hinweis.
 */
window.nachFakultasFiltern = (feld, fachId, { sperren = false } = {}) => {
    if (!feld) return;
    const fach = String(fachId ?? '');
    const wert = feld.value;
    feld.alleOptionen ??= [...feld.options].map((option) => ({ option, text: option.text }));

    let auswahl = 0;
    const optionen = feld.alleOptionen.filter(({ option, text }) => {
        if (option.value === '') return true;
        const passt = fach !== '' && (option.dataset.faecher ?? '').split(',').includes(fach);
        const bleibt = !passt && fach !== '' && option.value === feld.dataset.gespeichert && fach === feld.dataset.fach;
        option.text = bleibt ? `${text} (ohne Fakultas für dieses Fach)` : text;
        auswahl += passt || bleibt ? 1 : 0;
        return passt || bleibt;
    }).map(({ option }) => option);

    feld.replaceChildren(...optionen);
    feld.value = optionen.some((option) => option.value === wert) ? wert : '';
    if (sperren) feld.disabled = auswahl === 0;

    const hinweis = document.getElementById(`${feld.id}-hinweis`);
    if (hinweis) hinweis.hidden = fach === '' || auswahl > 0;
};
