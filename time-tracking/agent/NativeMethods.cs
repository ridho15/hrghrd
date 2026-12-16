using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.RegularExpressions;

namespace HrgAgent;

/// <summary>
/// Thin P/Invoke layer. We ONLY count input events, read idle time, foreground app name,
/// and (for browsers) a privacy-safe normalized website domain/service label.
/// Key contents and full page titles/URLs are never stored.
/// </summary>
internal static class NativeMethods
{
    public const int WH_KEYBOARD_LL = 13;
    public const int WH_MOUSE_LL = 14;
    public const int WM_KEYDOWN = 0x0100;
    public const int WM_SYSKEYDOWN = 0x0104;
    public const int WM_MOUSEMOVE = 0x0200;
    public const uint WM_QUIT = 0x0012;

    public delegate IntPtr HookProc(int nCode, IntPtr wParam, IntPtr lParam);

    [DllImport("user32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    public static extern IntPtr SetWindowsHookEx(int idHook, HookProc lpfn, IntPtr hMod, uint dwThreadId);

    [DllImport("user32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    public static extern bool UnhookWindowsHookEx(IntPtr hhk);

    [DllImport("user32.dll")]
    public static extern IntPtr CallNextHookEx(IntPtr hhk, int nCode, IntPtr wParam, IntPtr lParam);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode)]
    public static extern IntPtr GetModuleHandle(string? lpModuleName);

    // ---- Message loop for the dedicated hook thread ----
    [StructLayout(LayoutKind.Sequential)]
    public struct MSG
    {
        public IntPtr hwnd;
        public uint message;
        public IntPtr wParam;
        public IntPtr lParam;
        public uint time;
        public int ptX;
        public int ptY;
    }

    [DllImport("user32.dll")]
    public static extern int GetMessage(out MSG lpMsg, IntPtr hWnd, uint wMsgFilterMin, uint wMsgFilterMax);

    [DllImport("user32.dll")]
    [return: MarshalAs(UnmanagedType.Bool)]
    public static extern bool TranslateMessage(ref MSG lpMsg);

    [DllImport("user32.dll")]
    public static extern IntPtr DispatchMessage(ref MSG lpMsg);

    [DllImport("user32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    public static extern bool PostThreadMessage(uint idThread, uint msg, IntPtr wParam, IntPtr lParam);

    [DllImport("kernel32.dll")]
    public static extern uint GetCurrentThreadId();

    // ---- Idle detection ----
    [StructLayout(LayoutKind.Sequential)]
    private struct LASTINPUTINFO
    {
        public uint cbSize;
        public uint dwTime;
    }

    [DllImport("user32.dll")]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool GetLastInputInfo(ref LASTINPUTINFO plii);

    [DllImport("kernel32.dll")]
    private static extern uint GetTickCount();

    /// <summary>Milliseconds since the last keyboard/mouse input, or -1 if unknown.</summary>
    public static long GetIdleMilliseconds()
    {
        var lii = new LASTINPUTINFO { cbSize = (uint)Marshal.SizeOf<LASTINPUTINFO>() };
        if (!GetLastInputInfo(ref lii)) return -1;
        return unchecked(GetTickCount() - lii.dwTime); // uint math handles the 49.7-day wrap
    }

    // ---- Foreground app & sanitized website domain ----
    [DllImport("user32.dll")]
    private static extern IntPtr GetForegroundWindow();

    [DllImport("user32.dll")]
    private static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint lpdwProcessId);

    [DllImport("user32.dll", CharSet = CharSet.Unicode)]
    private static extern int GetWindowText(IntPtr hWnd, StringBuilder lpString, int nMaxCount);

    private static readonly HashSet<string> BrowserProcesses = new(StringComparer.OrdinalIgnoreCase)
    {
        "chrome", "msedge", "firefox", "brave", "opera", "vivaldi", "arc"
    };

    private static readonly (string Needle, string Domain)[] KnownSiteRules =
    [
        ("hr group", "hrd.hrgroup.id"),
        ("hrd.hrgroup.id", "hrd.hrgroup.id"),
        ("youtube", "youtube.com"),
        ("whatsapp", "web.whatsapp.com"),
        ("figma", "figma.com"),
        ("github", "github.com"),
        ("gitlab", "gitlab.com"),
        ("notion", "notion.so"),
        ("google docs", "docs.google.com"),
        ("google sheets", "sheets.google.com"),
        ("google slides", "slides.google.com"),
        ("google drive", "drive.google.com"),
        ("gmail", "mail.google.com"),
        ("google meet", "meet.google.com"),
        ("chatgpt", "chatgpt.com"),
        ("claude", "claude.ai"),
        ("canva", "canva.com"),
        ("trello", "trello.com"),
        ("slack", "slack.com"),
        ("tiktok", "tiktok.com"),
        ("instagram", "instagram.com"),
        ("facebook", "facebook.com"),
        ("netflix", "netflix.com"),
        ("spotify", "open.spotify.com"),
        ("shopee", "shopee.co.id"),
        ("tokopedia", "tokopedia.com"),
        ("linkedin", "linkedin.com"),
    ];

    private static readonly Regex DomainRegex = new(
        @"\b([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.(?:com|id|co\.id|net|org|io|dev|ai|app|so))\b",
        RegexOptions.IgnoreCase | RegexOptions.Compiled);

    public static (string AppName, string? WebsiteDomain) GetForegroundAppAndSite()
    {
        try
        {
            var hWnd = GetForegroundWindow();
            if (hWnd == IntPtr.Zero) return ("", null);
            GetWindowThreadProcessId(hWnd, out uint pid);
            if (pid == 0) return ("", null);
            using var p = Process.GetProcessById((int)pid);
            string app = p.ProcessName;
            if (!BrowserProcesses.Contains(app)) return (app, null);

            var sb = new StringBuilder(512);
            if (GetWindowText(hWnd, sb, sb.Capacity) <= 0) return (app, null);
            return (app, ExtractSafeSiteDomain(sb.ToString()));
        }
        catch { return ("", null); }
    }

    public static string? ExtractSafeSiteDomain(string windowTitle)
    {
        if (string.IsNullOrWhiteSpace(windowTitle)) return null;
        string low = windowTitle.ToLowerInvariant();
        foreach (var (needle, domain) in KnownSiteRules)
        {
            if (low.Contains(needle, StringComparison.Ordinal))
                return domain;
        }
        var m = DomainRegex.Match(low);
        if (m.Success)
        {
            string d = m.Groups[1].Value;
            return d.Length <= 128 ? d : null;
        }
        return null;
    }

    public static string GetForegroundAppName() => GetForegroundAppAndSite().AppName;
}
