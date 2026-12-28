; EchoLedger's installer hooks (tauri.windows.conf.json, bundle.windows.nsis.installerHooks).

; Before anything is installed or removed: EchoLedger is closed, also on Windows 11 on Arm.
!include "${__FILEDIR__}\close-first.nsh"

; Uninstalling removes what EchoLedger added to Open with (FIX-12, taskbar.rs open_with_values) and to the right-click
; menu, so Explorer never lists a dead entry: its ProgID, its name under each audio type's OpenWithProgids, and its verb.
; Only EchoLedger's own value is removed from a type's key; the key and the other apps' entries in it stay. The installed
; app writes them again at its next start (an update that runs this changes nothing for long). This user's (HKCU), as
; the app and the installer are.
!macro NSIS_HOOK_POSTUNINSTALL
  DeleteRegKey HKCU "Software\Classes\EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.m4a\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.mp3\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.wav\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.aac\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.ogg\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.opus\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.amr\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.flac\OpenWithProgids" "EchoLedger.Audio"
  DeleteRegValue HKCU "Software\Classes\.webm\OpenWithProgids" "EchoLedger.Audio"
  ; "Transcribe with EchoLedger" in Explorer's classic right-click menu (FIX-12 S4, taskbar.rs context_menu_values): only
  ; EchoLedger's own verb under each type's SystemFileAssociations; the type's key and other apps' verbs stay.
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.opus\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.ogg\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.oga\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.mp3\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.m4a\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.aac\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.wav\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.flac\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.amr\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.mp4\shell\EchoLedger.Transcribe"
  DeleteRegKey HKCU "Software\Classes\SystemFileAssociations\.webm\shell\EchoLedger.Transcribe"
  ; SHCNE_ASSOCCHANGED, SHCNF_IDLIST: Explorer reads the associations again.
  System::Call 'shell32::SHChangeNotify(i 0x08000000, i 0, p 0, p 0)'
!macroend
