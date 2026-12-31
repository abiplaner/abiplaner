<?php

return [

    /*
    | Startschlüssel der Desktop-App (App\Http\Middleware\DesktopZugang).
    | Die App setzt ihn bei jedem Start neu; leer = kein Riegel (Docker,
    | Entwicklung).
    */
    'desktop_token' => env('ABIPLANER_DESKTOP_TOKEN', ''),

    /* Bei einem Release mit desktop/src-tauri/tauri.conf.json anheben (release.yml prüft das). */
    'version' => '1.1.0',

    /* „docker“ setzt das Schulserver-Image; der Windows-Dienst hat windows_dienst. */
    'installation' => env('ABIPLANER_INSTALLATION'),

    /* Proxy der Schule für die Suche nach neuen Versionen, etwa http://proxy.schule.local:3128 */
    'internet_proxy' => env('HTTPS_PROXY'),

    /* Setzt der Windows-Dienst (desktop/server). */
    'windows_dienst' => (bool) env('ABIPLANER_WINDOWS_DIENST', false),

    /*
    | Vorgeschaltete Proxys, deren X-Forwarded-*-Angaben gelten: Adressen oder
    | Netze, durch Komma oder Leerzeichen getrennt; „keine“ = niemandem.
    |
    | Die Vorgabe (alle privaten Netze) passt zu Traefik im selben Docker-Netz.
    | Steht der Server selbst im Schulnetz, sind dort auch die Rechner der
    | Benutzer „privat“ und könnten Adresse und Namen fälschen. Deshalb setzen
    | compose.schule.yaml und der Windows-Server „keine“, wenn nichts anderes
    | eingetragen ist.
    */
    'proxys' => env('ABIPLANER_PROXYS') ?: '10.0.0.0/8 172.16.0.0/12 192.168.0.0/16',

];
