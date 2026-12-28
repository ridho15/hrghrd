<?php

namespace App\Services\StoreCheck;

use App\Models\Branch;
use App\Models\Shift;
use App\Models\StoreCheck;
use App\Models\User;
use App\Services\SelfieGuard;
use App\Support\AdminNotifier;
use App\Support\Audit;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Laporan buka & tutup tempat usaha.
 *
 * - Buka: tugas shift PERTAMA hari itu di cabang (jam mulai paling awal).
 * - Tutup: tugas shift TERAKHIR hari itu di cabang (jam selesai paling akhir).
 * - Isi laporan: foto gembok, foto proses, video proses (langsung dari kamera).
 * - Video dikompres dan dihapus otomatis setelah N hari (default 40).
 * - AI (Gemini) menilai; bila bermasalah/ragu atau laporan tidak dikirim: anomali,
 *   dikirim ke Lorium (grup) dan karyawan wajib mengirim foto bukti dalam N menit.
 */
class StoreCheckService
{
    public const DISK = 'local';

    private const MAX_VIDEO_BYTES = 40 * 1024 * 1024;

    public function __construct(private StoreCheckAi $ai, private LoriumNotifier $lorium) {}

    /**
     * Shift-shift approved di cabang pada tanggal itu.
     *
     * @return Collection<int, Shift>
     */
    public function branchShifts(int $branchId, string $date): Collection
    {
        return Shift::where('branch_id', $branchId)->where('status', 'approved')
            ->whereDate('start_at', $date)->orderBy('start_at')->get();
    }

    /**
     * Tugas buka/tutup pengguna pada tanggal tertentu.
     *
     * @return array{open: ?Shift, close: ?Shift}
     */
    public function dutyFor(User $user, string $date): array
    {
        $duty = ['open' => null, 'close' => null];
        $mine = Shift::with('branch')->where('user_id', $user->id)->where('status', 'approved')
            ->whereDate('start_at', $date)->orderBy('start_at')->get();

        foreach ($mine as $shift) {
            if (! $shift->branch || ! $shift->branch->store_check_enabled) {
                continue;
            }
            $all = $this->branchShifts((int) $shift->branch_id, $date);
            $first = $all->min(fn (Shift $s) => $s->start_at->timestamp);
            $last = $all->max(fn (Shift $s) => $s->end_at->timestamp);
            if (! $duty['open'] && $shift->start_at->timestamp === $first) {
                $duty['open'] = $shift;
            }
            if ($shift->end_at->timestamp === $last) {
                $duty['close'] = $shift;
            }
        }

        return $duty;
    }

    public function isDuty(Shift $shift, string $type): bool
    {
        $shift->loadMissing('branch');
        if (! $shift->branch?->store_check_enabled || $shift->status !== 'approved') {
            return false;
        }
        $all = $this->branchShifts((int) $shift->branch_id, $shift->start_at->toDateString());

        return $type === 'open'
            ? $shift->start_at->timestamp === $all->min(fn (Shift $s) => $s->start_at->timestamp)
            : $shift->end_at->timestamp === $all->max(fn (Shift $s) => $s->end_at->timestamp);
    }

    /**
     * ID karyawan yang bertugas untuk laporan ini.
     *
     * @return array<int, int>
     */
    public function dutyUserIds(StoreCheck $check): array
    {
        $all = $this->branchShifts((int) $check->branch_id, $check->business_date->toDateString());
        if ($all->isEmpty()) {
            return [];
        }
        $target = $check->type === 'open'
            ? $all->filter(fn (Shift $s) => $s->start_at->timestamp === $all->min(fn (Shift $x) => $x->start_at->timestamp))
            : $all->filter(fn (Shift $s) => $s->end_at->timestamp === $all->max(fn (Shift $x) => $x->end_at->timestamp));

        return $target->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Nama karyawan yang bertugas (untuk pesan grup). */
    public function dutyNames(StoreCheck $check): array
    {
        return User::whereIn('id', $this->dutyUserIds($check) ?: [-1])->orderBy('name')->pluck('name')->all();
    }

    public function find(int $branchId, string $date, string $type): ?StoreCheck
    {
        return StoreCheck::where('branch_id', $branchId)->whereDate('business_date', $date)->where('type', $type)->first();
    }

    /**
     * Absen pulang shift terakhir ditahan sampai laporan tutup dikirim (bila diaktifkan di cabang).
     */
    public function blocksCheckout(Shift $shift): bool
    {
        $shift->loadMissing('branch');
        if (! $shift->branch?->store_check_enabled || ! $shift->branch->store_check_blocks_checkout) {
            return false;
        }
        if (! $this->isDuty($shift, 'close')) {
            return false;
        }
        $check = $this->find((int) $shift->branch_id, $shift->start_at->toDateString(), 'close');

        return ! $check || ! $check->submitted_at;
    }

    /**
     * Simpan laporan buka/tutup dari karyawan yang bertugas.
     */
    public function submit(User $user, Shift $shift, string $type, mixed $lockPhoto, mixed $processPhoto, ?UploadedFile $video): StoreCheck
    {
        abort_unless(in_array($type, ['open', 'close'], true), 404);
        abort_unless((int) $shift->user_id === (int) $user->id, 403);
        if (! $this->isDuty($shift, $type)) {
            throw ValidationException::withMessages(['store_check' => $type === 'close'
                ? 'Laporan tutup hanya untuk shift terakhir hari ini di cabang ini.'
                : 'Laporan buka hanya untuk shift pertama hari ini di cabang ini.']);
        }

        $date = $shift->start_at->toDateString();
        $existing = $this->find((int) $shift->branch_id, $date, $type);
        if ($existing && $existing->submitted_at && in_array($existing->anomaly_status, ['none', 'resolved'], true) && $existing->ai_status !== 'pending') {
            throw ValidationException::withMessages(['store_check' => 'Laporan ' . strtolower($existing->typeLabel()) . ' hari ini sudah dikirim'
                . ($existing->user ? ' oleh ' . $existing->user->name : '') . '.']);
        }

        $lock = $this->photo($lockPhoto, 'Foto gembok');
        $process = $this->photo($processPhoto, 'Foto proses ' . ($type === 'close' ? 'mengunci' : 'membuka'));
        if (! $video || ! $video->isValid()) {
            throw ValidationException::withMessages(['video' => 'Rekam video proses ' . ($type === 'close' ? 'mengunci' : 'membuka') . ' terlebih dahulu.']);
        }
        if ($video->getSize() > self::MAX_VIDEO_BYTES) {
            throw ValidationException::withMessages(['video' => 'Video terlalu besar. Rekam maksimal 20 detik.']);
        }
        $mime = (string) $video->getMimeType();
        if (! str_starts_with($mime, 'video/') && $mime !== 'application/octet-stream') {
            throw ValidationException::withMessages(['video' => 'Berkas video tidak valid. Rekam ulang dari kamera.']);
        }

        $dir = "store-checks/{$shift->branch_id}/{$date}";
        $stamp = now()->format('His') . '-' . bin2hex(random_bytes(4));
        $lockPath = "{$dir}/{$type}-gembok-{$stamp}.{$lock['ext']}";
        $processPath = "{$dir}/{$type}-proses-{$stamp}.{$process['ext']}";
        Storage::disk(self::DISK)->put($lockPath, $lock['bytes']);
        Storage::disk(self::DISK)->put($processPath, $process['bytes']);
        $videoExt = str_contains($mime, 'mp4') || str_contains($mime, 'quicktime') ? 'mp4' : 'webm';
        $videoPath = $video->storeAs($dir, "{$type}-video-{$stamp}.{$videoExt}", self::DISK);

        $check = $existing ?: new StoreCheck(['branch_id' => $shift->branch_id, 'business_date' => $date, 'type' => $type]);
        $wasAnomaly = $existing && in_array($existing->anomaly_status, ['open', 'escalated'], true);
        $check->fill([
            'shift_id' => $shift->id,
            'user_id' => $user->id,
            'photo_lock_path' => $lockPath,
            'photo_process_path' => $processPath,
            'video_path' => $videoPath,
            'video_bytes' => $video->getSize(),
            'video_compressed' => false,
            'video_deleted_at' => null,
            'submitted_at' => now(),
            'ai_status' => 'pending',
            'ai_confidence' => null,
            'ai_reason' => null,
            'ai_raw' => null,
        ]);
        if (! $wasAnomaly) {
            $check->anomaly_status = 'none';
        }
        $check->save();

        Audit::record('store_check', $check->id, 'submit', "{$user->name} mengirim laporan " . strtolower($check->typeLabel()));

        // Kompres video + periksa AI setelah respons dikirim, supaya karyawan tidak menunggu.
        $id = $check->id;
        dispatch(fn () => app(self::class)->process($id))->afterResponse();

        return $check;
    }

    /** @return array{bytes: string, ext: string} */
    private function photo(mixed $input, string $label): array
    {
        $bytes = SelfieGuard::bytesFrom($input);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (! $bytes || strlen($bytes) < 2000 || strlen($bytes) > 6 * 1024 * 1024
            || ! $info || ! in_array($info[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw ValidationException::withMessages(['photo' => "{$label} belum diambil atau tidak valid. Jepret langsung dari kamera."]);
        }

        return ['bytes' => $bytes, 'ext' => $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
    }

    /**
     * Kompres video lalu periksa dengan AI dan terapkan hasilnya.
     */
    public function process(int $id): void
    {
        $check = StoreCheck::find($id);
        // Hanya laporan yang belum diperiksa; mencegah pemeriksaan (dan biaya AI) ganda.
        if (! $check || ! $check->submitted_at || $check->ai_status !== 'pending') {
            return;
        }
        $this->compressVideo($check);

        $disk = Storage::disk(self::DISK);
        $media = [];
        foreach ([$check->photo_lock_path, $check->photo_process_path] as $p) {
            if ($p && $disk->exists($p)) {
                $media[] = ['bytes' => $disk->get($p), 'mime' => str_ends_with($p, '.png') ? 'image/png' : 'image/jpeg'];
            }
        }
        if ($check->video_path && ! $check->video_deleted_at && $disk->exists($check->video_path)) {
            $media[] = ['bytes' => $disk->get($check->video_path), 'mime' => str_ends_with($check->video_path, '.mp4') ? 'video/mp4' : 'video/webm'];
        }

        $result = $this->ai->analyze($check->type, $media);
        $check->fill([
            'ai_status' => $result['status'],
            'ai_confidence' => $result['confidence'],
            'ai_reason' => $result['reason'],
            'ai_raw' => $result['raw'],
        ])->save();

        if ($result['status'] === 'ok') {
            if (in_array($check->anomaly_status, ['open', 'escalated', 'proof_submitted'], true)) {
                $this->resolve($check, null, 'Laporan susulan diterima AI.');
            }

            return;
        }

        if (in_array($result['status'], ['anomaly', 'unclear'], true)) {
            $this->openAnomaly($check, $result['reason']);

            return;
        }

        // manual / error: tidak dianggap anomali, tapi admin diminta cek.
        $check->loadMissing('branch');
        AdminNotifier::push('store_check_manual', "store_check_manual:{$check->id}", $check->branch_id, $check->user_id,
            "Cek manual laporan {$check->typeLabel()}: {$check->branch?->name}",
            $result['reason'], route('store-checks.admin', ['date' => $check->business_date->toDateString(), 'branch_id' => $check->branch_id]));
    }

    public function compressVideo(StoreCheck $check): void
    {
        $disk = Storage::disk(self::DISK);
        if ($check->video_compressed || ! $check->video_path || $check->video_deleted_at || ! $disk->exists($check->video_path)) {
            return;
        }
        $lookup = PHP_OS_FAMILY === 'Windows' ? 'where ffmpeg 2>NUL' : 'command -v ffmpeg 2>/dev/null';
        $ffmpeg = trim((string) strtok((string) @shell_exec($lookup), "\r\n"));
        if ($ffmpeg === '') {
            return;
        }
        $in = $disk->path($check->video_path);
        $outRel = preg_replace('/\.[a-z0-9]+$/i', '', $check->video_path) . '-c.mp4';
        $out = $disk->path($outRel);
        $cmd = escapeshellarg($ffmpeg) . ' -y -loglevel error -i ' . escapeshellarg($in)
            . " -vf \"scale='min(640,iw)':-2\" -r 24 -c:v libx264 -preset veryfast -crf 32 -c:a aac -b:a 48k -ac 1 -movflags +faststart -t 30 "
            . escapeshellarg($out) . ' 2>&1';
        @exec($cmd, $output, $code);
        if ($code === 0 && is_file($out) && filesize($out) > 0 && filesize($out) < filesize($in)) {
            $disk->delete($check->video_path);
            $check->forceFill(['video_path' => $outRel, 'video_bytes' => filesize($out), 'video_compressed' => true])->save();
        } else {
            @unlink($out);
            $check->forceFill(['video_compressed' => true])->save(); // jangan coba berulang
        }
    }

    public function openAnomaly(StoreCheck $check, string $reason, string $event = 'store_check.anomaly', ?Carbon $now = null): void
    {
        $check->loadMissing('branch');
        $at = ($now ?: now())->copy();
        $minutes = max(5, Rules::int('store_check_proof_minutes'));
        $check->forceFill([
            'anomaly_status' => 'open',
            'proof_deadline_at' => $at->copy()->addMinutes($minutes),
        ])->save();

        $what = $check->type === 'close' ? 'tutup' : 'buka';
        $names = implode(', ', $this->dutyNames($check)) ?: '-';
        $message = $event === 'store_check.missing'
            ? "ANOMALI {$check->branch?->name}: laporan {$what} tempat usaha {$check->business_date->format('d/m/Y')} belum dikirim. Bertugas: {$names}. Kirim foto bukti dalam {$minutes} menit."
            : "ANOMALI {$check->branch?->name}: AI menilai {$what} tempat usaha {$check->business_date->format('d/m/Y')} bermasalah ({$reason}). Bertugas: {$names}. Kirim foto bukti dalam {$minutes} menit.";

        AdminNotifier::push('store_check_anomaly', "store_check_anomaly:{$check->id}:" . $at->format('YmdHi'), $check->branch_id, $check->user_id,
            "Anomali {$check->typeLabel()}: {$check->branch?->name}", $message,
            route('store-checks.admin', ['date' => $check->business_date->toDateString(), 'branch_id' => $check->branch_id]));
        Audit::record('store_check', $check->id, 'anomaly', $message);
        $this->lorium->send($event, $check->fresh(), $message);
    }

    /**
     * Foto bukti untuk anomali (dari HRIS atau diteruskan Lorium dari grup).
     */
    public function submitProof(StoreCheck $check, mixed $photo, string $source, string $by): StoreCheck
    {
        if (! in_array($check->anomaly_status, ['open', 'escalated', 'proof_submitted'], true)) {
            throw ValidationException::withMessages(['proof' => 'Laporan ini tidak sedang menunggu bukti.']);
        }
        $img = $this->photo($photo, 'Foto bukti');
        $path = "store-checks/{$check->branch_id}/{$check->business_date->toDateString()}/{$check->type}-bukti-" . now()->format('His') . '-' . bin2hex(random_bytes(4)) . ".{$img['ext']}";
        Storage::disk(self::DISK)->put($path, $img['bytes']);

        $result = $this->ai->analyze($check->type, [['bytes' => $img['bytes'], 'mime' => $img['ext'] === 'png' ? 'image/png' : 'image/jpeg']], true);
        $check->forceFill([
            'proof_path' => $path,
            'proof_source' => $source,
            'proof_by' => mb_substr($by, 0, 120),
            'proof_at' => now(),
            'proof_ai_status' => $result['status'],
            'proof_ai_reason' => $result['reason'],
            'anomaly_status' => 'proof_submitted',
        ])->save();
        Audit::record('store_check', $check->id, 'proof', "Foto bukti dari {$by} ({$source}). AI: {$result['status']}");

        if ($result['status'] === 'ok') {
            $this->resolve($check, null, 'Foto bukti diterima AI: ' . $result['reason']);
        } else {
            $this->lorium->send('store_check.proof_received', $check->fresh(), "Bukti {$check->typeLabel()} {$check->branch?->name} diterima, tetapi AI belum yakin ({$result['reason']}). Admin akan mengecek.");
        }

        return $check->fresh();
    }

    public function resolve(StoreCheck $check, ?User $by, string $note): void
    {
        $check->forceFill([
            'anomaly_status' => 'resolved',
            'resolved_by' => $by?->id,
            'resolved_at' => now(),
            'resolution_note' => mb_substr($note, 0, 1000),
        ])->save();
        Audit::record('store_check', $check->id, 'resolve', $note);
        $check->loadMissing('branch');
        $this->lorium->send('store_check.resolved', $check->fresh(), "Anomali {$check->typeLabel()} {$check->branch?->name} {$check->business_date->format('d/m/Y')} selesai: {$note}");
    }

    /**
     * Dijalankan terjadwal: laporan yang tidak dikirim, bukti yang lewat batas, dan
     * penghapusan video lama.
     *
     * @return array{missing: int, escalated: int, videos_deleted: int}
     */
    public function scan(?Carbon $now = null): array
    {
        $now = ($now ?: now('Asia/Jakarta'))->copy();
        $grace = max(0, Rules::int('store_check_grace_minutes'));
        $stats = ['missing' => 0, 'escalated' => 0, 'videos_deleted' => 0];

        foreach (Branch::where('active', true)->where('store_check_enabled', true)->get() as $branch) {
            foreach ([$now->copy()->subDay()->toDateString(), $now->toDateString()] as $date) {
                $shifts = $this->branchShifts((int) $branch->id, $date);
                if ($shifts->isEmpty()) {
                    continue;
                }
                $firstStart = $shifts->min(fn (Shift $s) => $s->start_at->timestamp);
                $lastEnd = $shifts->max(fn (Shift $s) => $s->end_at->timestamp);
                foreach (['open' => $firstStart, 'close' => $lastEnd] as $type => $ts) {
                    if ($now->timestamp < $ts + $grace * 60) {
                        continue;
                    }
                    // Shift yang mulai sebelum fitur dinyalakan tidak ditagih.
                    $startTs = $type === 'open' ? $firstStart : $shifts->min(fn (Shift $s) => $s->start_at->timestamp);
                    if ($branch->store_check_enabled_at && $startTs < $branch->store_check_enabled_at->timestamp) {
                        continue;
                    }
                    if ($this->find((int) $branch->id, $date, $type)) {
                        continue;
                    }
                    $check = StoreCheck::create([
                        'branch_id' => $branch->id, 'business_date' => $date, 'type' => $type,
                        'ai_status' => 'missing', 'ai_reason' => 'Laporan tidak dikirim sampai ' . $grace . ' menit setelah shift ' . ($type === 'open' ? 'mulai' : 'selesai') . '.',
                    ]);
                    $this->openAnomaly($check, (string) $check->ai_reason, 'store_check.missing', $now);
                    $stats['missing']++;
                }
            }
        }

        $overdue = StoreCheck::with('branch')->where('anomaly_status', 'open')->whereNotNull('proof_deadline_at')
            ->where('proof_deadline_at', '<', $now)->get();
        foreach ($overdue as $check) {
            $check->forceFill(['anomaly_status' => 'escalated'])->save();
            $names = implode(', ', $this->dutyNames($check)) ?: '-';
            $message = "ESKALASI {$check->branch?->name}: foto bukti {$check->typeLabel()} {$check->business_date->format('d/m/Y')} tidak dikirim sampai batas waktu. Bertugas: {$names}.";
            AdminNotifier::push('store_check_escalated', "store_check_escalated:{$check->id}", $check->branch_id, $check->user_id,
                "Bukti tidak dikirim: {$check->branch?->name}", $message,
                route('store-checks.admin', ['date' => $check->business_date->toDateString(), 'branch_id' => $check->branch_id]));
            Audit::record('store_check', $check->id, 'escalated', $message);
            $this->lorium->send('store_check.escalated', $check->fresh(), $message);
            $stats['escalated']++;
        }

        $days = max(1, Rules::int('store_check_video_days'));
        $old = StoreCheck::whereNotNull('video_path')->whereNull('video_deleted_at')
            ->where('submitted_at', '<', $now->copy()->subDays($days))->get();
        foreach ($old as $check) {
            Storage::disk(self::DISK)->delete($check->video_path);
            $check->forceFill(['video_deleted_at' => $now])->save();
            $stats['videos_deleted']++;
        }

        return $stats;
    }

    /**
     * Jumlah anomali yang tidak dibuktikan (eskalasi) per karyawan bertugas dalam rentang tanggal.
     *
     * @param  array<int, int>|null  $userIds  null = semua karyawan
     * @return array<int, int> user_id => jumlah
     */
    public function escalationsByUser(?array $userIds, string $from, string $to): array
    {
        $counts = [];
        $checks = StoreCheck::where('anomaly_status', 'escalated')
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->get();
        foreach ($checks as $check) {
            foreach ($this->dutyUserIds($check) as $uid) {
                if ($userIds === null || in_array($uid, $userIds, true)) {
                    $counts[$uid] = ($counts[$uid] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }
}
