using System.Windows.Forms;

namespace HrgAgent;

internal static class Program
{
    public const string MutexName = @"Local\HrgTracker_SingleInstance";

    public const string TrackedInfoText =
        "HRG Tracker mencatat, selama jam kerja:\n\n" +
        "  • Waktu aktif vs idle (layar terkunci / dijeda / ditinggal TIDAK dihitung)\n" +
        "  • JUMLAH ketikan keyboard (bukan tombol atau isi apa pun)\n" +
        "  • JUMLAH gerakan mouse\n" +
        "  • Nama aplikasi dan domain situs web layanan yang aktif (tanpa isi judul/URL sensitif)\n\n" +
        "TIDAK mencatat: isi ketikan, password, atau screenshot layar.\n" +
        "Di komputer bersama, aktivitas dicatat atas nama karyawan yang absen masuk\n" +
        "dengan memindai QR di komputer ini, sampai ia absen pulang.\n" +
        "Ikon selalu terlihat di tray; Anda bisa jeda atau keluar kapan saja.";

    [STAThread]
    private static void Main()
    {
        // One instance per user session (Local\ so other users on the same PC are tracked too).
        Mutex mutex;
        try
        {
            mutex = new Mutex(true, MutexName, out bool isNew);
            if (!isNew) { mutex.Dispose(); return; }
        }
        catch (Exception) { return; } // e.g. access denied: another instance owns it

        string? relaunch = null;
        using (mutex)
        {
            ApplicationConfiguration.Initialize();

            var cfg = Config.Load();

            if (string.IsNullOrWhiteSpace(cfg.AgentToken) && SetupForm.IsInstalledElsewhere())
            {
                // e.g. the downloaded exe opened again after setup: hand over to the installed copy.
                relaunch = SetupForm.InstalledExe;
            }
            else if (string.IsNullOrWhiteSpace(cfg.AgentToken))
            {
                // Started without the installer (or never configured): ask for server + token,
                // install per-user, then continue from the installed copy.
                using var setup = new SetupForm(cfg);
                if (setup.ShowDialog() != DialogResult.OK) return;
                if (setup.LaunchPath != null)
                {
                    relaunch = setup.LaunchPath;
                }
                else
                {
                    cfg = Config.Load();
                }
            }

            if (relaunch == null)
            {
                Run(cfg);
            }
        }

        // The mutex is released here, so the installed copy can take over.
        if (relaunch != null)
        {
            SetupForm.Launch(relaunch);
        }
    }

    private static void Run(Config cfg)
    {
        var state = UserState.Load(cfg);

        // First-run consent: transparency is required, so we ask explicitly.
        if (!state.Consented)
        {
            var r = MessageBox.Show(TrackedInfoText + "\n\nLanjutkan?", "HRG Tracker: persetujuan",
                MessageBoxButtons.OKCancel, MessageBoxIcon.Information);
            if (r != DialogResult.OK) return;
            state.Consented = true;
            state.Save();
        }

        Application.Run(new TrayApplicationContext(cfg, state));
    }
}
