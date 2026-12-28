; EchoLedger is closed before Tauri's setup and uninstaller look at it (MX-96). hooks.nsh includes this for EchoLedger, and
; EchoLedger Test has it alone (tauri.test.conf.json).
;
; Tauri asks Windows' Restart Manager who holds the program's file, has ALL of them closed, and gives up when one of them
; cannot be: without a word when it runs silently. On Windows 11 on Arm one never can: XtaCache, Windows' own service that
; keeps the translated code of x64 programs, holds the file while the program runs. EchoLedger was then closed, and nothing
; was removed or updated.
;
; So whoever is no service is closed here first, in the way Tauri does it (Restart Manager: EchoLedger keeps a running
; recording before it ends, app_life.rs) and after the same question, and then the service is given time to let go by
; itself. It is never closed. Tauri's own check comes right after this and finds nobody, or says what it always said.

!define HOLDERS_MOST 64
; RM_PROCESS_INFO: the process (its number and when it started, 12 bytes), its name (512), its service (128), then what it is,
; its status, its session and whether it can be started again (4 each).
!define HOLDER_SIZE 668
!define HOLDER_KIND_AT 652
!define /math HOLDERS_BYTES ${HOLDERS_MOST} * ${HOLDER_SIZE}
!define LETS_GO_WITHIN 30000

!macro CLOSE_FIRST
  StrCpy $R5 0 ; 1 when the person was asked
  StrCpy $R6 0 ; how long this waited, in ms
  System::Alloc ${HOLDERS_BYTES}
  Pop $R4
  ${DoWhile} $R4 P<> 0
    ; Who holds the program now.
    !insertmacro RestartManager_StartSession $R8
    ${If} $R8 == ""
      ${Break}
    ${EndIf}
    !insertmacro RestartManager_RegisterFile $R8 "$INSTDIR\${MAINBINARYNAME}.exe"
    System::Call 'RSTRTMGR::RmGetList(i R8, *i .r1, *i ${HOLDERS_MOST} r2, p R4, *i .r3) i .r0'
    !insertmacro RestartManager_EndSession $R8
    ${If} $0 <> 0
    ${OrIf} $2 = 0
      ${Break}
    ${EndIf}

    ; Those that are no service, in a session of their own: that one closes nobody else.
    !insertmacro RestartManager_StartSession $R9
    ${If} $R9 == ""
      ${Break}
    ${EndIf}
    StrCpy $R7 0
    IntOp $2 $2 - 1
    ${ForEach} $3 0 $2 + 1
      IntOp $0 $3 * ${HOLDER_SIZE}
      IntPtrOp $0 $0 + $R4
      IntPtrOp $1 $0 + ${HOLDER_KIND_AT}
      System::Call '*$1(i .r1)'
      ${If} $1 <> ${RmService}
        System::Call 'RSTRTMGR::RmRegisterResources(i R9, i 0, p 0, i 1, p r0, i 0, p 0) i .r1'
        ${IfThen} $1 = 0 ${|} StrCpy $R7 1 ${|}
      ${EndIf}
    ${Next}
    ${If} $R7 = 1
      ${IfNot} ${Silent}
      ${AndIf} $PassiveMode <> 1
      ${AndIf} $R5 = 0
        nsis_tauri_utils::StrReplace "$(appRunningOkKill)" "{{product_name}}" "${PRODUCTNAME}"
        Pop $0
        ${If} ${Cmd} `MessageBox MB_OKCANCEL $0 IDCANCEL`
          !insertmacro RestartManager_EndSession $R9
          System::Free $R4
          nsis_tauri_utils::StrReplace "$(appRunning)" "{{product_name}}" "${PRODUCTNAME}"
          Pop $0
          Abort $0
        ${EndIf}
        StrCpy $R5 1
      ${EndIf}
      System::Call 'RSTRTMGR::RmGetList(i R9, *i .r1, *i 0, p 0, *i .r3) i .r0'
      System::Call 'RSTRTMGR::RmShutdown(i R9, i ${RmForceShutdown}, p 0) i .r0'
    ${Else}
      StrCpy $0 0
    ${EndIf}
    !insertmacro RestartManager_EndSession $R9
    ; It could not be closed, or the service still holds on: Tauri's check says so.
    ${If} $0 <> 0
    ${OrIf} $R6 >= ${LETS_GO_WITHIN}
      ${Break}
    ${EndIf}
    Sleep 250
    IntOp $R6 $R6 + 250
  ${Loop}
  System::Free $R4
!macroend

!macro NSIS_HOOK_PREINSTALL
  !insertmacro CLOSE_FIRST
!macroend

!macro NSIS_HOOK_PREUNINSTALL
  !insertmacro CLOSE_FIRST
!macroend
