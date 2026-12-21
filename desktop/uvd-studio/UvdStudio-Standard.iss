; FinAI UVD V4.1 VD-SP04 — STANDARD unsigned development installer.
; Uses existing Microsoft Edge WebView2 Runtime if already present on the Windows machine.
#define AppName "FinAI UVD Studio V4.1 RC03.1 (STANDARD - unsigned dev)"
#define AppVersion "4.1.0-rc03.1"
#define AppExe "FinAI.UvdStudio.exe"

[Setup]
AppId={{8E5F1A1B-6C21-4D88-90A2-6D3D4E91E201}
AppName={#AppName}
AppVersion={#AppVersion}
AppPublisher=FinAI / e-integrator.si
DefaultDirName={localappdata}\Programs\FinAI-UVD-Studio
DefaultGroupName=FinAI UVD Studio
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
DisableProgramGroupPage=yes
OutputDir=..\..\dist\uvd-installer
OutputBaseFilename=FinAI-UVD-Studio-RC03.1-STANDARD-win-x64-unsigned
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
CloseApplications=yes
RestartApplications=no

[Files]
Source: "..\..\dist\uvd-studio\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{autoprograms}\FinAI UVD Studio"; Filename: "{app}\{#AppExe}"

[Run]
Filename: "{app}\{#AppExe}"; Description: "Zaženi FinAI UVD Studio (STANDARD, razvojna izdaja)"; Flags: nowait postinstall skipifsilent
