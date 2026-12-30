<?php

return [

    /*
    | Startschlüssel der Desktop-App (App\Http\Middleware\DesktopZugang).
    | Die App setzt ihn bei jedem Start neu; leer = kein Riegel (Docker,
    | Entwicklung).
    */
    'desktop_token' => env('ABIPLANER_DESKTOP_TOKEN', ''),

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
