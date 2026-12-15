using System.Drawing;
using System.Windows.Forms;

namespace HrgAgent;

/// <summary>
/// Visible status window (opened from the tray). Keeps monitoring transparent:
/// the employee always sees exactly what has been recorded today.
/// Visual language follows DESIGN.md: one focal number in the brand color,
/// everything else in plain ink, borders instead of shadows, no emoji.
/// Font is Segoe UI because this is a native Windows window (the system face).
/// </summary>
public sealed class StatusForm : Form
{
    private static readonly Color Bg = Color.FromArgb(248, 250, 252);       // slate-50
    private static readonly Color Line = Color.FromArgb(226, 232, 240);     // slate-200
    private static readonly Color Track = Color.FromArgb(241, 245, 249);    // slate-100
    private static readonly Color Ink = Color.FromArgb(15, 23, 42);         // slate-900
    private static readonly Color Muted = Color.FromArgb(71, 85, 105);      // slate-600
    private static readonly Color Brand = Color.FromArgb(4, 120, 87);       // emerald-700
    private static readonly Color BrandBar = Color.FromArgb(5, 150, 105);   // emerald-600
    private static readonly Color Warn = Color.FromArgb(180, 83, 9);        // amber-700
    private static readonly Color Danger = Color.FromArgb(190, 18, 60);     // rose-700

    private readonly ActivityTracker _tracker;
    private readonly OfflineQueue _queue;
    private readonly Config _cfg;
    private readonly ApiClient _api;
    private readonly Func<HeartbeatInfo?> _identity;

    private readonly Label _who = MakeLabel(10f, FontStyle.Regular, Muted);
    private readonly Label _state = MakeLabel(10f, FontStyle.Bold, Ink);
    private readonly Label _work = MakeLabel(30f, FontStyle.Bold, Ink);
    private readonly Panel _rule = new() { BackColor = Track, Height = 6 };
    private readonly Panel _ruleFill = new() { BackColor = BrandBar, Dock = DockStyle.Left, Width = 0 };
    private readonly Label _ruleCaption = MakeLabel(9f, FontStyle.Regular, Muted);
    private readonly Label _activity = MakeLabel(14f, FontStyle.Bold, Ink);
    private readonly Label _keys = MakeLabel(14f, FontStyle.Bold, Ink);
    private readonly Label _mouse = MakeLabel(14f, FontStyle.Bold, Ink);
    private readonly Label _footer = MakeLabel(8.5f, FontStyle.Regular, Muted);
    private readonly System.Windows.Forms.Timer _ui = new() { Interval = 1000 };
    private double _lastShare;

    private const double DefaultTargetHours = 8;

    public StatusForm(ActivityTracker tracker, OfflineQueue queue, Config cfg, ApiClient api, Func<HeartbeatInfo?> identity)
    {
        _tracker = tracker;
        _queue = queue;
        _cfg = cfg;
        _api = api;
        _identity = identity;

        SuspendLayout();

        Text = "HRG Tracker";
        StartPosition = FormStartPosition.CenterScreen;
        FormBorderStyle = FormBorderStyle.Sizable;
        MaximizeBox = true;
        MinimizeBox = true;
        AutoScroll = true;
        BackColor = Bg;
        Font = new Font("Segoe UI", 9f);

        var root = new TableLayoutPanel
        {
            Dock = DockStyle.Top,
            AutoSize = true,
            AutoSizeMode = AutoSizeMode.GrowAndShrink,
            ColumnCount = 1,
            Padding = new Padding(16, 12, 16, 16),
            BackColor = Bg,
        };
        root.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100f));

        // Who this computer is recording for (shared computers); "Komputer pribadi" otherwise.
        _who.Dock = DockStyle.Fill;
        _who.Margin = new Padding(0, 0, 0, 2);
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(_who, 0, 0);

        _state.Dock = DockStyle.Fill;
        _state.Margin = new Padding(0, 0, 0, 12);
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(_state, 0, 1);

        // Focal surface: working time today, with the time rule beneath it.
        var focus = new CardTable { Margin = new Padding(0, 0, 0, 12), Padding = new Padding(14, 10, 14, 12) };
        focus.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100f));

        var workCaption = Caption("Waktu kerja hari ini", new Padding(0, 0, 0, 2));
        focus.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        focus.Controls.Add(workCaption, 0, 0);

        _work.Dock = DockStyle.Fill;
        _work.Margin = new Padding(0, 0, 0, 6);
        focus.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        focus.Controls.Add(_work, 0, 1);

        _rule.Dock = DockStyle.Top;
        _rule.Margin = new Padding(0, 2, 0, 6);
        _rule.Controls.Add(_ruleFill);
        _rule.Resize += (_, _) => UpdateRuleFill();
        focus.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        focus.Controls.Add(_rule, 0, 2);

        _ruleCaption.Dock = DockStyle.Fill;
        _ruleCaption.Margin = new Padding(0);
        focus.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        focus.Controls.Add(_ruleCaption, 0, 3);

        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(focus, 0, 2);

        // Secondary figures in three equal percentage columns so High-DPI never causes overlap.
        var row = new CardTable { ColumnCount = 3, Margin = new Padding(0, 0, 0, 12), Padding = new Padding(10, 10, 10, 10) };
        row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 33.33f));
        row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 33.33f));
        row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 33.34f));
        row.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        row.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        AddMetric(row, "Waktu aktif", _activity, 0);
        AddMetric(row, "Ketikan", _keys, 1);
        AddMetric(row, "Gerakan mouse", _mouse, 2);

        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(row, 0, 3);

        _footer.Dock = DockStyle.Fill;
        _footer.Margin = new Padding(0);
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(_footer, 0, 4);

        Controls.Add(root);

        AutoScaleDimensions = new SizeF(96F, 96F);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(440, 460);
        MinimumSize = new Size(380, 380);
        ResumeLayout(false);
        PerformLayout();

        _ui.Tick += (_, _) => RefreshValues();
        _ui.Start();
        RefreshValues();
    }

    private sealed class CardTable : TableLayoutPanel
    {
        public CardTable()
        {
            Dock = DockStyle.Top;
            AutoSize = true;
            AutoSizeMode = AutoSizeMode.GrowAndShrink;
            ColumnCount = 1;
            BackColor = Color.White;
            DoubleBuffered = true;
            Resize += (_, _) => Invalidate();
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            base.OnPaint(e);
            using var pen = new Pen(Line);
            e.Graphics.DrawRectangle(pen, 0, 0, Width - 1, Height - 1);
        }
    }

    private static Label MakeLabel(float size, FontStyle style, Color color) =>
        new() { AutoSize = true, Font = new Font("Segoe UI", size, style), ForeColor = color, BackColor = Color.Transparent };

    private static Label Caption(string text, Padding margin)
    {
        var l = MakeLabel(9f, FontStyle.Regular, Muted);
        l.Text = text;
        l.Dock = DockStyle.Fill;
        l.Margin = margin;
        return l;
    }

    private static void AddMetric(TableLayoutPanel parent, string title, Label value, int column)
    {
        parent.Controls.Add(Caption(title, new Padding(4, 0, 4, 4)), column, 0);
        value.Dock = DockStyle.Fill;
        value.Margin = new Padding(4, 0, 4, 0);
        parent.Controls.Add(value, column, 1);
    }

    private void UpdateRuleFill()
    {
        _ruleFill.Width = (int)Math.Round(_rule.ClientSize.Width * _lastShare);
    }

    private void RefreshValues()
    {
        int active = _tracker.TodayActiveSeconds, idle = _tracker.TodayIdleSeconds;
        int work = active + idle;
        var t = TimeSpan.FromSeconds(work);
        _work.Text = $"{(int)t.TotalHours}:{t.Minutes:00} jam";
        var info = _identity();
        double targetHours = info?.TargetHours ?? DefaultTargetHours;
        double share = targetHours > 0 ? Math.Min(1.0, work / (targetHours * 3600)) : 0;
        _lastShare = share;
        UpdateRuleFill();
        _ruleCaption.Text = $"{share * 100:0}% dari {targetHours:0} jam";
        _activity.Text = work > 0 ? $"{active * 100.0 / work:0}%" : "0%";
        _keys.Text = _tracker.TodayKeystrokes.ToString("N0");
        _mouse.Text = _tracker.TodayMouseMoves.ToString("N0");
        if (info is { IsSharedComputer: true })
        {
            _who.Text = info.Employee != null
                ? $"Tercatat sebagai {info.Employee}{(info.DeviceLabel != null ? $" di {info.DeviceLabel}" : "")}"
                : "Belum ada yang absen di komputer ini";
            _who.ForeColor = info.Employee != null ? Ink : Warn;
        }
        else
        {
            _who.Text = "Komputer pribadi";
            _who.ForeColor = Muted;
        }

        if (info is { IsSharedComputer: true, Employee: null }) { _state.Text = "Tidak dicatat: pindai QR absen untuk mulai"; _state.ForeColor = Warn; }
        else if (_tracker.Paused) { _state.Text = "Dijeda: tidak ada yang dihitung"; _state.ForeColor = Warn; }
        else if (_tracker.Locked) { _state.Text = "Layar terkunci: tidak dihitung"; _state.ForeColor = Muted; }
        else if (_tracker.Away) { _state.Text = "Tidak ada aktivitas, dianggap istirahat"; _state.ForeColor = Muted; }
        else { _state.Text = "Sedang melacak"; _state.ForeColor = Brand; }

        var lines = new List<string>
        {
            _queue.LastSentUtc is DateTime sent
                ? $"Terakhir terkirim pukul {sent.ToLocalTime():HH.mm}." : "Belum ada data terkirim sejak agent dibuka.",
        };
        if (_queue.Count > 0) lines.Add($"{_queue.Count} interval menunggu dikirim.");
        if (_queue.LastError.Length > 0) lines.Add(_queue.LastError);
        if (!_tracker.HooksInstalled) lines.Add("Penghitung keyboard dan mouse tidak aktif.");
        if (!_api.UsesHttps) lines.Add("Koneksi ke server tidak terenkripsi (http).");
        lines.Add($"Server {_cfg.ServerUrl}, laporan tiap {_cfg.ReportIntervalSeconds / 60} menit, versi {ApiClient.Version}.");
        _footer.Text = string.Join(Environment.NewLine, lines);
        _footer.ForeColor = !_tracker.HooksInstalled || !_api.UsesHttps ? Danger : Muted;
    }

    // Closing the window just hides it; the agent keeps running in the tray.
    protected override void OnFormClosing(FormClosingEventArgs e)
    {
        if (e.CloseReason == CloseReason.UserClosing) { e.Cancel = true; Hide(); }
        else base.OnFormClosing(e);
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing) _ui.Dispose();
        base.Dispose(disposing);
    }
}
