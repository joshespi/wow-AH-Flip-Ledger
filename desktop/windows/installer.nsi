; Per-user installer: no admin prompt, nothing outside the user's own folders and HKCU.
; Built by scripts/build-desktop.sh, which passes VERSION and WEBVIEW2 (the bootstrapper's path).
Unicode true
RequestExecutionLevel user
ManifestDPIAware true

!include "MUI2.nsh"
!include "LogicLib.nsh"
!include "WinVer.nsh"
!include "x64.nsh"

!define NAME "WoW Flip Ledger"
!define EXE "WoWFlipLedger.exe"
!define UNINST "Software\Microsoft\Windows\CurrentVersion\Uninstall\WoWFlipLedger"
!define WEBVIEW2_CLIENT "Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}"

Name "${NAME}"
OutFile "..\dist\WoWFlipLedger-Setup-${VERSION}.exe"
InstallDir "$LOCALAPPDATA\Programs\${NAME}"

VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "${NAME}"
VIAddVersionKey "FileDescription" "${NAME} Setup"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" ""

!define MUI_ICON "..\icon.ico"
!define MUI_UNICON "..\icon.ico"
!define MUI_FINISHPAGE_RUN "$INSTDIR\${EXE}"
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

!macro AskToQuit
    MessageBox MB_RETRYCANCEL|MB_ICONEXCLAMATION \
        "${NAME} is running. Right-click its icon near the clock, choose Quit, then click Retry." \
        /SD IDCANCEL IDRETRY +2
    Abort
!macroend

; A running app locks its exe: ask for it to be closed instead of leaving half an install behind.
!macro RemoveExe
    ${Do}
        ClearErrors
        Delete "$INSTDIR\${EXE}"
        ${IfNot} ${Errors}
            ${ExitDo}
        ${EndIf}
        !insertmacro AskToQuit
    ${Loop}
!macroend

Function .onInit
    ${IfNot} ${AtLeastWin10}
    ${OrIfNot} ${RunningX64}
        MessageBox MB_OK|MB_ICONSTOP "${NAME} needs 64-bit Windows 10 or later." /SD IDOK
        Abort
    ${EndIf}
FunctionEnd

Section
    SetShellVarContext current
    SetRegView 64
    !insertmacro RemoveExe

    ; Per machine, then per user. "0.0.0.0" is what an uninstalled runtime leaves behind.
    ReadRegStr $0 HKLM "SOFTWARE\WOW6432Node\${WEBVIEW2_CLIENT}" "pv"
    ${If} $0 == ""
    ${OrIf} $0 == "0.0.0.0"
        ReadRegStr $0 HKCU "Software\${WEBVIEW2_CLIENT}" "pv"
    ${EndIf}
    ${If} $0 == ""
    ${OrIf} $0 == "0.0.0.0"
        DetailPrint "Installing Microsoft WebView2"
        InitPluginsDir
        File "/oname=$PLUGINSDIR\webview2.exe" "${WEBVIEW2}"
        ExecWait '"$PLUGINSDIR\webview2.exe" /silent /install' $1
        ${If} $1 != 0
            MessageBox MB_OK|MB_ICONEXCLAMATION \
                "Microsoft WebView2 could not be installed (code $1). ${NAME} needs it to show its window." /SD IDOK
        ${EndIf}
    ${EndIf}

    SetOutPath "$INSTDIR"
    File "..\dist\${EXE}"
    CreateShortcut "$SMPROGRAMS\${NAME}.lnk" "$INSTDIR\${EXE}"

    WriteUninstaller "$INSTDIR\uninstall.exe"
    WriteRegStr HKCU "${UNINST}" "DisplayName" "${NAME}"
    WriteRegStr HKCU "${UNINST}" "DisplayVersion" "${VERSION}"
    WriteRegStr HKCU "${UNINST}" "DisplayIcon" "$INSTDIR\${EXE}"
    WriteRegStr HKCU "${UNINST}" "Publisher" "${NAME}"
    WriteRegStr HKCU "${UNINST}" "InstallLocation" "$INSTDIR"
    WriteRegStr HKCU "${UNINST}" "UninstallString" '"$INSTDIR\uninstall.exe"'
    WriteRegStr HKCU "${UNINST}" "QuietUninstallString" '"$INSTDIR\uninstall.exe" /S'
    WriteRegDWORD HKCU "${UNINST}" "NoModify" 1
    WriteRegDWORD HKCU "${UNINST}" "NoRepair" 1
SectionEnd

Section "Uninstall"
    SetShellVarContext current
    SetRegView 64

    ; Not while the app runs: it would put back what --cleanup takes out.
    ${If} ${FileExists} "$INSTDIR\${EXE}"
        ${Do}
            ClearErrors
            FileOpen $0 "$INSTDIR\${EXE}" a
            ${IfNot} ${Errors}
                FileClose $0
                ${ExitDo}
            ${EndIf}
            !insertmacro AskToQuit
        ${Loop}
        ; Takes the WowFlipLedger_Sync addon out of the game and disconnects this PC on the site.
        ExecWait '"$INSTDIR\${EXE}" --cleanup'
    ${EndIf}
    !insertmacro RemoveExe

    ; autostartID in main.go. The second key is where Windows keeps its own on/off for it.
    DeleteRegValue HKCU "Software\Microsoft\Windows\CurrentVersion\Run" "WoWFlipLedger"
    DeleteRegValue HKCU "Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\Run" "WoWFlipLedger"
    DeleteRegKey HKCU "${UNINST}"

    Delete "$SMPROGRAMS\${NAME}.lnk"
    Delete "$INSTDIR\uninstall.exe"
    RMDir "$INSTDIR"
    RMDir /r "$LOCALAPPDATA\${NAME}"
SectionEnd
