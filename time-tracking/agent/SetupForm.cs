using System.Diagnostics;
using System.Text.Json;

namespace HrgAgent;

/// <summary>
/// First-run setup when the exe is started without the installer: asks for the
/// server URL and agent token, checks them against the server, then installs the
/// exe per-user to %LOCALAPPDATA%\HrgTracker (no admin rights) and writes
/// appsettings.json there. The tray agent registers autostart itself.
/// </summary>
internal sealed class SetupForm : Form
{
    private readonly TextBox _server = new() { Width = 360 };
    private readonly TextBox _token = new() { Width = 360, UseSystemPasswordChar = true };
    private readonly Label _status = new() { AutoSize = true, MaximumSize = new Size(360, 0), ForeColor = Color.FromArgb(185, 28, 28) };
    private readonly Button _connect = new() { Text = "Hubungkan dan Mulai", AutoSize = true, Height = 36 };

    /// <summary>Path of the installed exe to start after this form closes, or null to keep running here.</summary>
    public string? LaunchPath { get; private set; }

    public static string InstallDir => UserState.DataDir;
    public static string InstalledExe => Path.Combine(InstallDir, "HrgTracker.exe");

    /// <summary>True when this exe runs outside the install folder and a configured install already exists.</summary>
    public static bool IsInstalledElsewhere()
    {
        try
        {
            string current = Path.GetFullPath(Environment.ProcessPath ?? "");
            if (string.Equals(current, Path.GetFullPath(InstalledExe), StringComparison.OrdinalIgnoreCase) || !File.Exists(InstalledExe))
            {
                return false;
            }
            string config = Path.Combine(InstallDir, "appsettings.json");
            if (!File.Exists(config))
            {
                return false;
            }
            using var doc = JsonDocument.Parse(File.ReadAllText(config));
            return doc.RootElement.TryGetProperty("agentToken", out var t) && !string.IsNullOrWhiteSpace(t.GetString());
        }
        catch
        {
            return false;
        }
    }

    public SetupForm(Config current)
    {
        SuspendLayout();
        Text = "HRG Tracker: pengaturan awal";
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = false;
        MinimizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;
        AutoSize = true;
        AutoSizeMode = AutoSizeMode.GrowAndShrink;
        Font = new Font("Segoe UI", 9.5f);

        if (!current.ServerUrl.Contains("localhost", StringComparison.OrdinalIgnoreCase))
        {
            _server.Text = current.ServerUrl;
        }
        _server.PlaceholderText = "https://hrd.perusahaan.co.id";
        _token.PlaceholderText = "Token dari admin HRD";
        // Shared office computers use the computer's token from the dashboard; the
        // person is then whoever checks in on the HRIS by scanning this computer's QR.

        var layout = new FlowLayoutPanel
        {
            FlowDirection = FlowDirection.TopDown,
            AutoSize = true,
            Padding = new Padding(20),
            WrapContents = false,
        };
        layout.Controls.Add(new Label
        {
            Text = "Isi alamat server dan token Anda. Keduanya diberikan oleh admin HRD.",
            AutoSize = true,
            MaximumSize = new Size(360, 0),
            Margin = new Padding(0, 0, 0, 12),
        });
        layout.Controls.Add(new Label { Text = "Alamat server", AutoSize = true });
        layout.Controls.Add(_server);
        layout.Controls.Add(new Label { Text = "Token karyawan atau token komputer", AutoSize = true, Margin = new Padding(0, 10, 0, 0) });
        layout.Controls.Add(_token);
        layout.Controls.Add(_status);
        _connect.Margin = new Padding(0, 14, 0, 0);
        layout.Controls.Add(_connect);
        Controls.Add(layout);

        AcceptButton = _connect;
        _connect.Click += async (_, _) => await ConnectAsync();

        AutoScaleDimensions = new SizeF(96F, 96F);
        AutoScaleMode = AutoScaleMode.Dpi;
        ResumeLayout(false);
        PerformLayout();
    }

    private async Task ConnectAsync()
    {
        string server = _server.Text.Trim().TrimEnd('/');
        string token = _token.Text.Trim();

        if (!Uri.TryCreate(server, UriKind.Absolute, out var uri) || (uri.Scheme != Uri.UriSchemeHttps && uri.Scheme != Uri.UriSchemeHttp))
        {
            ShowError("Alamat server harus diawali https:// (contoh: https://hrd.perusahaan.co.id).");
            return;
        }
        if (token.Length < 8)
        {
            ShowError("Token belum diisi atau terlalu pendek. Minta token ke admin HRD.");
            return;
        }

        _connect.Enabled = false;
        _status.ForeColor = Color.FromArgb(71, 85, 105);
        _status.Text = "Menghubungi server...";

        bool ok = await new ApiClient(server, token).HeartbeatAsync(paused: false);
        if (!ok)
        {
            _connect.Enabled = true;
            ShowError("Tidak bisa terhubung. Periksa alamat server, token, dan koneksi internet, lalu coba lagi.");
            return;
        }

        if (uri.Scheme == Uri.UriSchemeHttp)
        {
            var go = MessageBox.Show(
                "Alamat server memakai http:// (tidak terenkripsi). Sebaiknya minta alamat https:// ke admin.\n\nTetap lanjutkan?",
                "HRG Tracker", MessageBoxButtons.YesNo, MessageBoxIcon.Warning);
            if (go != DialogResult.Yes)
            {
                _connect.Enabled = true;
                _status.Text = "";
                return;
            }
        }

        try
        {
            LaunchPath = Install(server, token);
            DialogResult = DialogResult.OK;
            Close();
        }
        catch (Exception ex)
        {
            _connect.Enabled = true;
            ShowError("Gagal memasang aplikasi: " + ex.Message);
        }
    }

    /// <summary>Copies the exe into the install folder (if needed) and writes the configuration.</summary>
    /// <returns>The installed exe path when a restart from there is needed; otherwise null.</returns>
    private static string? Install(string server, string token)
    {
        Directory.CreateDirectory(InstallDir);
        string current = Environment.ProcessPath ?? InstalledExe;
        bool runningFromInstall = string.Equals(Path.GetFullPath(current), Path.GetFullPath(InstalledExe), StringComparison.OrdinalIgnoreCase);

        if (!runningFromInstall)
        {
            File.Copy(current, InstalledExe, overwrite: true);
        }

        var settings = new Dictionary<string, object>
        {
            ["serverUrl"] = server,
            ["agentToken"] = token,
            ["reportIntervalSeconds"] = 600,
            ["heartbeatSeconds"] = 60,
            ["idleThresholdSeconds"] = 60,
            ["awayThresholdSeconds"] = 600,
        };
        string configPath = Path.Combine(InstallDir, "appsettings.json");
        string tmp = configPath + ".tmp";
        File.WriteAllText(tmp, JsonSerializer.Serialize(settings, new JsonSerializerOptions { WriteIndented = true }));
        File.Move(tmp, configPath, overwrite: true);

        return runningFromInstall ? null : InstalledExe;
    }

    public static void Launch(string path)
    {
        Process.Start(new ProcessStartInfo(path) { UseShellExecute = true, WorkingDirectory = Path.GetDirectoryName(path) });
    }

    private void ShowError(string message)
    {
        _status.ForeColor = Color.FromArgb(185, 28, 28);
        _status.Text = message;
    }
}
