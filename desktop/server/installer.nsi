; Installationsprogramm für den Abiplaner-Server (Windows-Dienst ohne Docker).
; Gebaut von desktop/bauen.ps1 -Server; Aufruf zum Ausprobieren:
;   makensis /DVERSION=1.0.4 /DBUILD=..\build /DEXE=target\release\abiplaner-server.exe installer.nsi
;
; Fragt nur ab und kopiert. Dienst, Rechte, Firewall und Zertifikat richtet
; abiplaner-server.exe ein (src/windows.rs).
;
; Ohne Fenster: Abiplaner-Server-Setup.exe /S /HTTPS=intern /NAMEN="server01 server01.schule.local"
;   weitere: /PORT= /ZERTIFIKAT= /SCHLUESSEL= /EMAIL= /PROXYS= /VERTRAUEN=0
;   Bei einem Update bleiben ohne Angaben die bisherigen Einstellungen.

Unicode true
!include MUI2.nsh
!include nsDialogs.nsh
!include LogicLib.nsh
!include FileFunc.nsh
!include WordFunc.nsh
!include x64.nsh

!ifndef VERSION
  !error "VERSION fehlt"
!endif
!ifndef AUS
  !define AUS "Abiplaner-Server-Setup.exe"
!endif
!define REG "Software\Microsoft\Windows\CurrentVersion\Uninstall\Abiplaner-Server"
!define MENUE "$SMPROGRAMS\Abiplaner-Server"

Name "Abiplaner-Server"
OutFile "${AUS}"
RequestExecutionLevel admin
; Fester Ordner: In einem selbst gewählten könnten andere Benutzer das Programm
; austauschen, das der Dienst ausführt.
InstallDir "$PROGRAMFILES64\Abiplaner-Server"
SetCompressor /SOLID lzma
ShowInstDetails show
ShowUninstDetails show
VIProductVersion "${VERSION}.0"
VIAddVersionKey /LANG=1031 "ProductName" "Abiplaner-Server"
VIAddVersionKey /LANG=1031 "FileDescription" "Installation Abiplaner-Server"
VIAddVersionKey /LANG=1031 "FileVersion" "${VERSION}"
VIAddVersionKey /LANG=1031 "ProductVersion" "${VERSION}"
VIAddVersionKey /LANG=1031 "LegalCopyright" "AGPL-3.0"

Var Update
Var Art
Var Namen
Var Port
Var Zertifikat
Var Schluessel
Var Email
Var Proxys
Var Vertrauen
Var Adresse
Var Code
Var Netz
Var Fehlgeschlagen
Var hArt
Var hNamen
Var hPort
Var hA
Var hB
Var hHinweis

!define MUI_ICON "..\src-tauri\icons\icon.ico"
!define MUI_UNICON "..\src-tauri\icons\icon.ico"
!define MUI_ABORTWARNING
!define MUI_WELCOMEPAGE_TITLE "Abiplaner-Server ${VERSION}"
!define MUI_WELCOMEPAGE_TEXT "Dieses Programm richtet den Abiplaner als Schulserver ein: Er läuft als Windows-Dienst, startet mit dem Rechner und ist im Schulnetz über den Browser erreichbar.$\r$\n$\r$\nArbeiten Sie allein an einem Rechner? Dann brauchen Sie nicht den Server, sondern die Desktop-App.$\r$\n$\r$\nIst der Abiplaner-Server schon installiert, wird er aktualisiert; die Daten bleiben erhalten."
!insertmacro MUI_PAGE_WELCOME
Page custom SeiteNetz SeiteNetzFertig
Page custom SeiteDetails SeiteDetailsFertig
!insertmacro MUI_PAGE_INSTFILES
Page custom SeiteFertig
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "German"

!macro Vorgabe VAR NAME
  ReadINIStr ${VAR} "$PLUGINSDIR\vorgaben.ini" "Abiplaner" "${NAME}"
!macroend
!macro Angabe VAR NAME
  ClearErrors
  ${GetOptions} $R9 "/${NAME}=" $R8
  ${IfNot} ${Errors}
    StrCpy ${VAR} $R8
  ${EndIf}
!macroend

; Häkchen „Als Administrator ausführen“ in der Verknüpfung: Byte 0x15, Bit 0x20
; (LinkFlags, RunAsUser). Sonst blitzt vor der Abfrage ein zweites Fenster auf.
!macro AlsAdministrator DATEI
  ClearErrors
  FileOpen $0 "${DATEI}" a
  ${IfNot} ${Errors}
    FileSeek $0 0x15
    FileReadByte $0 $1
    IntOp $1 $1 | 0x20
    FileSeek $0 0x15
    FileWriteByte $0 $1
    FileClose $0
  ${EndIf}
!macroend

Function .onInit
  ${IfNot} ${RunningX64}
    MessageBox MB_ICONSTOP "Der Abiplaner-Server braucht ein 64-Bit-Windows." /SD IDOK
    SetErrorLevel 1
    Quit
  ${EndIf}
  SetRegView 64
  SetShellVarContext all
  StrCpy $INSTDIR "$PROGRAMFILES64\Abiplaner-Server"

  InitPluginsDir
  File "/oname=$PLUGINSDIR\abiplaner-server.exe" "${EXE}"
  nsExec::Exec '"$PLUGINSDIR\abiplaner-server.exe" vorgaben "$PLUGINSDIR\vorgaben.ini"'
  Pop $0
  !insertmacro Vorgabe $Update "Installiert"
  !insertmacro Vorgabe $Art "Art"
  !insertmacro Vorgabe $Namen "Namen"
  !insertmacro Vorgabe $Port "Port"
  !insertmacro Vorgabe $Zertifikat "Zertifikat"
  !insertmacro Vorgabe $Schluessel "Schluessel"
  !insertmacro Vorgabe $Email "Email"
  !insertmacro Vorgabe $Proxys "Proxys"
  StrCpy $Vertrauen "1"

  ${GetParameters} $R9
  !insertmacro Angabe $Art "HTTPS"
  !insertmacro Angabe $Namen "NAMEN"
  !insertmacro Angabe $Port "PORT"
  !insertmacro Angabe $Zertifikat "ZERTIFIKAT"
  !insertmacro Angabe $Schluessel "SCHLUESSEL"
  !insertmacro Angabe $Email "EMAIL"
  !insertmacro Angabe $Proxys "PROXYS"
  !insertmacro Angabe $Vertrauen "VERTRAUEN"

  ${If} $Art == ""
    StrCpy $Art "intern"
  ${EndIf}
  ${If} $Namen == ""
    ; Rechnername, in einer Domäne zusätzlich mit vollem Namen
    ReadRegStr $0 HKLM "SYSTEM\CurrentControlSet\Services\Tcpip\Parameters" "Hostname"
    ReadRegStr $1 HKLM "SYSTEM\CurrentControlSet\Services\Tcpip\Parameters" "Domain"
    StrCpy $Namen $0
    ${If} $1 != ""
      StrCpy $Namen "$0 $0.$1"
    ${EndIf}
  ${EndIf}
  ${If} ${Silent}
    Call Pruefen
    Pop $0
    ${If} $0 != ""
      SetErrorLevel 1
      Quit
    ${EndIf}
  ${EndIf}
FunctionEnd

; Eingaben als Argumente für abiplaner-server.exe → $R0
Function Argumente
  StrCpy $R0 '"--https=$Art" "--namen=$Namen" "--port=$Port"'
  ${If} $Art == "eigen"
    StrCpy $R0 '$R0 "--zertifikat=$Zertifikat" "--schluessel=$Schluessel"'
  ${ElseIf} $Art == "letsencrypt"
    StrCpy $R0 '$R0 "--email=$Email"'
  ${ElseIf} $Art == "proxy"
    StrCpy $R0 '$R0 "--proxys=$Proxys"'
  ${EndIf}
FunctionEnd

; Legt die Fehlermeldung auf den Stapel, leer = alles in Ordnung.
Function Pruefen
  Call Argumente
  Delete "$PLUGINSDIR\pruefung.ini"
  nsExec::Exec '"$PLUGINSDIR\abiplaner-server.exe" pruefen $R0 "--ergebnis=$PLUGINSDIR\pruefung.ini"'
  Pop $0
  ${If} $0 == "0"
    Push ""
  ${Else}
    ReadINIStr $1 "$PLUGINSDIR\pruefung.ini" "Abiplaner" "Fehler"
    ${If} $1 == ""
      StrCpy $1 "Die Eingaben ließen sich nicht prüfen (Fehler $0)."
    ${EndIf}
    Push $1
  ${EndIf}
FunctionEnd

; --- Seite 1: Name, Verschlüsselung, Port -----------------------------------

Function SeiteNetz
  !insertmacro MUI_HEADER_TEXT "Adresse und Verschlüsselung" "Unter welchem Namen erreichen die Rechner der Schule den Server?"
  nsDialogs::Create 1018
  Pop $0

  ${NSD_CreateLabel} 0 0 100% 18u "Rechnername; mehrere mit Leerzeichen trennen. Der erste ist die Adresse, mit der alle arbeiten."
  Pop $0
  ${NSD_CreateText} 0 19u 100% 12u "$Namen"
  Pop $hNamen

  ${NSD_CreateLabel} 0 38u 100% 9u "Verschlüsselung (HTTPS)"
  Pop $0
  ${NSD_CreateDropList} 0 48u 100% 80u ""
  Pop $hArt
  ${NSD_CB_AddString} $hArt "Selbst erzeugtes Zertifikat (empfohlen im Schulnetz)"
  ${NSD_CB_AddString} $hArt "Eigenes Zertifikat der Schule"
  ${NSD_CB_AddString} $hArt "Let’s Encrypt (Server ist aus dem Internet erreichbar)"
  ${NSD_CB_AddString} $hArt "Ein HTTPS-Proxy der Schule steht davor"
  ${NSD_CB_AddString} $hArt "Keine Verschlüsselung (nur zum Testen)"
  ${Select} $Art
    ${Case} "eigen"
      StrCpy $0 1
    ${Case} "letsencrypt"
      StrCpy $0 2
    ${Case} "proxy"
      StrCpy $0 3
    ${Case} "aus"
      StrCpy $0 4
    ${CaseElse}
      StrCpy $0 0
  ${EndSelect}
  SendMessage $hArt ${CB_SETCURSEL} $0 0
  ${NSD_OnChange} $hArt ArtGewechselt

  ${NSD_CreateLabel} 0 66u 100% 34u ""
  Pop $hHinweis
  ${NSD_CreateLabel} 0 105u 30u 10u "Port"
  Pop $0
  ${NSD_CreateNumber} 32u 103u 40u 12u "$Port"
  Pop $hPort
  ${NSD_CreateLabel} 78u 105u 220u 10u "leer = üblicher Port (443, ohne Verschlüsselung 8080)"
  Pop $0
  Call HinweisZeigen
  nsDialogs::Show
FunctionEnd

Function ArtGewechselt
  Pop $0
  ; Der Port gehörte zur vorigen Art.
  ${NSD_SetText} $hPort ""
  Call HinweisZeigen
FunctionEnd

Function ArtLesen
  SendMessage $hArt ${CB_GETCURSEL} 0 0 $0
  ${Select} $0
    ${Case} 1
      StrCpy $Art "eigen"
    ${Case} 2
      StrCpy $Art "letsencrypt"
    ${Case} 3
      StrCpy $Art "proxy"
    ${Case} 4
      StrCpy $Art "aus"
    ${CaseElse}
      StrCpy $Art "intern"
  ${EndSelect}
FunctionEnd

Function HinweisZeigen
  Call ArtLesen
  ${Select} $Art
    ${Case} "intern"
      StrCpy $0 "Der Server stellt sich sein Zertifikat selbst aus. Damit die Browser es annehmen, verteilen Sie das Stammzertifikat einmal an die Rechner der Schule, zum Beispiel per Gruppenrichtlinie."
    ${Case} "eigen"
      StrCpy $0 "Zertifikat und Schlüssel (PEM-Dateien) wählen Sie auf der nächsten Seite."
    ${Case} "letsencrypt"
      StrCpy $0 "Nur mit einem öffentlichen Namen, der aus dem Internet auf diesen Server zeigt; die Ports 80 und 443 müssen von außen offen sein."
    ${Case} "proxy"
      StrCpy $0 "Der Abiplaner spricht dann nur mit dem Proxy. Als Rechnername gehört hier der Name hinein, den die Benutzer eingeben."
    ${CaseElse}
      StrCpy $0 "Achtung: Namen und Passwörter gehen dann unverschlüsselt durchs Netz. Nur für einen Test ohne echte Daten."
  ${EndSelect}
  ${NSD_SetText} $hHinweis $0
FunctionEnd

Function SeiteNetzFertig
  Call ArtLesen
  ${NSD_GetText} $hNamen $Namen
  ${NSD_GetText} $hPort $Port
  ${If} $Art == "intern"
  ${OrIf} $Art == "aus"
    Call PruefenOderBleiben
  ${EndIf}
FunctionEnd

Function PruefenOderBleiben
  Call Pruefen
  Pop $0
  ${If} $0 != ""
    MessageBox MB_ICONEXCLAMATION "$0"
    Abort
  ${EndIf}
FunctionEnd

; --- Seite 2: was die gewählte Art noch braucht ------------------------------

Function SeiteDetails
  ${If} $Art == "aus"
    Abort
  ${EndIf}
  !insertmacro MUI_HEADER_TEXT "Verschlüsselung" "Angaben zur gewählten Art"
  nsDialogs::Create 1018
  Pop $0
  ${Select} $Art
    ${Case} "eigen"
      ${NSD_CreateLabel} 0 0 100% 18u "Zertifikat (PEM, mit Zwischenzertifikaten). Die Dateien werden in den geschützten Datenordner kopiert."
      Pop $0
      ${NSD_CreateText} 0 20u 78% 12u "$Zertifikat"
      Pop $hA
      ${NSD_CreateButton} 80% 19u 20% 14u "Wählen …"
      Pop $0
      ${NSD_OnClick} $0 ZertifikatWaehlen
      ${NSD_CreateLabel} 0 42u 100% 10u "Privater Schlüssel (PEM, ohne Kennwort)"
      Pop $0
      ${NSD_CreateText} 0 53u 78% 12u "$Schluessel"
      Pop $hB
      ${NSD_CreateButton} 80% 52u 20% 14u "Wählen …"
      Pop $0
      ${NSD_OnClick} $0 SchluesselWaehlen
    ${Case} "letsencrypt"
      ${NSD_CreateLabel} 0 0 100% 18u "E-Mail-Adresse für Let’s Encrypt (freiwillig). Mit der Installation nehmen Sie die Nutzungsbedingungen von Let’s Encrypt an (letsencrypt.org)."
      Pop $0
      ${NSD_CreateText} 0 20u 100% 12u "$Email"
      Pop $hA
    ${Case} "proxy"
      ${NSD_CreateLabel} 0 0 100% 27u "IP-Adresse des Proxys (mehrere mit Leerzeichen trennen). Nur seinen Angaben über den Absender glaubt der Abiplaner."
      Pop $0
      ${NSD_CreateText} 0 30u 100% 12u "$Proxys"
      Pop $hA
    ${CaseElse}
      ${NSD_CreateCheckbox} 0 0 100% 12u "Dem Zertifikat auf diesem Rechner vertrauen (empfohlen)"
      Pop $hA
      ${If} $Vertrauen == "1"
        ${NSD_Check} $hA
      ${EndIf}
      ${NSD_CreateLabel} 0 18u 100% 60u "Sonst warnt der Browser auch hier auf dem Server. Das Stammzertifikat gilt nur für die eingegebenen Namen. Für die übrigen Rechner liegt es nach der Installation im Programmordner: abiplaner-ca.crt."
      Pop $0
  ${EndSelect}
  nsDialogs::Show
FunctionEnd

Function ZertifikatWaehlen
  Pop $0
  nsDialogs::SelectFileDialog open "" "Zertifikate (*.crt;*.pem;*.cer)|*.crt;*.pem;*.cer|Alle Dateien|*.*"
  Pop $0
  ${If} $0 != ""
    ${NSD_SetText} $hA $0
  ${EndIf}
FunctionEnd

Function SchluesselWaehlen
  Pop $0
  nsDialogs::SelectFileDialog open "" "Schlüssel (*.key;*.pem)|*.key;*.pem|Alle Dateien|*.*"
  Pop $0
  ${If} $0 != ""
    ${NSD_SetText} $hB $0
  ${EndIf}
FunctionEnd

Function SeiteDetailsFertig
  ${Select} $Art
    ${Case} "eigen"
      ${NSD_GetText} $hA $Zertifikat
      ${NSD_GetText} $hB $Schluessel
    ${Case} "letsencrypt"
      ${NSD_GetText} $hA $Email
    ${Case} "proxy"
      ${NSD_GetText} $hA $Proxys
    ${CaseElse}
      ${NSD_GetState} $hA $0
      StrCpy $Vertrauen "0"
      ${If} $0 == ${BST_CHECKED}
        StrCpy $Vertrauen "1"
      ${EndIf}
  ${EndSelect}
  Call PruefenOderBleiben
FunctionEnd

; --- Installation ------------------------------------------------------------

Section "Abiplaner-Server"
  StrCpy $Fehlgeschlagen ""
  DetailPrint "Ein laufender Abiplaner-Server wird angehalten ..."
  nsExec::ExecToLog '"$PLUGINSDIR\abiplaner-server.exe" anhalten'
  Pop $0
  ${If} $0 != "0"
    StrCpy $Fehlgeschlagen "Der laufende Abiplaner-Server lässt sich nicht anhalten. Es wurde nichts verändert."
    Goto fehler
  ${EndIf}

  ; Reste der vorigen Version entfernen; die Daten liegen nicht hier.
  RMDir /r "$INSTDIR\app"
  RMDir /r "$INSTDIR\laufzeit"
  SetOutPath "$INSTDIR"
  ClearErrors
  File "/oname=abiplaner-server.exe" "${EXE}"
  File "Caddyfile"
  File "/oname=abiplaner.ico" "..\src-tauri\icons\icon.ico"
  SetOutPath "$INSTDIR\app"
  File /r "${BUILD}\app\*.*"
  SetOutPath "$INSTDIR\laufzeit"
  File /r "${BUILD}\laufzeit\*.*"
  SetOutPath "$INSTDIR"
  ${If} ${Errors}
    StrCpy $Fehlgeschlagen "Nicht alle Dateien ließen sich kopieren. Bitte den Rechner neu starten und die Installation wiederholen."
    Goto fehler
  ${EndIf}

  WriteUninstaller "$INSTDIR\deinstallieren.exe"
  WriteRegStr HKLM "${REG}" "DisplayName" "Abiplaner-Server"
  WriteRegStr HKLM "${REG}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "${REG}" "DisplayIcon" "$INSTDIR\abiplaner.ico"
  WriteRegStr HKLM "${REG}" "Publisher" "Abiplaner"
  WriteRegStr HKLM "${REG}" "URLInfoAbout" "https://abiplaner-bayern.de"
  WriteRegStr HKLM "${REG}" "UninstallString" '"$INSTDIR\deinstallieren.exe"'
  WriteRegStr HKLM "${REG}" "QuietUninstallString" '"$INSTDIR\deinstallieren.exe" /S'
  WriteRegDWORD HKLM "${REG}" "NoModify" 1
  WriteRegDWORD HKLM "${REG}" "NoRepair" 1
  ${GetSize} "$INSTDIR" "/S=0K" $0 $1 $2
  WriteRegDWORD HKLM "${REG}" "EstimatedSize" $0

  CreateDirectory "${MENUE}"
  CreateShortcut "${MENUE}\Status und Einrichtungscode.lnk" "$INSTDIR\abiplaner-server.exe" "status --warten" "$INSTDIR\abiplaner.ico"
  !insertmacro AlsAdministrator "${MENUE}\Status und Einrichtungscode.lnk"
  CreateShortcut "${MENUE}\Passwort neu setzen.lnk" "$INSTDIR\abiplaner-server.exe" "passwort --warten" "$INSTDIR\abiplaner.ico"
  !insertmacro AlsAdministrator "${MENUE}\Passwort neu setzen.lnk"

  Call Argumente
  Delete "$PLUGINSDIR\ergebnis.ini"
  nsExec::ExecToLog '"$INSTDIR\abiplaner-server.exe" einrichten $R0 "--vertrauen=$Vertrauen" "--ergebnis=$PLUGINSDIR\ergebnis.ini"'
  Pop $0
  ${If} $0 != "0"
    ReadINIStr $Fehlgeschlagen "$PLUGINSDIR\ergebnis.ini" "Abiplaner" "Fehler"
    ${If} $Fehlgeschlagen == ""
      StrCpy $Fehlgeschlagen "Der Dienst ließ sich nicht einrichten (Fehler $0)."
    ${EndIf}
    Goto fehler
  ${EndIf}
  ReadINIStr $Adresse "$PLUGINSDIR\ergebnis.ini" "Abiplaner" "Adresse"
  ReadINIStr $Code "$PLUGINSDIR\ergebnis.ini" "Abiplaner" "Code"
  ReadINIStr $Netz "$PLUGINSDIR\ergebnis.ini" "Abiplaner" "Netz"

  WriteINIStr "${MENUE}\Abiplaner öffnen.url" "InternetShortcut" "URL" "$Adresse"
  WriteINIStr "$DESKTOP\Abiplaner (Schulserver).url" "InternetShortcut" "URL" "$Adresse"
  Goto fertig

fehler:
  DetailPrint "$Fehlgeschlagen"
  SetErrorLevel 1
  MessageBox MB_ICONSTOP "$Fehlgeschlagen" /SD IDOK
fertig:
SectionEnd

; --- Letzte Seite ------------------------------------------------------------

Function SeiteFertig
  ${If} $Fehlgeschlagen != ""
    !insertmacro MUI_HEADER_TEXT "Nicht fertig" "Der Abiplaner-Server läuft noch nicht."
  ${Else}
    !insertmacro MUI_HEADER_TEXT "Der Abiplaner-Server läuft" "Er startet ab jetzt mit dem Rechner, auch ohne Anmeldung."
  ${EndIf}
  nsDialogs::Create 1018
  Pop $0
  ${If} $Fehlgeschlagen != ""
    ${NSD_CreateLabel} 0 0 100% 60u "$Fehlgeschlagen"
    Pop $0
    ${NSD_CreateLabel} 0 65u 100% 30u "Nach der Korrektur starten Sie dieses Installationsprogramm einfach noch einmal. Vorhandene Daten bleiben erhalten."
    Pop $0
  ${Else}
    ${NSD_CreateLabel} 0 0 60u 10u "Adresse"
    Pop $0
    ${NSD_CreateText} 62u 0 200u 12u "$Adresse"
    Pop $0
    SendMessage $0 ${EM_SETREADONLY} 1 0
    ${If} $Code != ""
      ${NSD_CreateLabel} 0 18u 60u 10u "Einrichtungscode"
      Pop $0
      ${NSD_CreateText} 62u 17u 100u 12u "$Code"
      Pop $0
      SendMessage $0 ${EM_SETREADONLY} 1 0
      ${NSD_CreateLabel} 0 34u 100% 27u "Bitte notieren: Der Assistent im Browser fragt danach, wenn Sie die Schule anlegen. Sie finden ihn später auch hier: Start → Alle Apps → Abiplaner-Server → „Status und Einrichtungscode“."
      Pop $0
    ${Else}
      ${NSD_CreateLabel} 0 34u 100% 27u "Zustand und Passwort-Hilfe finden Sie hier: Start → Alle Apps → Abiplaner-Server."
      Pop $0
    ${EndIf}
    ${If} $Art == "intern"
      ${NSD_CreateLabel} 0 66u 100% 36u "Stammzertifikat für die übrigen Rechner:$\r$\n$INSTDIR\abiplaner-ca.crt$\r$\nAnleitung: abiplaner-bayern.de/schulserver"
      Pop $0
    ${EndIf}
    ${If} $Netz != ""
      ${NSD_CreateLabel} 0 103u 100% 37u "Achtung: Andere Rechner erreichen den Server noch nicht. Windows stuft das Netz „$Netz“ als öffentlich ein. Umstellen: Windows-Einstellungen → Netzwerk und Internet → Eigenschaften der Verbindung → „Privates Netzwerk“."
      Pop $0
      SetCtlColors $0 0xB00000 transparent
    ${EndIf}
  ${EndIf}
  GetDlgItem $0 $HWNDPARENT 1
  SendMessage $0 ${WM_SETTEXT} 0 "STR:Fertig stellen"
  nsDialogs::Show
FunctionEnd

; --- Deinstallation ----------------------------------------------------------

Function un.onInit
  SetRegView 64
  SetShellVarContext all
FunctionEnd

Section "Uninstall"
  ${IfNot} ${FileExists} "$INSTDIR\abiplaner-server.exe"
    MessageBox MB_ICONSTOP "In diesem Ordner liegt kein Abiplaner-Server: $INSTDIR" /SD IDOK
    Abort
  ${EndIf}

  StrCpy $R1 ""
  ; Vorgabe und ohne Fenster: behalten.
  MessageBox MB_YESNO|MB_ICONQUESTION|MB_DEFBUTTON1 "Sollen die Daten der Schule erhalten bleiben?$\r$\n$\r$\nDatenbank und Sicherungen liegen in C:\ProgramData\Abiplaner-Server. Bei einer neuen Installation sind sie dann wieder da.$\r$\n$\r$\nJa = behalten    Nein = löschen" /SD IDYES IDYES behalten
  MessageBox MB_YESNO|MB_ICONEXCLAMATION|MB_DEFBUTTON2 "Wirklich ALLE Daten und Sicherungen des Abiplaners auf diesem Server löschen? Das lässt sich nicht rückgängig machen." /SD IDNO IDNO behalten
  StrCpy $R1 "--mit-daten"
behalten:

  nsExec::ExecToLog '"$INSTDIR\abiplaner-server.exe" entfernen $R1'
  Pop $0
  ${If} $0 != "0"
    MessageBox MB_ICONSTOP "Der Dienst ließ sich nicht entfernen. Bitte den Rechner neu starten und es noch einmal versuchen." /SD IDOK
    SetErrorLevel 1
    Abort
  ${EndIf}

  RMDir /r "${MENUE}"
  Delete "$DESKTOP\Abiplaner (Schulserver).url"
  RMDir /r "$INSTDIR\app"
  RMDir /r "$INSTDIR\laufzeit"
  Delete "$INSTDIR\abiplaner-server.exe"
  Delete "$INSTDIR\Caddyfile"
  Delete "$INSTDIR\abiplaner.ico"
  Delete "$INSTDIR\abiplaner-ca.crt"
  Delete "$INSTDIR\deinstallieren.exe"
  RMDir "$INSTDIR"
  DeleteRegKey HKLM "${REG}"
SectionEnd
