# HRG Tracker: Windows Agent

A **visible** desktop time-tracking agent for the HRG HRD backend. Per 10-minute
interval it reports:

- active vs idle seconds (locked screen, paused, and "away" > 10 min are **not** counted),
- the **count** of keystrokes and mouse movements (numbers only),
- the most-used application (process name).

It never logs keystroke contents, passwords, or screenshots. The tray icon is
always visible; the employee can open the status window (today's totals), pause,
or quit at any time.

## Single exe, no installer (simplest)

`HrgTracker.exe` alone is enough. Give the same file to every employee:

1. Double-click `HrgTracker.exe`. If SmartScreen shows "Windows protected your PC",
   click **More info** then **Run anyway** (the exe is not code-signed yet).
2. Enter the **Server URL** and the employee's **Agent Token** (from the dashboard).
   The agent checks both against the server before continuing.
3. It copies itself to `%LOCALAPPDATA%\HrgTracker` (no admin rights), writes
   `appsettings.json` there, starts from there and registers autostart. The
   consent dialog follows; the tray icon then stays visible.

Opening the downloaded exe again later just starts the installed copy. To
remove: tray menu, untick autostart, quit, then delete `%LOCALAPPDATA%\HrgTracker`.

## Shared office computers (one PC, several people)

For a computer used in turns, add it in the dashboard (Pengaturan, Komputer
bersama) and install the agent with the **computer's token** instead of an
employee token. The agent then records for whoever checked in on the HRIS by
scanning the QR shown on that computer:

1. Tray menu **Tampilkan QR absen** opens the HRIS kiosk QR for this computer
   (the QR carries the computer's code).
2. The employee scans it with the HRIS app to check in. The HRIS tells the
   tracker server, and within about 15 seconds the tray shows
   "Tercatat sebagai <nama>".
3. Activity is recorded for that person until they check out, or until someone
   else checks in on the same computer. While nobody is checked in, nothing is stored.

## One-click installer

**GitHub Actions builds it for you** (no Windows machine needed):

1. Repo **Actions** tab → **Build Agent & Installer** → latest run.
2. Download the **`HrgTracker-Setup`** artifact (zip with `HrgTracker-Setup-<ver>.exe`).
3. Give the `.exe` to employees. Running it:
   - installs per-user to `%LOCALAPPDATA%\HrgTracker` (no admin rights),
   - asks for **Server URL** + **Agent Token** (validated; warns on plain `http://`),
   - registers autostart and launches the tray agent (consent dialog on first run).

**Silent / mass deployment** (Intune, GPO, login script), which also starts the agent:

```powershell
HrgTracker-Setup-0.2.0.exe /VERYSILENT /SERVER="https://hrd.perusahaan.co.id" /TOKEN="TOKEN_KARYAWAN"
```

- A silent install **without** a token aborts, unless a previous install's
  configuration exists.
- **Upgrades** keep the existing Server URL + token (run the new setup with no
  parameters); a running agent is stopped and restarted.
- **Uninstall** removes the exe, the token/config, the unsent queue and the
  autostart entry.

> Unsigned executables that use keyboard/mouse hooks may be flagged by
> SmartScreen/antivirus. For a company rollout, sign `HrgTracker.exe` and the
> setup with your code-signing certificate (add a `signtool` step to the workflow).

## Build locally (Windows)

```powershell
cd agent
dotnet publish HrgAgent.csproj -c Release -r win-x64 -p:PublishSingleFile=true -p:SelfContained=true -o dist
iscc /DMyAppVersion=0.2.0 installer\HrgTracker.iss     # needs Inno Setup 6
```

Compile check on Linux/macOS (won't run): `dotnet build -p:EnableWindowsTargeting=true`
(needs Microsoft's official .NET SDK, which includes the Windows Desktop SDK).

## Configuration

`appsettings.json` next to the exe (written by the installer):

```json
{
  "serverUrl": "https://hrd.perusahaan.co.id",
  "agentToken": "TOKEN_KARYAWAN",
  "reportIntervalSeconds": 600,
  "heartbeatSeconds": 60,
  "idleThresholdSeconds": 60,
  "awayThresholdSeconds": 600
}
```

`HRG_SERVER_URL` / `HRG_AGENT_TOKEN` environment variables override the file.
The employee's own choices (consent, autostart) live in `state.json` and are
never reset by upgrades.

## How it talks to the backend

| When | Request |
|------|---------|
| every 60 s (also while paused) | `POST /api/agent/heartbeat` → online / paused |
| every 10 min, on pause, lock, sleep, logoff, quit | `POST /api/agent/activity` → one interval |

Each interval has a `client_id`, so re-sends after a crash are de-duplicated by
the server. Unsent intervals are kept in `%LOCALAPPDATA%\HrgTracker\pending.json`
(written atomically) and retried; intervals the server rejects permanently (HTTP
4xx other than 401/408/429) are dropped instead of retried forever.

## Files

| File | Role |
|------|------|
| `Program.cs` | entry point, per-session single instance, token check, consent |
| `TrayApplicationContext.cs` | tray icon, 1 s loop, pause, lock/sleep/logoff handling, quit |
| `ActivityTracker.cs` | input hooks on a dedicated thread (counts only), active/idle/away timing, today's totals |
| `NativeMethods.cs` | P/Invoke (no key codes are read) |
| `ApiClient.cs` | HTTP to the backend (Sent / Retry / Drop) |
| `OfflineQueue.cs` | durable, single-flight retry queue |
| `StatusForm.cs` | visible status window |
| `SetupForm.cs` | first-run setup when started without the installer (server URL + token, per-user install) |
| `Autostart.cs` | per-user HKCU Run entry |
| `Config.cs` | install settings + per-user state |
| `installer/HrgTracker.iss` | Inno Setup one-click installer |
