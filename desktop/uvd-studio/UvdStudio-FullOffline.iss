; FinAI UVD V4.1 VD-SP04 — FULL OFFLINE unsigned development installer.
; Bundles MicrosoftEdgeWebView2RuntimeInstallerX64.exe for clean offline Windows devices.
#define AppName "FinAI UVD Studio V4.1 RC03.1 (FULL OFFLINE - unsigned dev)"
#define AppVersion "4.1.0-rc03.1"
#define AppExe "FinAI.UvdStudio.exe"

[Setup]
AppId={{2C94C13F-7A11-4F31-9B10-4A8D3C25E102}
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
OutputBaseFilename=FinAI-UVD-Studio-RC03.1-FULL-OFFLINE-win-x64-unsigned
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
CloseApplications=yes
RestartApplications=no

[Files]
Source: "..\..\dist\uvd-studio\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "..\..\buildtools\MicrosoftEdgeWebView2RuntimeInstallerX64.exe"; DestDir: "{tmp}"; Flags: deleteafterinstall

[Icons]
Name: "{autoprograms}\FinAI UVD Studio"; Filename: "{app}\{#AppExe}"

[Run]
Filename: "{tmp}\MicrosoftEdgeWebView2RuntimeInstallerX64.exe"; Parameters: "/silent /install"; Flags: runhidden waituntilterminated; Check: NeedsWebView2
Filename: "{app}\{#AppExe}"; Description: "Zaženi FinAI UVD Studio (FULL OFFLINE, razvojna izdaja)"; Flags: nowait postinstall skipifsilent

[Code]
function NeedsWebView2(): Boolean;
var
  Version: String;
  UserInstalled, MachineInstalled: Boolean;
begin
  UserInstalled := RegQueryStringValue(HKCU,
    'Software\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
    'pv', Version) and (Version <> '') and (Version <> '0.0.0.0');
  MachineInstalled := RegQueryStringValue(HKLM,
    'SOFTWARE\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
    'pv', Version) and (Version <> '') and (Version <> '0.0.0.0');
  Result := not (UserInstalled or MachineInstalled);
end;
