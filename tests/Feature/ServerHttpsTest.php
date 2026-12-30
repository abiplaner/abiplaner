<?php

namespace Tests\Feature;

use App\Support\ServerHttps;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServerHttpsTest extends TestCase
{
    private string $ordner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ordner = sys_get_temp_dir() . '/abiplaner-https-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->ordner);
        parent::tearDown();
    }

    public function test_ohne_angaben_bleibt_es_bei_http_und_der_vorhandenen_app_url(): void
    {
        $this->assertSame([], $this->einrichten([]));
        $this->assertSame(":8080 {\n\timport abiplaner\n}\n", $this->datei('seiten.caddy'));
        $this->assertSame("auto_https off\n", $this->datei('global.caddy'));
        $this->assertSame('', $this->datei('umgebung'));
    }

    public function test_hinter_einem_https_proxy_sind_die_cookies_sicher(): void
    {
        $this->assertSame(
            ['APP_URL' => 'https://abi.schule.de', 'SESSION_SECURE_COOKIE' => 'true'],
            $this->einrichten(['ABIPLANER_URL' => 'https://abi.schule.de/'])
        );
        $this->assertSame(['APP_URL' => 'http://abi:8080'], $this->einrichten(['ABIPLANER_URL' => 'http://abi:8080']));
    }

    public function test_eigene_zertifizierungsstelle_gilt_nur_fuer_die_namen_des_servers(): void
    {
        $umgebung = $this->einrichten(['ABIPLANER_HTTPS' => 'intern', 'ABIPLANER_NAMEN' => 'Server01, server01.schule.local', 'ABIPLANER_LAUSCHEN_HTTP' => '8080']);

        $this->assertSame('https://server01:8443', $umgebung['APP_URL']);
        $this->assertStringStartsWith('https://server01:8443, https://server01.schule.local:8443 {', $this->datei('seiten.caddy'));
        $this->assertStringContainsString('redir https://server01:8443{uri} 302', $this->datei('seiten.caddy'));
        $this->assertStringNotContainsString('Strict-Transport-Security', $this->datei('seiten.caddy'));

        $ca = openssl_x509_parse($this->datei('abiplaner-ca.crt'));
        $grenzen = (string) $ca['extensions']['nameConstraints'];
        $this->assertStringContainsString('DNS:server01', $grenzen);
        $this->assertStringContainsString('DNS:server01.schule.local', $grenzen);
        $this->assertStringContainsString('Excluded', $grenzen);
        $this->assertStringContainsString('CA:TRUE', (string) $ca['extensions']['basicConstraints']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->ordner . '/abiplaner-ca.key')), -4));
    }

    public function test_das_stammzertifikat_bleibt_bis_ein_name_dazukommt(): void
    {
        $env = ['ABIPLANER_HTTPS' => 'intern', 'ABIPLANER_NAMEN' => 'server01 server02'];
        $this->einrichten($env);
        $erstes = $this->datei('abiplaner-ca.crt');

        $this->einrichten($env);
        $this->einrichten(['ABIPLANER_NAMEN' => 'server01'] + $env);
        $this->assertSame($erstes, $this->datei('abiplaner-ca.crt'));

        $this->einrichten(['ABIPLANER_NAMEN' => 'server01 server03'] + $env);
        $this->assertNotSame($erstes, $this->datei('abiplaner-ca.crt'));
    }

    public function test_eigenes_zertifikat_wird_vor_dem_start_geprueft(): void
    {
        [$crt, $key] = $this->zertifikat('DNS:abi.schule.de,DNS:*.netz.schule.de');
        $env = ['ABIPLANER_HTTPS' => 'eigen', 'ABIPLANER_ZERTIFIKAT' => $crt, 'ABIPLANER_SCHLUESSEL' => $key, 'ABIPLANER_HTTPS_PORT' => '443'];

        $this->assertSame('https://abi.schule.de', $this->einrichten($env + ['ABIPLANER_NAMEN' => 'abi.schule.de'])['APP_URL']);
        $this->assertStringContainsString('tls "' . $crt . '" "' . $key . '"', $this->datei('seiten.caddy'));
        $this->einrichten($env + ['ABIPLANER_NAMEN' => 'abi.netz.schule.de']);

        $this->assertFehler('gilt nicht für „andere.schule.de“', $env + ['ABIPLANER_NAMEN' => 'andere.schule.de']);
        $this->assertFehler('gilt nicht für „a.b.netz.schule.de“', $env + ['ABIPLANER_NAMEN' => 'a.b.netz.schule.de']);
        [, $fremd] = $this->zertifikat('DNS:abi.schule.de');
        $this->assertFehler('gehören nicht zusammen', ['ABIPLANER_SCHLUESSEL' => $fremd, 'ABIPLANER_NAMEN' => 'abi.schule.de'] + $env);
        $this->assertFehler('Zertifikatsdatei fehlt', ['ABIPLANER_ZERTIFIKAT' => '/gibt/es/nicht', 'ABIPLANER_NAMEN' => 'abi.schule.de'] + $env);
    }

    public function test_lets_encrypt_nur_mit_oeffentlichem_namen(): void
    {
        $this->einrichten(['ABIPLANER_HTTPS' => 'letsencrypt', 'ABIPLANER_NAMEN' => 'abi.meine-schule.de', 'ABIPLANER_EMAIL' => 'it@example.org']);
        $this->assertStringContainsString('email it@example.org', $this->datei('global.caddy'));
        $this->assertStringContainsString('Strict-Transport-Security', $this->datei('seiten.caddy'));

        foreach (['server01', 'abi.schule.local', '192.168.1.5'] as $name) {
            $this->assertFehler('stellt für „' . $name . '“ kein Zertifikat aus', ['ABIPLANER_HTTPS' => 'letsencrypt', 'ABIPLANER_NAMEN' => $name]);
        }
    }

    /** @param array<string, string> $env */
    #[DataProvider('unsinn')]
    public function test_unsinnige_angaben_brechen_ab_statt_in_der_konfiguration_zu_landen(array $env): void
    {
        $this->expectException(\RuntimeException::class);
        $this->einrichten($env);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unsinn(): array
    {
        return [
            'Art' => [['ABIPLANER_HTTPS' => 'ja']],
            'ohne Namen' => [['ABIPLANER_HTTPS' => 'intern']],
            'Name mit Klammer' => [['ABIPLANER_HTTPS' => 'intern', 'ABIPLANER_NAMEN' => 'a{b']],
            'Adresse mit Befehl' => [['ABIPLANER_URL' => 'http://a$(id)']],
            'Port' => [['ABIPLANER_LAUSCHEN_HTTP' => '99999']],
            'http trotz Zertifikat' => [['ABIPLANER_HTTPS' => 'intern', 'ABIPLANER_NAMEN' => 'a', 'ABIPLANER_URL' => 'http://a']],
        ];
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private function einrichten(array $env): array
    {
        return (new ServerHttps($env, $this->ordner))->einrichten();
    }

    /** @param array<string, string> $env */
    private function assertFehler(string $text, array $env): void
    {
        try {
            $this->einrichten($env);
            $this->fail("Erwartet: {$text}");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($text, $e->getMessage());
        }
    }

    private function datei(string $name): string
    {
        return (string) file_get_contents($this->ordner . '/' . $name);
    }

    /** @return array{string, string} */
    private function zertifikat(string $san): array
    {
        File::ensureDirectoryExists($this->ordner);
        $basis = $this->ordner . '/probe-' . bin2hex(random_bytes(3));
        file_put_contents("{$basis}.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName={$san}\n");
        $optionen = ['config' => "{$basis}.cnf", 'x509_extensions' => 'v3', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $schluessel = openssl_pkey_new($optionen);
        $zertifikat = openssl_csr_sign(openssl_csr_new(['commonName' => 'Probe'], $schluessel, $optionen), null, $schluessel, 30, $optionen);
        openssl_x509_export_to_file($zertifikat, "{$basis}.crt");
        openssl_pkey_export_to_file($schluessel, "{$basis}.key", null, $optionen);

        return ["{$basis}.crt", "{$basis}.key"];
    }
}
