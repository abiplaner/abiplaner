<?php

namespace App\Support;

use RuntimeException;

/**
 * Netz- und HTTPS-Einstellungen des Schulservers, für Docker und den
 * Windows-Dienst gleich.
 *
 * Aus den ABIPLANER_*-Variablen entstehen im Ordner `https` neben der Datenbank:
 *
 *   global.caddy   Optionen für den globalen Block des Caddyfiles
 *   seiten.caddy   die Adressen; der Inhalt der Seite steht im Baustein
 *                  „abiplaner“ des Caddyfiles (docker/schule, desktop/server)
 *   umgebung       NAME=Wert für Laravel (APP_URL, SESSION_SECURE_COOKIE)
 *
 * Arten (ABIPLANER_HTTPS):
 *   aus          http; für den Test oder hinter einem HTTPS-Proxy
 *   intern       eigene Zertifizierungsstelle, deren Stammzertifikat
 *                (abiplaner-ca.crt) die Schule an ihre Rechner verteilt
 *   eigen        Zertifikat und Schlüssel der Schule
 *   letsencrypt  nur mit öffentlichem Namen, aus dem Internet erreichbar
 */
class ServerHttps
{
    public const ARTEN = ['aus', 'intern', 'eigen', 'letsencrypt'];

    /** @param array<string, string> $env nur nichtleere Werte */
    public function __construct(private array $env, private string $ordner) {}

    /** @return array<string, string> was Laravel davon wissen muss */
    public function einrichten(): array
    {
        $art = $this->wert('ABIPLANER_HTTPS', 'aus');
        if (! in_array($art, self::ARTEN, true)) {
            throw new RuntimeException("ABIPLANER_HTTPS=„{$art}“ gibt es nicht. Möglich: " . implode(', ', self::ARTEN) . '.');
        }

        $url = $this->url();
        $http = $this->port('ABIPLANER_LAUSCHEN_HTTP', $art === 'aus' ? 8080 : null);
        $global = [];
        $umgebung = [];

        if (! is_dir($this->ordner) && ! mkdir($this->ordner, 0700, true) && ! is_dir($this->ordner)) {
            throw new RuntimeException("Der Ordner {$this->ordner} lässt sich nicht anlegen.");
        }

        if ($art === 'aus') {
            $global[] = 'auto_https off';
            $seiten = ":{$http} {\n\timport abiplaner\n}\n";
            if ($url !== null) {
                $umgebung = ['APP_URL' => $url];
                if (str_starts_with($url, 'https://')) {
                    $umgebung['SESSION_SECURE_COOKIE'] = 'true';
                }
            }
        } else {
            $namen = $this->namen($url);
            $https = (int) $this->port('ABIPLANER_LAUSCHEN_HTTPS', 8443);
            $aussen = (int) $this->port('ABIPLANER_HTTPS_PORT', $https);
            $url ??= 'https://' . $namen[0] . ($aussen === 443 ? '' : ":{$aussen}");
            if (! str_starts_with($url, 'https://')) {
                throw new RuntimeException("ABIPLANER_URL muss mit https:// beginnen, wenn ABIPLANER_HTTPS={$art} eingestellt ist.");
            }

            [$zusatz, $tls] = match ($art) {
                'intern' => $this->intern($namen),
                'eigen' => $this->eigen($namen),
                default => $this->letsencrypt($namen),
            };
            $global = array_merge($global, $zusatz, ["https_port {$https}", 'default_sni ' . $namen[0]]);
            if ($http !== null) {
                $global[] = "http_port {$http}";
            }

            $adressen = implode(', ', array_map(fn (string $name): string => "https://{$name}:{$https}", $namen));
            $seiten = "{$adressen} {\n" . implode('', array_map(fn (string $z): string => "\t{$z}\n", $tls)) . "\timport abiplaner\n}\n";

            if ($http !== null) {
                // 302, nicht 301: Einen dauerhaften Umzug merken sich Browser —
                // wer HTTPS wieder abschaltet, käme dann nicht mehr hinein.
                $seiten .= "\nhttp://:{$http} {\n\thandle /up {\n\t\timport abiplaner\n\t}\n\thandle {\n\t\tredir {$url}{uri} 302\n\t}\n}\n";
            }
            $umgebung = ['APP_URL' => $url, 'SESSION_SECURE_COOKIE' => 'true'];
        }

        $this->schreiben('global.caddy', implode("\n", $global) . "\n");
        $this->schreiben('seiten.caddy', $seiten);
        $this->schreiben('umgebung', implode('', array_map(
            fn (string $name, string $wert): string => "{$name}={$wert}\n", array_keys($umgebung), $umgebung
        )));

        return $umgebung;
    }

    public function stammzertifikat(): string
    {
        return $this->ordner . DIRECTORY_SEPARATOR . 'abiplaner-ca.crt';
    }

    /**
     * Eigene Zertifizierungsstelle. Das Stammzertifikat erzeugen wir selbst statt
     * Caddy, weil es sich so auf die Namen dieses Servers beschränken lässt
     * (Name Constraints): Wer den Schlüssel stiehlt, kann damit keine fremden
     * Seiten vortäuschen. Zwischen- und Serverzertifikat stellt Caddy daraus
     * aus und erneuert sie von selbst.
     *
     * @param non-empty-list<string> $namen
     * @return array{list<string>, list<string>}
     */
    private function intern(array $namen): array
    {
        $crt = $this->stammzertifikat();
        $key = $this->ordner . DIRECTORY_SEPARATOR . 'abiplaner-ca.key';
        $liste = $this->ordner . DIRECTORY_SEPARATOR . 'abiplaner-ca.namen';

        $gueltigFuer = is_file($liste) ? (file($liste, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        // Fällt ein Name weg, bleibt das verteilte Zertifikat gültig; kommt
        // einer dazu, deckt es ihn nicht ab.
        if (! is_file($crt) || ! is_file($key) || array_diff($namen, $gueltigFuer) !== [] || $this->laeuftAb($crt)) {
            $this->stammzertifikatErzeugen($namen, $crt, $key);
            $this->schreiben('abiplaner-ca.namen', implode("\n", $namen) . "\n");
            $this->caddyZertifikateVerwerfen();
        }

        return [
            [
                'auto_https disable_redirects',
                "pki {\n\tca abiplaner {\n\t\tname \"Abiplaner\"\n\t\troot {\n\t\t\tcert " . $this->pfad($crt)
                    . "\n\t\t\tkey " . $this->pfad($key) . "\n\t\t\tformat pem_file\n\t\t}\n\t}\n}",
            ],
            ["tls {\n\t\tissuer internal {\n\t\t\tca abiplaner\n\t\t}\n\t}"],
        ];
    }

    /** @param non-empty-list<string> $namen */
    private function stammzertifikatErzeugen(array $namen, string $crt, string $key): void
    {
        $grenzen = [];
        $ips = 0;
        foreach ($namen as $i => $name) {
            if (filter_var($name, FILTER_VALIDATE_IP)) {
                $grenzen[] = "permitted;IP.{$i} = {$name}/255.255.255.255";
                $ips++;
            } else {
                $grenzen[] = "permitted;DNS.{$i} = {$name}";
            }
        }
        // Was in „permitted“ gar nicht vorkommt, wäre unbeschränkt.
        if ($ips === count($namen)) {
            $grenzen[] = 'excluded;DNS.0 = ';
        }
        if ($ips === 0) {
            $grenzen[] = 'excluded;IP.0 = 0.0.0.0/0.0.0.0';
            $grenzen[] = 'excluded;IP.1 = 0:0:0:0:0:0:0:0/0:0:0:0:0:0:0:0';
        }

        $conf = $this->ordner . DIRECTORY_SEPARATOR . 'openssl.cnf';
        $this->schreiben('openssl.cnf', "[req]\ndistinguished_name = dn\n[dn]\n[v3_ca]\n"
            . "basicConstraints = critical,CA:TRUE,pathlen:1\nkeyUsage = critical,keyCertSign,cRLSign\n"
            . "extendedKeyUsage = serverAuth\nsubjectKeyIdentifier = hash\nnameConstraints = critical,@grenzen\n"
            . "[grenzen]\n" . implode("\n", $grenzen) . "\n");

        $optionen = [
            'config' => $conf,
            'x509_extensions' => 'v3_ca',
            'digest_alg' => 'sha256',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];

        try {
            $schluessel = openssl_pkey_new($optionen);
            $antrag = $schluessel === false ? false : openssl_csr_new([
                'commonName' => "Abiplaner-Server {$namen[0]}",
                'organizationName' => 'Abiplaner (Stammzertifikat dieses Servers)',
            ], $schluessel, $optionen);
            $zertifikat = $antrag instanceof \OpenSSLCertificateSigningRequest && $schluessel !== false
                ? openssl_csr_sign($antrag, null, $schluessel, 3650, $optionen, random_int(1, PHP_INT_MAX))
                : false;

            $crtText = $keyText = '';
            if ($schluessel === false || $zertifikat === false
                || ! openssl_x509_export($zertifikat, $crtText)
                || ! openssl_pkey_export($schluessel, $keyText, null, $optionen)) {
                throw new RuntimeException('Das Stammzertifikat ließ sich nicht erzeugen: ' . (openssl_error_string() ?: 'unbekannter Fehler'));
            }
        } finally {
            @unlink($conf);
        }

        $this->schreiben(basename($key), $keyText);
        $this->schreiben(basename($crt), $crtText);
    }

    /** Was Caddy mit dem früheren Stammzertifikat ausgestellt hat, passt nicht mehr. */
    private function caddyZertifikateVerwerfen(): void
    {
        $caddy = $this->wert('XDG_DATA_HOME');
        if ($caddy === '') {
            return;
        }
        foreach (['pki/authorities/abiplaner', 'certificates/abiplaner'] as $ordner) {
            \Illuminate\Support\Facades\File::deleteDirectory("{$caddy}/caddy/{$ordner}");
        }
    }

    private function laeuftAb(string $crt): bool
    {
        $daten = openssl_x509_parse((string) file_get_contents($crt));

        return $daten === false || $daten['validTo_time_t'] < time() + 90 * 86400;
    }

    /**
     * @param non-empty-list<string> $namen
     * @return array{list<string>, list<string>}
     */
    private function eigen(array $namen): array
    {
        $crt = $this->wert('ABIPLANER_ZERTIFIKAT');
        $key = $this->wert('ABIPLANER_SCHLUESSEL');
        foreach (['Zertifikatsdatei' => $crt, 'Schlüsseldatei' => $key] as $was => $datei) {
            if ($datei === '' || ! is_file($datei)) {
                throw new RuntimeException("Die {$was} fehlt" . ($datei === '' ? '.' : ": {$datei}"));
            }
            if (! is_readable($datei)) {
                throw new RuntimeException("Der Abiplaner darf die {$was} nicht lesen: {$datei}");
            }
        }

        $zertifikat = openssl_x509_read((string) file_get_contents($crt));
        if ($zertifikat === false) {
            throw new RuntimeException("Kein Zertifikat im PEM-Format: {$crt}");
        }
        $schluessel = openssl_pkey_get_private((string) file_get_contents($key));
        if ($schluessel === false) {
            throw new RuntimeException("Kein lesbarer Schlüssel im PEM-Format (er darf kein Kennwort haben): {$key}");
        }
        if (! openssl_x509_check_private_key($zertifikat, $schluessel)) {
            throw new RuntimeException('Zertifikat und Schlüssel gehören nicht zusammen.');
        }

        $daten = openssl_x509_parse($zertifikat) ?: [];
        if (($daten['validTo_time_t'] ?? 0) < time()) {
            throw new RuntimeException('Das Zertifikat ist abgelaufen (gültig bis ' . date('d.m.Y', $daten['validTo_time_t'] ?? 0) . ').');
        }
        $san = array_map('trim', explode(',', (string) ($daten['extensions']['subjectAltName'] ?? '')));
        foreach ($namen as $name) {
            $passt = array_filter($san, function (string $eintrag) use ($name): bool {
                [$art, $wert] = array_pad(explode(':', $eintrag, 2), 2, '');
                $wert = strtolower($wert);

                return $wert === $name
                    || ($art === 'DNS' && str_starts_with($wert, '*.') && substr($wert, 1) === strstr($name, '.'));
            });
            if ($passt === []) {
                throw new RuntimeException("Das Zertifikat gilt nicht für „{$name}“. Es enthält: " . implode(', ', array_filter($san)) . '.');
            }
        }

        return [['auto_https disable_certs'], ['tls ' . $this->pfad($crt) . ' ' . $this->pfad($key)]];
    }

    /**
     * @param non-empty-list<string> $namen
     * @return array{list<string>, list<string>}
     */
    private function letsencrypt(array $namen): array
    {
        $eigeneStelle = $this->wert('ABIPLANER_ACME_CA');
        foreach ($namen as $name) {
            if ($eigeneStelle === '' && (filter_var($name, FILTER_VALIDATE_IP) || ! str_contains($name, '.')
                || preg_match('/\.(local|lan|intern|internal|home|corp|localdomain|test)$/', $name))) {
                throw new RuntimeException("Let’s Encrypt stellt für „{$name}“ kein Zertifikat aus. Nötig ist ein öffentlicher Name wie abiplaner.meine-schule.de.");
            }
        }

        $global = ['auto_https disable_redirects'];
        $mail = $this->wert('ABIPLANER_EMAIL');
        if ($mail !== '') {
            if (! filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("ABIPLANER_EMAIL ist keine E-Mail-Adresse: {$mail}");
            }
            $global[] = "email {$mail}";
        }
        if ($eigeneStelle !== '') {
            $global[] = 'acme_ca ' . $this->pfad($eigeneStelle);
            if ($this->wert('ABIPLANER_ACME_CA_ROOT') !== '') {
                $global[] = 'acme_ca_root ' . $this->pfad($this->wert('ABIPLANER_ACME_CA_ROOT'));
            }
        }

        return [$global, ['header Strict-Transport-Security "max-age=31536000"']];
    }

    /** @return non-empty-list<string> */
    private function namen(?string $url): array
    {
        $namen = preg_split('/[\s,;]+/', strtolower($this->wert('ABIPLANER_NAMEN')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($namen === [] && $url !== null) {
            $namen = [(string) parse_url($url, PHP_URL_HOST)];
        }
        $namen = array_values(array_unique($namen));
        if ($namen === []) {
            throw new RuntimeException('ABIPLANER_NAMEN fehlt: der Name, unter dem der Server im Netz erreichbar ist.');
        }
        foreach ($namen as $name) {
            if (! filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && ! preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $name)) {
                throw new RuntimeException("„{$name}“ ist kein gültiger Rechnername.");
            }
        }

        return $namen;
    }

    private function url(): ?string
    {
        $url = rtrim($this->wert('ABIPLANER_URL'), '/');
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?$#', $url)) {
            throw new RuntimeException("ABIPLANER_URL ist keine gültige Adresse: {$url} (richtig z. B. https://abiplaner.meine-schule.de)");
        }

        return $url;
    }

    private function port(string $name, ?int $vorgabe): ?int
    {
        $wert = $this->wert($name);
        if ($wert === '') {
            return $vorgabe;
        }
        if (! ctype_digit($wert) || (int) $wert < 1 || (int) $wert > 65535) {
            throw new RuntimeException("{$name} ist kein gültiger Port: {$wert}");
        }

        return (int) $wert;
    }

    private function wert(string $name, string $vorgabe = ''): string
    {
        $wert = trim($this->env[$name] ?? '');

        return $wert === '' ? $vorgabe : $wert;
    }

    /** Als ein Caddyfile-Wort; Schrägstriche versteht Caddy auch unter Windows. */
    private function pfad(string $pfad): string
    {
        if (preg_match('/["`{}\r\n]/', $pfad)) {
            throw new RuntimeException("Dieser Pfad enthält Zeichen, die nicht gehen: {$pfad}");
        }

        return '"' . str_replace('\\', '/', $pfad) . '"';
    }

    private function schreiben(string $name, string $inhalt): void
    {
        $datei = $this->ordner . DIRECTORY_SEPARATOR . $name;
        $alt = umask(0077);
        try {
            if (file_put_contents($datei, $inhalt) === false) {
                throw new RuntimeException("{$datei} lässt sich nicht schreiben.");
            }
        } finally {
            umask($alt);
        }
    }
}
