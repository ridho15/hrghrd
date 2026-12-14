using System.Diagnostics;
using System.Drawing;
using System.Windows.Forms;
using Microsoft.Win32;

namespace HrgAgent;

/// <summary>
/// Owns the tray icon and the once-per-second loop. The icon is ALWAYS visible:
/// the agent is not a hidden process; the employee can open the status window,
/// pause tracking, or quit at any time.
/// </summary>
public sealed class TrayApplicationContext : ApplicationContext
{
    private readonly Config _cfg;
    private readonly UserState _state;
    private readonly ActivityTracker _tracker;
    private readonly ApiClient _api;
    private readonly OfflineQueue _queue;
    private readonly NotifyIcon _tray;
    private readonly System.Windows.Forms.Timer _timer = new() { Interval = 1000 };
    private readonly ToolStripMenuItem _pauseItem;
    private readonly ToolStripMenuItem _autostartItem;
    private readonly ToolStripMenuItem _qrItem;
    private StatusForm? _status;

    // Last heartbeat answer: on a shared computer, who is checked in right now.
    private HeartbeatInfo? _info;
    private bool _heartbeatBusy;

    private int _secondsSinceFlush;
    private int _secondsSinceHeartbeat;
    private bool _quitting;

    public TrayApplicationContext(Config cfg, UserState state)
    {
        _cfg = cfg;
        _state = state;
        _tracker = new ActivityTracker(cfg.IdleThresholdSeconds, cfg.AwayThresholdSeconds);
        _api = new ApiClient(cfg.ServerUrl, cfg.AgentToken);
        _queue = new OfflineQueue(UserState.DataDir);

        _pauseItem = new ToolStripMenuItem("Jeda pelacakan", null, (_, _) => TogglePause());
        _autostartItem = new ToolStripMenuItem("Jalan otomatis saat Windows nyala", null, (_, _) => ToggleAutostart());

        _qrItem = new ToolStripMenuItem("Tampilkan QR absen", null, (_, _) => OpenKiosk()) { Visible = false };

        var menu = new ContextMenuStrip();
        menu.Items.Add(new ToolStripMenuItem("Buka HRG Tracker", null, (_, _) => ShowStatus()));
        menu.Items.Add(_qrItem);
        menu.Items.Add(_pauseItem);
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add(_autostartItem);
        menu.Items.Add(new ToolStripMenuItem("Apa yang dilacak?", null, (_, _) => ShowConsentInfo()));
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add(new ToolStripMenuItem("Keluar", null, (_, _) => Quit()));

        _tray = new NotifyIcon
        {
            Icon = SystemIcons.Application,
            Text = "HRG Tracker: aktif",
            Visible = true,
            ContextMenuStrip = menu,
        };
        _tray.DoubleClick += (_, _) => ShowStatus();
        _tray.BalloonTipClicked += (_, _) =>
        {
            if (_info is { IsSharedComputer: true, Employee: null }) OpenKiosk();
        };

        // Respect the user's autostart choice (the installer may have re-added the Run key).
        if (_state.Autostart) Autostart.Enable(); else Autostart.Disable();
        _autostartItem.Checked = Autostart.IsEnabled();

        _tracker.Start();
        if (!_tracker.HooksInstalled)
            _tray.ShowBalloonTip(6000, "HRG Tracker", "Penghitung keyboard/mouse gagal aktif. Waktu kerja tetap tercatat.", ToolTipIcon.Warning);

        SystemEvents.SessionSwitch += OnSessionSwitch;
        SystemEvents.PowerModeChanged += OnPowerModeChanged;
        SystemEvents.SessionEnding += OnSessionEnding;
        Application.ApplicationExit += (_, _) => Quit();

        _timer.Tick += (_, _) => OnTick();
        _timer.Start();

        _tray.ShowBalloonTip(4000, "HRG Tracker", "Pelacakan waktu aktif (ikon ada di tray).", ToolTipIcon.Info);
        Heartbeat();
        _ = _queue.FlushAsync(_api.SendIntervalAsync); // resend anything left from last time
    }

    private void OnTick()
    {
        _tracker.Tick();

        // Shared computers check more often so a new check-in shows up within seconds.
        int every = _info?.IsSharedComputer == true ? Math.Min(_cfg.HeartbeatSeconds, 15) : _cfg.HeartbeatSeconds;
        if (++_secondsSinceHeartbeat >= every)
        {
            _secondsSinceHeartbeat = 0;
            Heartbeat(); // also while paused, so we don't look "offline"
            if (_queue.Count > 0) _ = _queue.FlushAsync(_api.SendIntervalAsync);
        }

        if (++_secondsSinceFlush >= _cfg.ReportIntervalSeconds)
        {
            _secondsSinceFlush = 0;
            CloseIntervalAndSend();
        }
        UpdateTrayText();
    }

    // Runs on the UI thread (timer / menu); the await resumes on it too.
    private async void Heartbeat()
    {
        if (_heartbeatBusy) return;
        _heartbeatBusy = true;
        try
        {
            var info = await _api.HeartbeatInfoAsync(_tracker.Paused);
            if (info != null && !_quitting) ApplyIdentity(info);
        }
        finally { _heartbeatBusy = false; }
    }

    private void ApplyIdentity(HeartbeatInfo info)
    {
        var previous = _info;
        _info = info;
        _qrItem.Visible = info.IsSharedComputer && IsWebUrl(info.KioskUrl);
        if (!info.IsSharedComputer) return;

        if (previous == null)
        {
            if (info.Employee == null)
                _tray.ShowBalloonTip(6000, "HRG Tracker",
                    "Belum ada yang absen di komputer ini, jadi aktivitas tidak dicatat. Klik untuk menampilkan QR absen.",
                    ToolTipIcon.Info);
            return;
        }
        if (previous.Employee == info.Employee) return;

        // A different person: report what was done so far (it belongs to the previous
        // person) and start today's totals from zero for the new one.
        CloseIntervalAndSend();
        _tracker.ResetToday();
        _tray.ShowBalloonTip(6000, "HRG Tracker", info.Employee != null
            ? $"Tercatat sebagai {info.Employee}. Aktivitas komputer ini dicatat atas nama Anda sampai absen pulang."
            : "Pemakaian selesai. Aktivitas tidak dicatat sampai ada yang absen lagi di komputer ini.",
            ToolTipIcon.Info);
        UpdateTrayText();
    }

    private static bool IsWebUrl(string? url) =>
        Uri.TryCreate(url, UriKind.Absolute, out var u) && (u.Scheme == Uri.UriSchemeHttps || u.Scheme == Uri.UriSchemeHttp);

    private void OpenKiosk()
    {
        string? url = _info?.KioskUrl;
        if (!IsWebUrl(url))
        {
            MessageBox.Show("Alamat QR absen untuk komputer ini belum diatur. Hubungi admin HRD.", "HRG Tracker",
                MessageBoxButtons.OK, MessageBoxIcon.Information);
            return;
        }
        try { Process.Start(new ProcessStartInfo(url!) { UseShellExecute = true }); }
        catch (Exception ex) { MessageBox.Show("Tidak bisa membuka browser: " + ex.Message, "HRG Tracker"); }
    }

    /// <summary>Close the current interval, persist it, and kick off a (non-blocking) send.</summary>
    private void CloseIntervalAndSend(bool send = true)
    {
        var data = _tracker.FlushInterval();
        if (data != null) _queue.Enqueue(data); // persisted to disk immediately
        if (send) _ = _queue.FlushAsync(_api.SendIntervalAsync);
    }

    // ---- Session / power events (may arrive on a SystemEvents thread; tracker & queue are thread-safe) ----
    private void OnSessionSwitch(object? sender, SessionSwitchEventArgs e)
    {
        switch (e.Reason)
        {
            case SessionSwitchReason.SessionLock:
            case SessionSwitchReason.ConsoleDisconnect:
            case SessionSwitchReason.RemoteDisconnect:
                CloseIntervalAndSend();
                _tracker.Locked = true;   // locked screen is not working time
                break;
            case SessionSwitchReason.SessionUnlock:
            case SessionSwitchReason.ConsoleConnect:
            case SessionSwitchReason.RemoteConnect:
                _tracker.StartNewInterval();
                _tracker.Locked = false;
                break;
        }
    }

    private void OnPowerModeChanged(object? sender, PowerModeChangedEventArgs e)
    {
        if (e.Mode == PowerModes.Suspend) CloseIntervalAndSend(send: false); // saved to disk before sleep
        else if (e.Mode == PowerModes.Resume)
        {
            _tracker.StartNewInterval();
            _ = _queue.FlushAsync(_api.SendIntervalAsync);
        }
    }

    // Logoff / shutdown: save the last minutes to disk (no time for the network).
    private void OnSessionEnding(object? sender, SessionEndingEventArgs e) => CloseIntervalAndSend(send: false);

    private void UpdateTrayText()
    {
        string s = _tracker.Paused ? "dijeda" : _tracker.Locked ? "layar terkunci" : "aktif";
        if (_info is { IsSharedComputer: true })
            s = _info.Employee != null ? $"{_info.Employee}, {s}" : "belum ada yang absen";
        if (_queue.Count > 0) s += $" · {_queue.Count} antre";
        string text = $"HRG Tracker: {s}";
        _tray.Text = text.Length > 63 ? text[..63] : text;
    }

    private void ShowStatus()
    {
        if (_status == null || _status.IsDisposed) _status = new StatusForm(_tracker, _queue, _cfg, _api, () => _info);
        _status.Show();
        _status.WindowState = FormWindowState.Normal;
        _status.BringToFront();
        _status.Activate();
    }

    private void TogglePause()
    {
        if (!_tracker.Paused)
        {
            CloseIntervalAndSend();   // report work done so far, then stop counting
            _tracker.Paused = true;
        }
        else
        {
            _tracker.StartNewInterval();
            _tracker.Paused = false;
        }
        _pauseItem.Text = _tracker.Paused ? "Lanjutkan pelacakan" : "Jeda pelacakan";
        Heartbeat();
        UpdateTrayText();
        _tray.ShowBalloonTip(2000, "HRG Tracker",
            _tracker.Paused ? "Pelacakan dijeda. Tidak ada yang dihitung." : "Pelacakan dilanjutkan.", ToolTipIcon.Info);
    }

    private void ToggleAutostart()
    {
        _state.Autostart = !Autostart.IsEnabled();
        if (_state.Autostart) Autostart.Enable(); else Autostart.Disable();
        _state.Save();
        _autostartItem.Checked = Autostart.IsEnabled();
    }

    private void ShowConsentInfo() => MessageBox.Show(Program.TrackedInfoText, "Apa yang dilacak?",
        MessageBoxButtons.OK, MessageBoxIcon.Information);

    private void Quit()
    {
        if (_quitting) return;
        _quitting = true;
        _timer.Stop();
        CloseIntervalAndSend(send: false);
        // Run the final send on the thread pool (no UI-thread deadlock); give it a few seconds.
        try { Task.Run(() => _queue.FlushAsync(_api.SendIntervalAsync)).Wait(TimeSpan.FromSeconds(4)); } catch { }

        SystemEvents.SessionSwitch -= OnSessionSwitch;
        SystemEvents.PowerModeChanged -= OnPowerModeChanged;
        SystemEvents.SessionEnding -= OnSessionEnding;
        _tracker.Dispose();
        _status?.Dispose();
        _tray.Visible = false;
        _tray.Dispose();
        ExitThread();
    }
}
