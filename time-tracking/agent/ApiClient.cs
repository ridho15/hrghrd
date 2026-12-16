using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text.Json;

namespace HrgAgent;

/// <summary>What the server says about this agent: personal ("employee") or shared computer ("device").</summary>
public sealed record HeartbeatInfo(string Mode, string? Employee, string? KioskUrl, string? DeviceLabel, double? TargetHours = null)
{
    public bool IsSharedComputer => Mode == "device";
}

/// <summary>Posts heartbeats and interval data to the HRG HRD backend.</summary>
public sealed class ApiClient
{
    private readonly HttpClient _http;
    private readonly string _baseUrl;

    public static readonly string Version =
        typeof(ApiClient).Assembly.GetName().Version?.ToString(3) ?? "0.0.0";

    public ApiClient(string serverUrl, string agentToken)
    {
        _baseUrl = serverUrl.TrimEnd('/');
        _http = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
        _http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", agentToken);
        _http.DefaultRequestHeaders.UserAgent.ParseAdd($"HrgTracker/{Version}");
    }

    public string Hostname { get; } = Environment.MachineName;
    public bool UsesHttps => _baseUrl.StartsWith("https://", StringComparison.OrdinalIgnoreCase);

    public async Task<bool> HeartbeatAsync(bool paused) => await HeartbeatInfoAsync(paused).ConfigureAwait(false) != null;

    /// <summary>
    /// Heartbeat that also returns who the server is recording for. On a shared
    /// computer (device token) that is whoever checked in on the HRIS by scanning
    /// this computer's QR, or nobody. Null when the server could not be reached.
    /// </summary>
    public async Task<HeartbeatInfo?> HeartbeatInfoAsync(bool paused)
    {
        try
        {
            using var res = await _http.PostAsJsonAsync($"{_baseUrl}/api/agent/heartbeat",
                new { hostname = Hostname, agent_version = Version, paused }).ConfigureAwait(false);
            if (!res.IsSuccessStatusCode) return null;
            string body = await res.Content.ReadAsStringAsync().ConfigureAwait(false);
            try
            {
                using var doc = JsonDocument.Parse(body);
                var root = doc.RootElement;
                string? Str(string name) =>
                    root.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;
                string? label = root.TryGetProperty("device", out var d) && d.ValueKind == JsonValueKind.Object
                    && d.TryGetProperty("label", out var l) && l.ValueKind == JsonValueKind.String ? l.GetString() : null;
                double? targetHours = root.TryGetProperty("target_hours", out var th) && th.ValueKind == JsonValueKind.Number
                    && th.TryGetDouble(out var thVal) && thVal >= 1 && thVal <= 24 ? thVal : null;
                return new HeartbeatInfo(Str("mode") ?? "employee", Str("employee"), Str("kiosk_url"), label, targetHours);
            }
            catch (JsonException)
            {
                return new HeartbeatInfo("employee", null, null, null); // older server: personal token
            }
        }
        catch { return null; }
    }

    public async Task<SendResult> SendIntervalAsync(IntervalData d)
    {
        try
        {
            var payload = new
            {
                client_id = d.ClientId,
                hostname = Hostname,
                agent_version = Version,
                started_at = d.StartedAtUtc.ToString("o"),
                ended_at = d.EndedAtUtc.ToString("o"),
                active_seconds = d.ActiveSeconds,
                idle_seconds = d.IdleSeconds,
                keystrokes = d.Keystrokes,
                mouse_moves = d.MouseMoves,
                foreground_app = d.ForegroundApp,
                website_domain = d.WebsiteDomain,
                app_breakdown = d.AppBreakdown?.Select(b => new
                {
                    app_name = b.AppName,
                    website_domain = b.WebsiteDomain,
                    active_seconds = b.ActiveSeconds,
                }).ToArray(),
            };
            using var res = await _http.PostAsJsonAsync($"{_baseUrl}/api/agent/activity", payload).ConfigureAwait(false);
            if (res.IsSuccessStatusCode) return SendResult.Sent; // 201 new / 200 duplicate
            int code = (int)res.StatusCode;
            // Transient: bad/rotated token (admin may fix it), timeouts, rate limits, server errors.
            if (res.StatusCode is HttpStatusCode.Unauthorized or HttpStatusCode.RequestTimeout
                or HttpStatusCode.TooManyRequests || code >= 500)
                return SendResult.Retry;
            return SendResult.Drop; // 400/413/422: the server will never accept this interval
        }
        catch { return SendResult.Retry; } // network error / timeout
    }
}
