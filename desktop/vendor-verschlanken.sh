#!/bin/sh
# Entfernt aus build/app/vendor, was zur Laufzeit nie gelesen wird.
# Aufruf aus bauen.sh: sh desktop/vendor-verschlanken.sh <app-ordner>
# Gegenstück für Windows: Funktion Verschlanke-Vendor in bauen.ps1.
#
# Weniger und kleinere Dateien = schnellerer erster Start, weil Virenscanner
# (Windows Defender) und Gatekeeper jede Datei einzeln prüfen.
set -eu

APP="$1"
VENDOR="$APP/vendor"
FONTPKG="$VENDOR/tecnickcom/tc-lib-pdf-font"
vorher=$(du -sk "$VENDOR" | cut -f1)

# 1. tcpdf-Schriften: Der Abiplaner nutzt nur die PDF-Standardschriften
#    (SetFont('helvetica'), tcpdf-Vorgaben helvetica/courier). Diese liegen
#    in target/fonts/core (~260 KB) und flach in target/fonts/. Alles andere
#    (cid0, dejavu, freefont, pdfa, unifont – zusammen ~82 MB) sowie die
#    Quellschriften zum Erzeugen (util/, ~117 MB) fliegen raus.
#    Ersatzschriften lädt tc-lib-pdf nur im PDF/A-Modus, den wir nicht nutzen.
if [ -d "$FONTPKG/target/fonts/core" ]; then
    rm -rf "$FONTPKG/util" "$FONTPKG/vendor"
    find "$FONTPKG/target/fonts" -mindepth 1 -maxdepth 1 -type d ! -name core -exec rm -rf {} +
    for datei in "$FONTPKG/target/fonts"/*.json "$FONTPKG/target/fonts"/*.z; do
        [ -e "$datei" ] || continue
        [ -e "$FONTPKG/target/fonts/core/$(basename "$datei")" ] || rm -f "$datei"
    done
    [ -f "$FONTPKG/target/fonts/helvetica.json" ] || { echo "helvetica.json fehlt nach dem Aufräumen" >&2; exit 1; }
fi

# 2. Je Paket (vendor/<anbieter>/<paket>/): Tests, Doku, Beispiele, CI-Dateien.
#    Achtung: macOS und Windows unterscheiden bei Dateinamen nicht zwischen
#    Groß- und Kleinschreibung – `rm -rf test` träfe auch symfony/*/Test/
#    (Code!). find -name vergleicht dagegen den tatsächlichen Namen.
for paket in "$VENDOR"/*/*/; do
    find "$paket" -mindepth 1 -maxdepth 1 -type d \
        \( -name tests -o -name test -o -name docs -o -name doc -o -name examples -o -name .github \) \
        -exec rm -rf {} +
    find "$paket" -mindepth 1 -maxdepth 1 -type f \
        \( -name '*.md' -o -name 'phpunit.xml*' -o -name .gitattributes -o -name .editorconfig \) \
        -exec rm -f {} +
done

# 3. Gegenprobe: Jede Datei im Klassen-Autoloader muss noch da sein.
php_cmd="${PHP:-php}"
"$php_cmd" -r '
    $fehlt = array_filter(require $argv[1], fn ($f) => ! is_file($f));
    if ($fehlt) { fwrite(STDERR, "Fehlt nach dem Aufräumen:\n" . implode("\n", array_slice($fehlt, 0, 20)) . "\n"); exit(1); }
' "$VENDOR/composer/autoload_classmap.php"

nachher=$(du -sk "$VENDOR" | cut -f1)
echo "   vendor: $((vorher / 1024)) MB -> $((nachher / 1024)) MB, $(find "$VENDOR" -type f | wc -l | tr -d ' ') Dateien"
