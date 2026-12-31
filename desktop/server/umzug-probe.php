<?php

/**
 * Probe: Umzug vom Einzelplatz auf den Schulserver. Aufrufer: probelauf.ps1.
 * Nur für Wegwerf-Rechner – die Daten des Schulservers werden ersetzt.
 *
 *   php umzug-probe.php umziehen <app> <arbeitsordner> <adresse> <einrichtungscode> [ca.crt]
 *   php umzug-probe.php passwort <app>      (mit der Umgebung des Schulservers)
 *   php umzug-probe.php anmelden <app> <adresse> [ca.crt]
 *   php umzug-probe.php kolloquien <app>    (mit der Umgebung des Schulservers)
 *   php umzug-probe.php niederschriften <app> <adresse> [ca.crt]
 *
 * Der Einzelplatz läuft wie in der Desktop-App (Startschlüssel, keine
 * Anmeldung), nur mit dem Webserver von PHP statt FrankenPHP.
 */

use GuzzleHttp\Client;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;

const EMAIL = 'einzelplatz@example.test';
const PASSWORT = 'nur-fuer-die-probe-1';
const SCHULE = 'Einzelplatzschule';
const SERVER_EMAIL = 'server@example.test';
const KOLLOQUIEN = 200;

[, $modus, $app] = $argv + [2 => ''];
$app = (string) realpath($app);
require $app . '/vendor/autoload.php';

function ok(string $was, bool $bedingung, string $dazu = ''): void
{
    if (! $bedingung) {
        fwrite(STDERR, "FEHLGESCHLAGEN: Umzug: {$was} {$dazu}\n");
        exit(1);
    }
    echo "ok  Umzug: {$was}\n";
}

function browser(string $adresse, ?string $ca = null): Client
{
    return new Client([
        'base_uri' => $adresse,
        'cookies' => true,
        'http_errors' => false,
        'timeout' => 60,
        'verify' => $ca ?? true,
    ]);
}

/** @return array{0: string, 1: string} Text der Seite nach allen Weiterleitungen und ihr CSRF-Schlüssel */
function seite(Client $c, string $pfad): array
{
    $text = (string) $c->get($pfad)->getBody();
    preg_match('/name="_token"\s+value="([^"]+)"/', $text, $treffer);

    return [$text, $treffer[1] ?? ''];
}

/** @param array<string, string> $felder */
function einrichten(Client $c, string $name, string $nummer, string $email, array $felder = []): string
{
    [, $token] = seite($c, '/ersteinrichtung');

    return (string) $c->post('/ersteinrichtung', ['form_params' => $felder + [
        '_token' => $token, 'school_number' => $nummer, 'name' => $name, 'short_name' => 'Probe',
        'city' => 'Musterstadt', 'admin_name' => 'Probe', 'admin_email' => $email,
    ]])->getBody();
}

function angemeldet(Client $c, string $email, string $passwort): bool
{
    [, $token] = seite($c, '/login');
    $c->post('/login', ['form_params' => ['_token' => $token, 'email' => $email, 'password' => $passwort]]);

    return $c->get('/backups', ['allow_redirects' => false])->getStatusCode() === 200;
}

/** Legt am Einzelplatz eine Schule an und gibt den Pfad ihrer Sicherung zurück. */
function einzelplatz(string $app, string $ordner): string
{
    foreach (['app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'fonts'] as $unter) {
        @mkdir("{$ordner}/storage/{$unter}", 0777, true);
    }
    $port = random_int(20000, 40000);
    $token = bin2hex(random_bytes(24));
    $umgebung = [
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        'APP_URL' => "http://127.0.0.1:{$port}", 'ABIPLANER_DATENBANK' => $ordner . '/abiplaner.sqlite',
        'ABIPLANER_DESKTOP_TOKEN' => $token, 'LARAVEL_STORAGE_PATH' => $ordner . '/storage',
        'LOG_CHANNEL' => 'single', 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'file',
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log', 'DB_CONNECTION' => 'sqlite',
    ] + getenv();
    unset($umgebung['ABIPLANER_WINDOWS_DIENST']);

    $starten = function (array $befehl, string $in) use ($umgebung, $ordner) {
        $log = ['file', $ordner . '/protokoll.txt', 'a'];

        return proc_open([PHP_BINARY, ...$befehl], [['pipe', 'r'], $log, $log], $rohre, $in, $umgebung, ['bypass_shell' => true]);
    };

    ok('Einzelplatz vorbereitet', proc_close($starten(['artisan', 'abiplaner:vorbereiten', '--no-interaction'], $app)) === 0,
        substr((string) @file_get_contents($ordner . '/protokoll.txt'), -1500));

    $server = $starten(['-S', "127.0.0.1:{$port}", $app . '/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], $app . '/public');
    try {
        for ($i = 0; $i < 60 && ! @fsockopen('127.0.0.1', $port, $nr, $text, 1); $i++) {
            usleep(500_000);
        }
        $c = browser("http://127.0.0.1:{$port}");
        $c->get('/desktop/start?token=' . $token);
        einrichten($c, SCHULE, '9998', EMAIL);
        ok('Einzelplatz eingerichtet, ohne Anmeldung', str_contains(seite($c, '/backups')[0], SCHULE));
    } finally {
        proc_terminate($server);
        proc_close($server);
    }

    ok('Sicherung am Einzelplatz', proc_close($starten(['artisan', 'abiplaner:sichern', '--art=umzug', '--no-interaction'], $app)) === 0);
    $dateien = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ordner, FilesystemIterator::SKIP_DOTS)) as $datei) {
        if (str_ends_with($datei->getFilename(), '_umzug.sqlite.gz')) {
            $dateien[] = $datei->getPathname();
        }
    }
    ok('Sicherungsdatei liegt vor', count($dateien) === 1);

    return $dateien[0];
}

if ($modus === 'umziehen') {
    [, , , $ordner, $adresse, $code] = $argv;
    $sicherung = einzelplatz($app, $ordner);

    $c = browser($adresse, $argv[6] ?? null);
    einrichten($c, 'Serverschule', '9999', SERVER_EMAIL, [
        'einrichtungscode' => $code, 'password' => PASSWORT, 'password_confirmation' => PASSWORT,
    ]);
    [$text, $token] = seite($c, '/backups');
    ok('Schulserver eingerichtet', str_contains($text, 'Serverschule'));

    $text = (string) $c->post('/backups/einlesen', ['multipart' => [
        ['name' => '_token', 'contents' => $token],
        ['name' => 'datei', 'contents' => fopen($sicherung, 'r'), 'filename' => basename($sicherung)],
    ]])->getBody();
    $gefunden = preg_match('/sicherung_[\w-]+_eingelesen-[0-9a-f]+\.sqlite\.gz/', $text, $treffer) === 1;
    ok('Sicherung eingelesen', $gefunden);

    $text = (string) $c->post('/backups/restore', ['form_params' => ['_token' => seite($c, '/backups')[1], 'filename' => $treffer[0]]])->getBody();
    ok('Sicherung wiederhergestellt', str_contains($text, 'Die Sicherung ist wiederhergestellt'));
    ok('altes Konto gilt nicht mehr', ! angemeldet(browser($adresse, $argv[6] ?? null), SERVER_EMAIL, PASSWORT));
} elseif ($modus === 'passwort') {
    // Der Befehl von „Passwort neu setzen“. Die verdeckte Eingabe braucht eine
    // Konsole; hier antwortet stattdessen dieses Skript.
    $laravel = require $app . '/bootstrap/app.php';
    $laravel->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $puffer = new BufferedOutput();
    $ausgabe = new class(new ArrayInput([]), $puffer) extends OutputStyle
    {
        public function askQuestion(Question $question): mixed
        {
            return PASSWORT;
        }
    };
    $ergebnis = Illuminate\Support\Facades\Artisan::call('abiplaner:passwort', ['email' => EMAIL], $ausgabe);
    ok('Passwort gesetzt', $ergebnis === 0, $puffer->fetch());
} elseif ($modus === 'anmelden') {
    $c = browser($argv[3], $argv[4] ?? null);
    ok('Anmeldung mit dem Konto vom Einzelplatz', angemeldet($c, EMAIL, PASSWORT));
    ok('Daten vom Einzelplatz sind da', str_contains(seite($c, '/backups')[0], SCHULE));
} elseif ($modus === 'kolloquien') {
    // Viele Kolloquien ohne Import, nur für das große PDF im nächsten Schritt.
    $laravel = require $app . '/bootstrap/app.php';
    $laravel->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $zeitraum = App\Models\ExamPeriod::orderByDesc('year')->first() ?? App\Models\ExamPeriod::create([
        'name' => 'Probe', 'year' => 2027, 'week_1_start' => '2027-05-31', 'week_1_end' => '2027-06-04',
        'week_2_start' => '2027-06-07', 'week_2_end' => '2027-06-11',
    ]);
    Illuminate\Support\Facades\DB::transaction(function () use ($zeitraum): void {
        $raum = App\Models\Room::firstOrCreate(['room_number' => 'P1']);
        $pruefer = App\Models\Teacher::firstOrCreate(['shortcode' => 'PRB'], ['firstname' => 'Probe', 'lastname' => 'Prüfer']);
        $kurs = App\Models\Course::create([
            'exam_period_id' => $zeitraum->id, 'subject_id' => App\Models\Subject::query()->value('id'),
            'course_code' => '2prb1', 'teacher_id' => $pruefer->id, 'level' => 'grundlegend',
        ]);
        $slot = App\Models\TimeSlot::create([
            'exam_period_id' => $zeitraum->id, 'date' => '2027-05-31', 'slot_number' => 99,
            'prep_start_time' => '08:00:00', 'prep_end_time' => '08:30:00', 'exam_start_time' => '08:30:00', 'exam_end_time' => '09:00:00',
        ]);
        foreach (range(1, KOLLOQUIEN) as $nr) {
            $schueler = App\Models\Student::create([
                'exam_period_id' => $zeitraum->id, 'external_id' => "probe-{$nr}", 'grade' => '13', 'firstname' => 'Probe', 'lastname' => "Prüfling{$nr}",
            ]);
            $pruefung = App\Models\StudentExam::create([
                'student_id' => $schueler->id, 'course_id' => $kurs->id, 'examiner_id' => $pruefer->id, 'exam_type' => 'oral',
            ]);
            App\Models\ExamAssignment::create([
                'student_exam_id' => $pruefung->id, 'time_slot_id' => $slot->id, 'exam_room_id' => $raum->id, 'exam_week' => 1, 'status' => 'planned',
            ]);
        }
    });
    file_put_contents(sys_get_temp_dir() . '/abiplaner-probe-zeitraum.txt', (string) $zeitraum->id);
    ok(KOLLOQUIEN . ' Kolloquien angelegt', true);
} elseif ($modus === 'niederschriften') {
    $c = browser($argv[3], $argv[4] ?? null);
    ok('Anmeldung', angemeldet($c, EMAIL, PASSWORT));
    $zeitraum = trim((string) file_get_contents(sys_get_temp_dir() . '/abiplaner-probe-zeitraum.txt'));
    $beginn = microtime(true);
    $antwort = $c->get("/planning/{$zeitraum}/export-niederschrift-pdf", ['timeout' => 900]);
    $pdf = (string) $antwort->getBody();
    preg_match('~/Type /Pages.*?/Count (\d+)~s', $pdf, $treffer);
    $seiten = (int) ($treffer[1] ?? 0);
    printf("    %d Seiten, %d KB, %.1f s\n", $seiten, strlen($pdf) / 1024, microtime(true) - $beginn);
    ok('Alle Niederschriften in einem PDF', $antwort->getStatusCode() === 200 && str_starts_with($pdf, '%PDF')
        && $seiten === 2 * KOLLOQUIEN, "(Status {$antwort->getStatusCode()})");
} else {
    fwrite(STDERR, "Aufruf: siehe Kopf der Datei.\n");
    exit(2);
}
