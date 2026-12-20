Unicode true
!define APPNAME "GIS Торги"
!define APPNAME_EN "GIS Torgi"
!define VERSION "1.0.0"
!define APPEXE "gis-torgi.exe"

Name "${APPNAME}"
OutFile "..\release\GIS-Torgi-Setup-${VERSION}-win-x64.exe"
InstallDir "$PROGRAMFILES64\${APPNAME_EN}"
InstallDirRegKey HKLM "Software\GIS Torgi" "InstallDir"
RequestExecutionLevel admin
SetCompressor /SOLID lzma

Page directory
Page instfiles
UninstPage uninstConfirm
UninstPage instfiles

Section "Install"
  SectionIn RO
  SetOutPath "$INSTDIR"
  File /r "..\release\gis-torgi-windows-x64\*.*"
  CreateDirectory "$SMPROGRAMS\${APPNAME}"
  CreateShortcut "$SMPROGRAMS\${APPNAME}\${APPNAME}.lnk" "$INSTDIR\${APPEXE}"
  CreateShortcut "$SMPROGRAMS\${APPNAME}\Uninstall.lnk" "$INSTDIR\uninstall.exe"
  CreateShortcut "$DESKTOP\${APPNAME}.lnk" "$INSTDIR\${APPEXE}"
  WriteUninstaller "$INSTDIR\uninstall.exe"
  WriteRegStr HKLM "Software\GIS Torgi" "InstallDir" "$INSTDIR"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "DisplayName" "${APPNAME}"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "Publisher" "GIS Torgi"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "UninstallString" '"$INSTDIR\uninstall.exe"'
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "DisplayIcon" "$INSTDIR\${APPEXE}"
  WriteRegDWORD HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "NoModify" 1
  WriteRegDWORD HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi" "NoRepair" 1
SectionEnd

Section "Uninstall"
  Delete "$DESKTOP\${APPNAME}.lnk"
  RMDir /r "$SMPROGRAMS\${APPNAME}"
  RMDir /r "$INSTDIR"
  DeleteRegKey HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\GIS Torgi"
  DeleteRegKey HKLM "Software\GIS Torgi"
SectionEnd
