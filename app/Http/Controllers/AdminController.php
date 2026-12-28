<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\BranchStoreRequest;
use App\Http\Requests\Admin\BranchUpdateRequest;
use App\Http\Requests\Admin\ImportCommitRequest;
use App\Http\Requests\Admin\ImportPreviewRequest;
use App\Http\Requests\Admin\ManualAttendanceStoreRequest;
use App\Http\Requests\Admin\PersonStoreRequest;
use App\Http\Requests\Admin\PersonUpdateRequest;
use App\Http\Requests\Admin\PositionStoreRequest;
use App\Http\Requests\Admin\PositionUpdateRequest;
use App\Http\Requests\Admin\SettingsSaveRequest;
use App\Http\Requests\Admin\ShiftDirectReassignRequest;
use App\Http\Requests\Admin\ShiftExchangePeerRequest;
use App\Http\Requests\Admin\ShiftExchangeReviewRequest;
use App\Http\Requests\Admin\ShiftExchangeStoreRequest;
use App\Http\Requests\Admin\ShiftStoreRequest;
use App\Http\Requests\Admin\ShiftUpdateRequest;
use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\Branch;
use App\Models\Position;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\ShiftExchange;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\EmployeeImport;
use App\Services\HrGroup\KeycloakSyncService;
use App\Services\ShiftExchangeService;
use App\Services\ShiftService;
use App\Services\TimeTrackingSyncService;
use App\Support\Access;
use App\Support\Audit;
use App\Support\LoginRateLimiter;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    private function admin(): void
    {
        abort_unless(Access::admin(), 403);
    }

    private function canManageEmployees(): void
    {
        abort_unless(Access::canManageEmployees(), 403);
    }

    /**
     * Admin brand hanya boleh mengelola manajer/karyawan di cabang brand-nya.
     */
    private function canManagePerson(int $id): void
    {
        $this->canManageEmployees();
        abort_unless(Access::canTouchAccount(User::findOrFail($id)), 403);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private function personIdsInScope(array $ids): array
    {
        $ids = array_map('intval', $ids);

        return User::whereIn('id', $ids)->get()
            ->filter(fn (User $u) => Access::canTouchAccount($u))
            ->map(fn (User $u) => (int) $u->id)->values()->all();
    }

    public function people(Request $request)
    {
        $this->canManageEmployees();
        $branches = Access::scopedBranches();
        $positions = Position::orderBy('name')->get();

        $search = trim((string) $request->query('search'));
        $searchUsername = ltrim($search, '@');

        $query = User::with([
            'branch',
            'position',
            'shifts' => fn ($q) => $q->latest('start_at')->take(5),
            'leaveRequests' => fn ($q) => $q->latest('id')->take(5),
        ])
            ->when($search !== '', function ($q) use ($search, $searchUsername) {
                $q->where(function ($sub) use ($search, $searchUsername) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$searchUsername}%");
                });
            })
            ->when(Access::scopedBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::scopedBranchIds() ?: [-1]))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->query('branch_id')))
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->query('role')))
            ->when($request->filled('position_id'), fn ($q) => $q->where('position_id', $request->query('position_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('active', (int) $request->query('status')))
            ->orderBy('name');

        $people = $query->paginate(10)->withQueryString();

        return view('people', compact('branches', 'positions', 'people'));
    }

    public function branches(Request $request)
    {
        $this->admin();
        $query = Branch::withCount(['users', 'shifts'])
            ->with(['users' => fn ($q) => $q->take(5)])
            ->when($request->query('search'), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->orderBy('name');

        $branches = $query->paginate(10)->withQueryString();

        return view('branches', compact('branches'));
    }

    public function branchCreate()
    {
        $this->admin();

        return view('branches-create');
    }

    public function branchShow(int $id, TimeTrackingSyncService $sync)
    {
        $this->admin();
        $branch = Branch::withCount(['users', 'shifts'])
            ->with([
                'users' => fn ($q) => $q->with('position')->orderBy('name'),
                'shifts' => fn ($q) => $q->with(['user.position', 'attendance'])->latest('start_at')->take(10),
            ])
            ->findOrFail($id);

        $trackerConfigured = $sync->configured();
        $trackerServerUrl = $sync->publicUrl();
        $branchDevices = $trackerConfigured ? $sync->branchDevices($branch) : [];

        return view('branches-show', compact('branch', 'trackerConfigured', 'trackerServerUrl', 'branchDevices'));
    }

    public function branchAddDevice(Request $request, int $id, TimeTrackingSyncService $sync)
    {
        $this->admin();
        $branch = Branch::findOrFail($id);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
        ]);

        if (! $sync->configured()) {
            return back()->withErrors(['device' => 'Integrasi Time Tracking belum aktif di konfigurasi server.']);
        }

        $device = $sync->createBranchDevice($branch, $data['label']);
        if ($device === null) {
            return back()->withErrors(['device' => 'Tidak dapat menambahkan komputer ke Time Tracking saat ini. Coba lagi beberapa saat.']);
        }

        return back()->with('ok', "Komputer '{$device['label']}' berhasil ditambahkan untuk cabang {$branch->name}.");
    }

    public function branchEdit(int $id)
    {
        $this->admin();
        $branch = Branch::findOrFail($id);

        return view('branches-edit', compact('branch'));
    }

    public function branch(BranchStoreRequest $request)
    {
        $data = $request->validated();
        $branch = Branch::create($data + ['qr_secret' => Str::random(64)]);
        Audit::record('branch', $branch->id, 'create');

        return redirect()->route('branches.show', $branch->id)->with('ok', "Cabang {$branch->name} berhasil dibuat.");
    }

    public function branchUpdate(BranchUpdateRequest $request, int $id)
    {
        $branch = Branch::findOrFail($id);
        $data = $request->validated();
        $before = ['latitude' => $branch->latitude, 'longitude' => $branch->longitude, 'radius_m' => $branch->radius_m];
        $branch->update($data);
        Audit::record('branch', $branch->id, 'update', 'Area absensi diperbarui', $before, $data);

        return redirect()->route('branches.show', $branch->id)->with('ok', "Data cabang {$branch->name} berhasil diperbarui.");
    }

    public function branchDestroy(int $id)
    {
        $this->admin();
        $branch = Branch::withCount(['users', 'shifts'])->findOrFail($id);
        if ($branch->users_count > 0) {
            return back()->withErrors(['branch' => 'Cabang ' . $branch->name . ' tidak dapat dihapus karena masih menaungi ' . $branch->users_count . ' karyawan aktif. Pindahkan karyawan terlebih dahulu.']);
        }
        if ($branch->shifts_count > 0) {
            return back()->withErrors(['branch' => 'Cabang ' . $branch->name . ' memiliki riwayat jadwal shift dan tidak dapat dihapus demi integritas data audit.']);
        }

        $branchName = $branch->name;
        $branch->delete();
        Audit::record('branch', $id, 'delete', "Cabang {$branchName} dihapus oleh Super Admin.");

        return redirect()->route('branches.index')->with('ok', "Cabang {$branchName} berhasil dihapus.");
    }

    public function positions(Request $request)
    {
        $this->admin();
        $query = Position::withCount('users')
            ->with(['users' => fn ($q) => $q->take(5)])
            ->when($request->query('search'), fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->orderBy('name');

        $positions = $query->paginate(10)->withQueryString();

        return view('positions', compact('positions'));
    }

    public function positionCreate()
    {
        $this->admin();

        return view('positions-create');
    }

    public function positionShow(int $id)
    {
        $this->admin();
        $position = Position::withCount('users')
            ->with([
                'users' => fn ($q) => $q->with('branch')->orderBy('name'),
            ])
            ->findOrFail($id);

        return view('positions-show', compact('position'));
    }

    public function positionEdit(int $id)
    {
        $this->admin();
        $position = Position::findOrFail($id);

        return view('positions-edit', compact('position'));
    }

    public function position(PositionStoreRequest $request)
    {
        $data = $request->validated();
        $data['uses_pc'] = $request->has('uses_pc') ? $request->boolean('uses_pc') : true;
        $position = Position::create($data);
        Audit::record('position', $position->id, 'create');

        return redirect()->route('positions.show', $position->id)->with('ok', "Jabatan {$position->name} berhasil dibuat.");
    }

    public function positionUpdate(PositionUpdateRequest $request, int $id)
    {
        $this->admin();
        $position = Position::findOrFail($id);
        $before = $position->only(['name', 'uses_pc']);
        $data = $request->validated();
        $data['uses_pc'] = $request->has('uses_pc') ? $request->boolean('uses_pc') : (bool) $position->uses_pc;
        $position->update($data);
        $after = $position->fresh()->only(['name', 'uses_pc']);
        Audit::record('position', $position->id, 'update', "Jabatan {$position->name} diperbarui.", $before, $after);

        return redirect()->route('positions.show', $position->id)->with('ok', 'Data jabatan berhasil diperbarui.');
    }

    public function positionDestroy(int $id)
    {
        $this->admin();
        $position = Position::withCount('users')->findOrFail($id);
        if ($position->users_count > 0) {
            return back()->withErrors(['position' => 'Jabatan ' . $position->name . ' tidak dapat dihapus karena masih digunakan oleh ' . $position->users_count . ' karyawan aktif.']);
        }

        $posName = $position->name;
        $position->delete();
        Audit::record('position', $id, 'delete', "Jabatan {$posName} dihapus oleh Super Admin.");

        return redirect()->route('positions.index')->with('ok', "Jabatan {$posName} berhasil dihapus.");
    }

    public function personCreate()
    {
        $this->canManageEmployees();
        $branches = Access::scopedBranches();
        $positions = Position::orderBy('name')->get();

        return view('people-create', compact('branches', 'positions'));
    }

    public function personShow(int $id, TimeTrackingSyncService $sync)
    {
        if (! Access::manager()) {
            abort_unless($id === auth()->id(), 403, 'Anda hanya dapat melihat profil diri sendiri.');
        } elseif (! Access::admin()) {
            abort_unless(Access::employee($id), 403);
        }

        $person = User::with([
            'branch',
            'position',
            'manager',
            'subordinates',
            'onboardingCases',
            'documentInstances.signingRequests',
            'identitySubmissions',
            'livenessChecks',
            'shifts' => fn ($q) => $q->with(['branch', 'attendance'])->latest('start_at')->take(10),
            'leaveRequests' => fn ($q) => $q->latest('id')->take(10),
            'attendances' => fn ($q) => $q->with('shift.branch')->latest('checkin_at')->take(10),
        ])->findOrFail($id);
        if (\App\Services\WarningLetterService::canManageFor($person->id) || $person->id === auth()->id()) {
            $person->load('warningLetters');
        }

        $trackerConfigured = $sync->configured();
        $trackerServerUrl = $sync->publicUrl();
        $tracksPc = $person->tracksPc();
        $canViewTrackerToken = $trackerConfigured
            && $sync->shouldTrackPc($person)
            && (Access::admin() || $person->id === auth()->id());
        $trackerEmployee = $canViewTrackerToken ? $sync->employeeTracker($person) : null;

        return view('people-show', compact(
            'person',
            'trackerConfigured',
            'trackerServerUrl',
            'tracksPc',
            'canViewTrackerToken',
            'trackerEmployee'
        ));
    }

    public function syncTimeTracking(TimeTrackingSyncService $sync)
    {
        $this->admin();
        if (! $sync->configured()) {
            return back()->withErrors(['sync' => 'Integrasi Time Tracking belum aktif di konfigurasi server.']);
        }

        $res = $sync->syncAll();
        if (! $res['ok']) {
            return back()->withErrors(['sync' => 'Server Time Tracking belum dapat dihubungi saat ini. Pastikan layanan aktif lalu coba lagi.']);
        }

        return back()->with('ok', "Sinkronisasi selesai: {$res['branches']} cabang dan {$res['users']} akun karyawan/manajer diperbarui di Time Tracking.");
    }

    public function personRegenerateTrackerToken(int $id, TimeTrackingSyncService $sync)
    {
        $this->admin();
        $person = User::findOrFail($id);
        if (! $sync->shouldSyncUser($person)) {
            return back()->withErrors(['tracker' => 'Hanya akun Karyawan dan Manager yang memakai token Time Tracking.']);
        }
        if (! $person->tracksPc()) {
            return back()->withErrors(['tracker' => 'Karyawan ini berstatus Non-PC sehingga tidak memakai token Time Tracking.']);
        }

        $emp = $sync->regenerateEmployeeToken($person);
        if ($emp === null) {
            return back()->withErrors(['tracker' => 'Token desktop belum berhasil dibuat ulang. Pastikan server Time Tracking aktif lalu coba lagi.']);
        }

        return back()->with('ok', "Token desktop Time Tracking untuk {$person->name} berhasil diperbarui. Token lama tidak berlaku lagi.");
    }

    public function personEdit(int $id)
    {
        $this->canManagePerson($id);
        $person = User::findOrFail($id);
        $branches = Access::scopedBranches();
        $positions = Position::orderBy('name')->get();

        return view('people-edit', compact('person', 'branches', 'positions'));
    }

    public function person(PersonStoreRequest $request)
    {
        $data = $request->validated();
        $plainPassword = (string) $data['password'];
        $data['password'] = Hash::make($plainPassword);
        $data['active'] = true;
        $data['allow_all_branches'] = Access::brandAdmin() ? false : $request->boolean('allow_all_branches');
        $data['pc_tracking_override'] = array_key_exists('pc_tracking_override', $data) && $data['pc_tracking_override'] !== null
            ? (bool) $data['pc_tracking_override']
            : null;
        $data['brand_id'] = ($data['role'] ?? null) === 'brand_admin' ? ($data['brand_id'] ?? null) : null;
        $user = User::create($data);
        app(KeycloakSyncService::class)->syncCredentials($user, $plainPassword);
        Audit::record('user', $user->id, 'create');

        return redirect()->route('people.show', $user->id)->with('ok', "Karyawan {$user->name} berhasil didaftarkan.");
    }

    public function personUpdate(PersonUpdateRequest $request, int $id)
    {
        $person = User::findOrFail($id);
        $data = $request->validated();
        $data['brand_id'] = ($data['role'] ?? $person->role) === 'brand_admin' ? ($data['brand_id'] ?? $person->brand_id) : null;

        $plainPassword = ! empty($data['password']) ? (string) $data['password'] : null;
        if ($plainPassword !== null) {
            $data['password'] = Hash::make($plainPassword);
        } else {
            unset($data['password']);
        }

        if (! empty($data['reset_device'])) {
            $data['device_hash'] = null;
        }
        unset($data['reset_device']);

        $data['allow_all_branches'] = Access::brandAdmin() ? (bool) $person->allow_all_branches : $request->boolean('allow_all_branches');
        if ($request->has('pc_tracking_override')) {
            $data['pc_tracking_override'] = array_key_exists('pc_tracking_override', $data) && $data['pc_tracking_override'] !== null
                ? (bool) $data['pc_tracking_override']
                : null;
        } else {
            unset($data['pc_tracking_override']);
        }

        $trackedFields = ['name', 'email', 'branch_id', 'allow_all_branches', 'pc_tracking_override', 'position_id', 'role', 'schedule_type', 'base_salary', 'bank_name', 'bank_account_number', 'bank_account_name', 'active', 'is_test', 'employment_status', 'training_allowance'];
        $before = $person->only($trackedFields);
        $person->update($data);
        if ($plainPassword !== null) {
            if ($person->id !== auth()->id()) {
                $person->revokeAllAccess();
            }
            app(KeycloakSyncService::class)->syncCredentials($person->fresh(), $plainPassword);
        }
        $after = $person->fresh()->only($trackedFields);

        $hasSalaryChange = (int) ($before['base_salary'] ?? 0) !== (int) ($after['base_salary'] ?? 0);
        $reason = $hasSalaryChange
            ? 'Data HR dan gaji pokok diperbarui dari Rp ' . number_format((float) ($before['base_salary'] ?? 0), 0, ',', '.') . ' ke Rp ' . number_format((float) ($after['base_salary'] ?? 0), 0, ',', '.')
            : "Data HR karyawan {$person->name} diperbarui oleh Super Admin.";

        Audit::record('user', $person->id, 'update', $reason, $before, $after);

        return redirect()->route('people.show', $person->id)->with('ok', "Data karyawan {$person->name} berhasil diperbarui.");
    }

    public function personToggleStatus(int $id)
    {
        $this->canManagePerson($id);
        $person = User::findOrFail($id);
        if ($person->id === auth()->id()) {
            return back()->withErrors(['person' => 'Anda tidak dapat mengubah status akun Anda sendiri.']);
        }

        $newActive = ! $person->active;
        $person->update([
            'active' => $newActive,
            'ended_at' => $newActive ? null : now('Asia/Jakarta')->toDateString(),
        ]);
        $statusStr = $newActive ? 'diaktifkan' : 'dinonaktifkan';
        Audit::record('user', $person->id, 'status_change', "Status akun karyawan {$person->name} {$statusStr} oleh Super Admin.");

        return back()->with('ok', "Akun {$person->name} berhasil {$statusStr}.");
    }

    public function personResetPassword(int $id)
    {
        $this->canManagePerson($id);
        $person = User::findOrFail($id);
        if ($person->id === auth()->id()) {
            return back()->withErrors(['person' => 'Untuk alasan keamanan, Anda tidak dapat mereset password akun Anda sendiri melalui fitur ini. Silakan gunakan menu ubah kata sandi profil.']);
        }

        // Password sementara acak per reset (bukan lagi 12345678 yang bisa ditebak rekan kerja).
        $temp = self::temporaryPassword();
        $person->forceFill([
            'password' => Hash::make($temp),
            'must_change_password' => true,
        ])->save();
        $person->revokeAllAccess();
        app(KeycloakSyncService::class)->syncCredentials($person, $temp);

        Audit::record('user', $person->id, 'reset_password', "Password akun {$person->name} direset ke password sementara oleh " . auth()->user()->name . '.');

        return back()->with('ok', "Password sementara untuk {$person->name}: {$temp} (sampaikan langsung ke karyawan; wajib diganti saat login pertama).")
            ->with('temp_passwords', [$person->name => $temp]);
    }

    public function peopleBulkResetPassword(Request $request)
    {
        $this->canManageEmployees();
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:users,id',
        ], [
            'user_ids.required' => 'Pilih setidaknya satu karyawan untuk direset.',
            'user_ids.min' => 'Pilih setidaknya satu karyawan untuk direset.',
            'user_ids.*.exists' => 'Data karyawan yang dipilih tidak ditemukan dalam sistem.',
        ]);

        $userIds = array_values(array_filter($this->personIdsInScope($validated['user_ids']), fn ($id) => (int) $id !== auth()->id()));

        if (empty($userIds)) {
            return back()->withErrors(['bulk' => 'Tidak ada akun karyawan valid yang dapat direset (akun Anda sendiri dikecualikan).']);
        }

        $users = User::whereIn('id', $userIds)->get();
        $temps = [];
        foreach ($users as $user) {
            $temps[$user->id] = self::temporaryPassword();
        }

        DB::transaction(function () use ($users, $temps) {
            foreach ($users as $user) {
                $user->forceFill([
                    'password' => Hash::make($temps[$user->id]),
                    'must_change_password' => true,
                ])->save();
                $user->revokeAllAccess();
                Audit::record('user', $user->id, 'reset_password', "Password akun {$user->name} direset massal ke password sementara oleh " . auth()->user()->name . '.');
            }
        });

        $syncService = app(KeycloakSyncService::class);
        $shown = [];
        foreach ($users as $user) {
            $syncService->syncCredentials($user, $temps[$user->id]);
            $shown[$user->name] = $temps[$user->id];
        }

        $count = $users->count();

        return back()->with('ok', "Password untuk {$count} karyawan direset ke password sementara (daftar di bawah, hanya tampil sekali). Karyawan wajib mengganti kata sandi saat login pertama.")
            ->with('temp_passwords', $shown);
    }

    /** Password sementara mudah dibaca (tanpa 0/O/1/l), 10 karakter. */
    public static function temporaryPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    public function personResetRateLimit(int $id, KeycloakSyncService $sync)
    {
        $this->canManagePerson($id);
        $person = User::findOrFail($id);
        $result = LoginRateLimiter::clearForUser($person);
        $dailyDose = $sync->resetDailyDoseRateLimit($person);

        Audit::record(
            'user',
            $person->id,
            'reset_rate_limit',
            "Batas percobaan login (rate limit) akun {$person->name} direset oleh Admin.",
            null,
            array_merge($result, ['dailydose' => $dailyDose])
        );

        if ($dailyDose['configured'] && $dailyDose['ok']) {
            return back()->with('ok', "Batas percobaan login (rate limit) untuk {$person->name} di HRD dan Daily Dose berhasil direset.");
        }

        if ($dailyDose['configured'] && ! $dailyDose['ok']) {
            return back()->with('ok', "Rate limit HRD untuk {$person->name} berhasil direset, namun sinkronisasi reset ke Daily Dose belum berhasil dihubungi.");
        }

        return back()->with('ok', "Batas percobaan login (rate limit) untuk {$person->name} berhasil direset. Karyawan dapat langsung mencoba masuk kembali.");
    }

    public function peopleBulkResetRateLimit(Request $request, KeycloakSyncService $sync)
    {
        $this->canManageEmployees();
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:users,id',
        ], [
            'user_ids.required' => 'Pilih setidaknya satu karyawan untuk direset rate limit-nya.',
            'user_ids.min' => 'Pilih setidaknya satu karyawan untuk direset rate limit-nya.',
            'user_ids.*.exists' => 'Data karyawan yang dipilih tidak ditemukan dalam sistem.',
        ]);

        $userIds = $this->personIdsInScope($validated['user_ids']);
        if (empty($userIds)) {
            return back()->withErrors(['bulk' => 'Tidak ada akun karyawan yang termasuk dalam cakupan akses Anda untuk direset rate limit-nya.']);
        }

        $users = User::whereIn('id', $userIds)->get();
        $ddConfigured = false;
        $ddFailed = 0;

        foreach ($users as $user) {
            $result = LoginRateLimiter::clearForUser($user);
            $dailyDose = $sync->resetDailyDoseRateLimit($user);
            if ($dailyDose['configured']) {
                $ddConfigured = true;
                if (! $dailyDose['ok']) {
                    $ddFailed++;
                }
            }
            Audit::record(
                'user',
                $user->id,
                'reset_rate_limit',
                "Batas percobaan login (rate limit) akun {$user->name} direset massal oleh Admin.",
                null,
                array_merge($result, ['dailydose' => $dailyDose])
            );
        }

        $count = $users->count();
        if ($ddConfigured && $ddFailed === 0) {
            return back()->with('ok', "Batas percobaan login (rate limit) untuk {$count} karyawan terpilih di HRD dan Daily Dose berhasil direset.");
        }

        if ($ddConfigured && $ddFailed > 0) {
            return back()->with('ok', "Rate limit HRD untuk {$count} karyawan terpilih berhasil direset, namun {$ddFailed} akun gagal disinkronkan ke Daily Dose.");
        }

        return back()->with('ok', "Batas percobaan login (rate limit) untuk {$count} karyawan terpilih berhasil direset.");
    }

    protected function buildUniqueUsername(User $user): string
    {
        $cleanName = Str::lower(preg_replace('/[^a-zA-Z0-9]/', '', Str::ascii($user->name)));
        if ($cleanName === '') {
            $cleanName = 'karyawan' . $user->id;
        }

        $branch = $user->branch ?: ($user->branch_id ? Branch::find($user->branch_id) : null);
        if ($branch) {
            $branchCode = $branch->code ?: $branch->name;
            $cleanBranch = Str::lower(preg_replace('/[^a-zA-Z0-9]/', '', Str::ascii($branchCode)));
            if ($cleanBranch === '') {
                $cleanBranch = 'cabang';
            }
        } else {
            $cleanBranch = 'pusat';
        }

        $base = "{$cleanName}_{$cleanBranch}";
        $candidate = $base;
        $counter = 1;

        while (User::where('username', $candidate)->where('id', '!=', $user->id)->exists()) {
            $counter++;
            $candidate = "{$base}_{$counter}";
        }

        return $candidate;
    }

    public function personGenerateUsername(int $id)
    {
        $this->canManagePerson($id);
        $person = User::with('branch')->findOrFail($id);
        $oldUsername = $person->username;
        $newUsername = $this->buildUniqueUsername($person);

        $person->update([
            'username' => $newUsername,
        ]);

        Audit::record('user', $person->id, 'generate_username', "Username akun {$person->name} di-generate menjadi '{$newUsername}'.", ['old_username' => $oldUsername], ['new_username' => $newUsername]);

        return back()->with('ok', "Username untuk {$person->name} berhasil di-generate menjadi '{$newUsername}'.");
    }

    public function peopleBulkGenerateUsername(Request $request)
    {
        $this->canManageEmployees();
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:users,id',
        ], [
            'user_ids.required' => 'Pilih setidaknya satu karyawan untuk di-generate username.',
            'user_ids.min' => 'Pilih setidaknya satu karyawan untuk di-generate username.',
            'user_ids.*.exists' => 'Data karyawan yang dipilih tidak ditemukan dalam sistem.',
        ]);

        $userIds = $this->personIdsInScope($validated['user_ids']);
        $users = User::with('branch')->whereIn('id', $userIds)->get();

        DB::transaction(function () use ($users) {
            foreach ($users as $user) {
                $oldUsername = $user->username;
                $newUsername = $this->buildUniqueUsername($user);

                $user->update([
                    'username' => $newUsername,
                ]);

                Audit::record('user', $user->id, 'generate_username', "Username akun {$user->name} di-generate massal menjadi '{$newUsername}'.", ['old_username' => $oldUsername], ['new_username' => $newUsername]);
            }
        });

        $count = $users->count();

        return back()->with('ok', "Username untuk {$count} karyawan terpilih berhasil di-generate / direset ke format standar namakaryawan_cabang.");
    }

    public function personDestroy(int $id)
    {
        $this->canManagePerson($id);
        $person = User::withCount(['attendances', 'payrollLines', 'shifts'])->findOrFail($id);
        if ($person->id === auth()->id()) {
            return back()->withErrors(['person' => 'Anda tidak dapat menghapus akun Anda sendiri.']);
        }

        $hasHistory = $person->attendances_count > 0 || $person->payroll_lines_count > 0 || $person->shifts_count > 0;

        // Karyawan aktif yang memiliki riwayat tetap dinonaktifkan secara aman demi integritas audit
        if ($person->active && $hasHistory) {
            $person->update([
                'active' => false,
                'ended_at' => $person->ended_at ?: now('Asia/Jakarta')->toDateString(),
            ]);
            Audit::record('user', $person->id, 'deactivate', "Akun {$person->name} dinonaktifkan secara aman karena memiliki riwayat audit absensi/shift/payroll.");

            return back()->with('ok', "Karyawan {$person->name} memiliki riwayat data absensi/shift/payroll historis. Akun telah dinonaktifkan secara aman demi integritas audit.");
        }

        $name = $person->name;
        $email = $person->email;
        $wasActive = (bool) $person->active;

        DB::transaction(function () use ($person): void {
            $shiftIds = Shift::where('user_id', $person->id)->pluck('id');

            // Hapus child yang memiliki FK restrictOnDelete terhadap shifts sebelum menghapus shift & user
            ShiftExchange::where('requester_id', $person->id)
                ->orWhere('replacement_id', $person->id)
                ->when($shiftIds->isNotEmpty(), fn ($q) => $q->orWhereIn('requester_shift_id', $shiftIds)->orWhereIn('target_shift_id', $shiftIds))
                ->delete();

            AttendanceException::where('user_id', $person->id)
                ->when($shiftIds->isNotEmpty(), fn ($q) => $q->orWhereIn('shift_id', $shiftIds))
                ->delete();

            Attendance::where('user_id', $person->id)
                ->when($shiftIds->isNotEmpty(), fn ($q) => $q->orWhereIn('shift_id', $shiftIds))
                ->delete();

            if ($shiftIds->isNotEmpty()) {
                Shift::whereIn('id', $shiftIds)->delete();
            }

            $person->tokens()->delete();
            $person->delete();
        });

        Audit::record(
            'user',
            $id,
            'delete',
            "Akun karyawan {$name} dihapus secara permanen.",
            ['name' => $name, 'email' => $email, 'was_active' => $wasActive, 'had_history' => $hasHistory],
            null
        );

        $fromDetailPage = preg_match("#/people/{$id}(?:\?|$)#", (string) url()->previous()) === 1;
        $redirect = $fromDetailPage ? redirect()->route('people') : back();

        return $redirect->with('ok', "Karyawan {$name} berhasil dihapus secara permanen.");
    }


    public function shifts(Request $request)
    {
        abort_unless(Access::manager(), 403);
        $branches = Access::scopedBranches();
        $people = User::active()->whereIn('role', ['employee', 'manager'])
            ->when(Access::listBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->orderBy('name')->get();

        $search = trim((string) $request->query('search'));
        $searchUsername = ltrim($search, '@');

        $query = Shift::with(['user.position', 'user.branch', 'branch', 'attendance'])
            ->when(Access::listBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->when((Access::admin() || Access::brandAdmin()) && $request->filled('branch_id'), fn ($q) => $q->where('branch_id', (int) $request->query('branch_id')))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($search !== '', function ($q) use ($search, $searchUsername) {
                $q->whereHas('user', function ($u) use ($search, $searchUsername) {
                    $u->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$searchUsername}%");
                });
            })
            ->when($request->query('date_from'), fn ($q, $d) => $q->whereDate('start_at', '>=', $d))
            ->when($request->query('date_to'), fn ($q, $d) => $q->whereDate('start_at', '<=', $d))
            ->orderBy('start_at', 'desc');

        $shifts = $query->paginate(10)->withQueryString();

        return view('shifts', compact('branches', 'people', 'shifts'));
    }

    public function shiftsCalendar(Request $request)
    {
        abort_unless(auth()->check(), 403);

        $monthParam = trim((string) $request->query('month', ''));
        try {
            $currentMonth = $monthParam !== '' ? Carbon::createFromFormat('!Y-m', $monthParam, 'Asia/Jakarta') : now('Asia/Jakarta');
        } catch (\Throwable) {
            $currentMonth = now('Asia/Jakarta');
        }

        $monthStr = $currentMonth->format('Y-m');
        $startOfMonth = $currentMonth->copy()->startOfMonth();
        $endOfMonth = $currentMonth->copy()->endOfMonth();

        // Rentang grid kalender (Senin s/d Minggu)
        $gridStart = $startOfMonth->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $endOfMonth->copy()->endOfWeek(Carbon::SUNDAY);

        $branches = Access::scopedBranches();
        $selectedBranchId = Access::admin()
            ? ($request->filled('branch_id') ? (int) $request->query('branch_id') : null)
            : (Access::brandAdmin()
                ? ($request->filled('branch_id') && Access::branch((int) $request->query('branch_id')) ? (int) $request->query('branch_id') : null)
                : (int) auth()->user()->branch_id);

        $people = User::with('position')->active()->whereIn('role', ['employee', 'manager'])
            ->when(Access::listBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->when((Access::admin() || Access::brandAdmin()) && $selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
            ->orderBy('name')->get();

        $mode = in_array($request->query('mode'), ['schedule', 'attendance'], true) ? $request->query('mode') : 'schedule';
        $attendanceStatus = trim((string) $request->query('attendance_status', ''));

        $isManager = Access::manager();
        $isEmployee = ! $isManager;

        // Tentukan lingkup tampilan & user_id filter
        $scope = trim((string) $request->query('scope', ''));
        if ($isEmployee) {
            // Default untuk karyawan adalah melihat jadwal & presensi miliknya sendiri ('me')
            if ($scope === 'branch') {
                $selectedUserId = $request->filled('user_id') ? (int) $request->query('user_id') : null;
            } else {
                $scope = 'me';
                $selectedUserId = (int) auth()->id();
            }
        } else {
            $selectedUserId = $request->filled('user_id') ? (int) $request->query('user_id') : null;
            $scope = $selectedUserId ? 'single' : ($scope === 'branch' ? 'branch' : 'all');
        }

        $query = Shift::with(['user.position', 'user.branch', 'position', 'branch', 'attendance', 'exceptions'])
            ->whereBetween('start_at', [$gridStart->toDateTimeString(), $gridEnd->toDateTimeString()])
            ->when(Access::listBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->when((Access::admin() || Access::brandAdmin()) && $selectedBranchId, fn ($q) => $q->where('branch_id', $selectedBranchId))
            ->when($selectedUserId !== null, fn ($q) => $q->where('user_id', $selectedUserId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($attendanceStatus !== '', function ($q) use ($attendanceStatus) {
                if ($attendanceStatus === 'present') {
                    $q->whereHas('attendance', fn ($a) => $a->where('status', 'present'));
                } elseif ($attendanceStatus === 'late') {
                    $q->whereHas('attendance', fn ($a) => $a->where('status', 'late'));
                } elseif ($attendanceStatus === 'absent') {
                    $q->where(function ($sub) {
                        $sub->whereHas('attendance', fn ($a) => $a->where('status', 'absent'))
                            ->orWhere(function ($noAtt) {
                                $noAtt->doesntHave('attendance')
                                    ->where('end_at', '<', now('Asia/Jakarta'));
                            });
                    });
                } elseif ($attendanceStatus === 'on_duty') {
                    $q->whereHas('attendance', fn ($a) => $a->whereNotNull('checkin_at')->whereNull('checkout_at'));
                } elseif ($attendanceStatus === 'early_checkout') {
                    $q->whereHas('attendance', fn ($a) => $a->where('status', 'early_checkout'));
                } elseif ($attendanceStatus === 'pending_exception') {
                    $q->whereHas('exceptions', fn ($e) => $e->where('status', 'pending'));
                }
            })
            ->orderBy('start_at');

        $shifts = $query->get();
        // Satu query untuk semua izin/cuti/sakit yang disetujui (kalender tidak menampilkannya sebagai Alfa).
        \App\Support\LeaveLookup::preload($shifts->pluck('user_id')->filter()->unique()->all());

        // Kelompokkan per Y-m-d
        $groupedShifts = $shifts->groupBy(fn ($s) => $s->start_at->toDateString());

        // Hitung ringkasan statistik presensi per tanggal & total bulanan
        $attendanceSummaryByDate = [];
        $monthSummary = [
            'total_shifts'      => $shifts->count(),
            'total_present'     => 0,
            'total_late'        => 0,
            'total_absent'      => 0,
            'total_on_duty'     => 0,
            'total_exceptions'  => 0,
        ];

        foreach ($groupedShifts as $dStr => $dayShiftsList) {
            $presentCount = 0;
            $lateCount = 0;
            $absentCount = 0;
            $onDutyCount = 0;
            $pendingExceptionCount = 0;

            foreach ($dayShiftsList as $s) {
                $att = $s->attendance;
                if ($s->exceptions->where('status', 'pending')->isNotEmpty()) {
                    $pendingExceptionCount++;
                }

                if ($att) {
                    if ($att->status === 'present') {
                        $presentCount++;
                    } elseif ($att->status === 'late') {
                        $lateCount++;
                    } elseif ($att->status === 'absent') {
                        $absentCount++;
                    } elseif ($att->status === 'early_checkout') {
                        $lateCount++;
                    }

                    if ($att->checkin_at && ! $att->checkout_at) {
                        $onDutyCount++;
                    }
                } else {
                    // Draf dan hari cuti/izin/sakit yang disetujui bukan Alfa.
                    if ($s->end_at && Carbon::parse($s->end_at, 'Asia/Jakarta')->isPast()
                        && ($s->status ?? 'approved') === 'approved'
                        && ! ($s->user_id && \App\Support\LeaveLookup::on((int) $s->user_id, substr((string) $s->start_at, 0, 10)))) {
                        $absentCount++;
                    }
                }
            }

            $attendanceSummaryByDate[$dStr] = [
                'total_shifts'      => $dayShiftsList->count(),
                'present'           => $presentCount,
                'late'              => $lateCount,
                'absent'            => $absentCount,
                'on_duty'           => $onDutyCount,
                'pending_exception' => $pendingExceptionCount,
            ];

            $monthSummary['total_present']    += $presentCount;
            $monthSummary['total_late']       += $lateCount;
            $monthSummary['total_absent']     += $absentCount;
            $monthSummary['total_on_duty']    += $onDutyCount;
            $monthSummary['total_exceptions'] += $pendingExceptionCount;
        }

        // Lightweight dictionary untuk single dynamic modal rendering (< 60 KB vs 20 MB HTML)
        $shiftsMap = $shifts->mapWithKeys(function ($s) use ($isEmployee) {
            $att = $s->attendance;
            $startHour = (int) $s->start_at->format('H');
            $isShift1 = $startHour < 12;
            $isPast = Carbon::parse($s->end_at, 'Asia/Jakarta')->isPast();
            $canClaim = $s->isOpenSlot && (Access::admin() || Access::manager() || (! $s->position_id || $s->position_id === auth()->user()?->position_id));
            $canExchange = ! $s->isOpenSlot && ! $att && (Access::admin() || Access::manager() || $s->user_id === auth()->id());
            $canReassign = ! $s->isOpenSlot && ! $att && (Access::admin() || Access::manager());

            return [$s->id => [
                'id'                 => $s->id,
                'isOpenSlot'         => (bool) $s->isOpenSlot,
                'positionName'       => (string) ($s->positionName ?? ($s->position?->name ?? 'Staf')),
                'userName'           => (string) ($s->user?->name ?? 'Karyawan'),
                'userEmail'          => (string) ($s->user?->email ?? ''),
                'userId'             => $s->user_id,
                'branchName'         => (string) ($s->branch?->name ?? '-'),
                'branchCode'         => (string) ($s->branch?->code ?? '-'),
                'isShift1'           => $isShift1,
                'shiftTypeLabel'     => $isShift1 ? 'Shift 1 (Pagi)' : 'Shift 2 (Siang)',
                'shiftDateFormatted' => \Carbon\Carbon::parse($s->start_at)->translatedFormat('l, d F Y'),
                'shiftTimeFormatted' => $s->start_at->format('H:i') . ' - ' . $s->end_at->format('H:i') . ' WIB',
                'startTime'          => $s->start_at->format('H:i'),
                'endTime'            => $s->end_at->format('H:i'),
                'isApproved'         => $s->status === 'approved',
                'statusLabel'        => $s->status === 'approved' ? 'Shift Disetujui' : 'Draf Shift',
                'hasAttendance'      => $att !== null,
                'attendanceStatus'   => $att ? strtoupper($att->status) : null,
                'checkinAt'          => $att?->checkin_at ? \Carbon\Carbon::parse($att->checkin_at)->format('H:i:s') : null,
                'checkoutAt'         => $att?->checkout_at ? \Carbon\Carbon::parse($att->checkout_at)->format('H:i:s') : null,
                'lateUnits'          => (int) ($att?->late_units ?? 0),
                'lateMinutes'        => (int) (($att?->late_units ?? 0) * 15),
                'lateFee'            => number_format(($att?->late_units ?? 0) * 10000, 0, ',', '.'),
                'isPast'             => $isPast,
                'canExchange'        => $canExchange,
                'canReassign'        => $canReassign,
                'canClaim'           => $canClaim,
                'showUrl'            => route('shifts.show', $s->id),
            ]];
        });

        $mobileShiftsByDate = [];
        foreach ($groupedShifts as $dStr => $dayList) {
            $mobileShiftsByDate[$dStr] = $dayList->map(function ($s) {
                $att = $s->attendance;
                $startHour = (int) $s->start_at->format('H');
                $isShift1 = $startHour < 12;
                return [
                    'id'           => $s->id,
                    'start_at'     => $s->start_at->toDateTimeString(),
                    'end_at'       => $s->end_at->toDateTimeString(),
                    'user'         => $s->user ? ['name' => $s->user->name, 'position' => $s->user->position ? ['name' => $s->user->position->name] : null] : null,
                    'branch'       => $s->branch ? ['name' => $s->branch->name] : null,
                    'attendance'   => $att ? [
                        'status'      => $att->status,
                        'checkin_at'  => $att->checkin_at ? (string) $att->checkin_at : null,
                        'checkout_at' => $att->checkout_at ? (string) $att->checkout_at : null,
                    ] : null,
                    'status'       => $s->status,
                    'isOpenSlot'   => (bool) $s->isOpenSlot,
                    'positionName' => $s->positionName,
                ];
            })->values()->all();
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success'                    => true,
                'month'                      => $monthStr,
                'mode'                       => $mode,
                'scope'                      => $scope,
                'selected_user_id'           => $selectedUserId,
                'month_summary'              => $monthSummary,
                'attendance_summary_by_date' => $attendanceSummaryByDate,
                'data'                       => $shifts,
            ]);
        }

        $prevMonth = $currentMonth->copy()->subMonth()->format('Y-m');
        $nextMonth = $currentMonth->copy()->addMonth()->format('Y-m');

        $selectedDateParam = trim((string) $request->query('date', ''));
        $todayStr = now('Asia/Jakarta')->toDateString();
        if ($selectedDateParam !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDateParam)) {
            $selectedDate = $selectedDateParam;
        } elseif ($currentMonth->isSameMonth(now('Asia/Jakarta'))) {
            $selectedDate = $todayStr;
        } else {
            $selectedDate = $startOfMonth->toDateString();
        }

        $userBranchId = Access::admin() ? ($selectedBranchId ?: auth()->user()->branch_id) : (int) auth()->user()->branch_id;
        $openSlots = Shift::with(['position', 'branch'])
            ->whereNull('user_id')
            ->when($userBranchId, fn ($q) => $q->where('branch_id', $userBranchId))
            ->whereBetween('start_at', [$gridStart->toDateTimeString(), $gridEnd->toDateTimeString()])
            ->when($isEmployee && auth()->user()->position_id, function ($q) {
                $posId = auth()->user()->position_id;
                $q->where(fn ($sub) => $sub->where('position_id', $posId)->orWhereNull('position_id'));
            })
            ->whereDoesntHave('exchanges', function ($q) {
                $q->whereIn('status', ['pending_peer', 'pending_manager']);
            })
            ->orderBy('start_at')
            ->get();

        $candidateShifts = Shift::with(['user.position', 'position', 'branch'])
            ->whereBetween('start_at', [$gridStart->toDateTimeString(), $gridEnd->toDateTimeString()])
            ->when($userBranchId, fn ($q) => $q->where('branch_id', $userBranchId))
            ->whereNotNull('user_id')
            ->where('status', 'approved')
            ->doesntHave('attendance')
            ->orderBy('start_at')
            ->get();

        return view('shifts-calendar', compact(
            'branches', 'people', 'shifts', 'groupedShifts', 'shiftsMap', 'mobileShiftsByDate',
            'currentMonth', 'monthStr', 'prevMonth', 'nextMonth',
            'gridStart', 'gridEnd', 'selectedBranchId',
            'mode', 'attendanceStatus', 'attendanceSummaryByDate', 'monthSummary', 'selectedDate',
            'selectedUserId', 'scope', 'isEmployee', 'openSlots', 'candidateShifts'
        ));
    }

    public function shiftExchanges(Request $request)
    {
        $user = auth()->user();

        $query = ShiftExchange::with([
            'requester.position', 'requester.branch',
            'replacement.position', 'replacement.branch',
            'requesterShift.branch', 'targetShift.branch', 'targetShift.position',
            'branch', 'reviewer'
        ])
        ->when(! Access::manager(), fn ($q) => $q->forUser($user->id))
        ->when(Access::manager() && ! Access::admin(), fn ($q) => $q->where('branch_id', $user->branch_id))
        ->when((Access::admin() || Access::brandAdmin()) && $request->filled('branch_id'), fn ($q) => $q->where('branch_id', (int) $request->query('branch_id')))
        ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
        ->when($request->filled('search'), function ($q) use ($request) {
            $s = trim((string) $request->query('search'));
            $q->where(function ($sub) use ($s) {
                $sub->whereHas('requester', fn ($u) => $u->where('name', 'like', "%{$s}%"))
                    ->orWhereHas('replacement', fn ($u) => $u->where('name', 'like', "%{$s}%"))
                    ->orWhere('reason', 'like', "%{$s}%");
            });
        })
        ->latest('id');

        $exchanges = $query->paginate(10)->withQueryString();
        $branches = Access::scopedBranches();

        $userBranchId = Access::admin()
            ? ($request->filled('branch_id') ? (int) $request->query('branch_id') : ($user->branch_id ? (int) $user->branch_id : null))
            : (int) $user->branch_id;

        $myUpcomingShifts = Shift::with(['branch', 'position'])
            ->where('user_id', $user->id)
            ->where('start_at', '>=', now('Asia/Jakarta')->subHours(2))
            ->where('status', 'approved')
            ->doesntHave('attendance')
            ->orderBy('start_at')
            ->get();

        $colleagues = User::active()
            ->whereIn('role', ['employee', 'manager'])
            ->when($userBranchId, fn ($q) => $q->where('branch_id', $userBranchId))
            ->where('id', '!=', $user->id)
            ->orderBy('name')
            ->get();

        $candidateShifts = Shift::with(['user.position', 'position', 'branch'])
            ->where('start_at', '>=', now('Asia/Jakarta')->subHours(2))
            ->where('start_at', '<=', now('Asia/Jakarta')->addDays(45))
            ->when($userBranchId, fn ($q) => $q->where('branch_id', $userBranchId))
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $user->id)
            ->where('status', 'approved')
            ->doesntHave('attendance')
            ->orderBy('start_at')
            ->get();

        $openSlots = $user->branch_id
            ? app(ShiftExchangeService::class)->getAvailableOpenSlots($user)
            : Shift::with(['branch', 'position'])
                ->whereNull('user_id')
                ->where('end_at', '>', now('Asia/Jakarta'))
                ->when($userBranchId, fn ($q) => $q->where('branch_id', $userBranchId))
                ->whereDoesntHave('exchanges', fn ($q) => $q->whereIn('status', ['pending_peer', 'pending_manager']))
                ->orderBy('start_at')
                ->take(30)
                ->get();

        return view('shifts-exchange', compact(
            'exchanges',
            'branches',
            'myUpcomingShifts',
            'colleagues',
            'candidateShifts',
            'openSlots'
        ));
    }

    public function shiftExchangeStore(ShiftExchangeStoreRequest $request, int $id, ShiftExchangeService $service)
    {
        $shift = Shift::with('branch')->findOrFail($id);

        if (! Access::admin() && ! Access::manager()) {
            abort_unless($shift->user_id === auth()->id(), 403, 'Anda hanya dapat mengajukan permohonan untuk shift milik Anda sendiri.');
        }

        $data = $request->validated();

        if ($data['type'] === 'replacement') {
            $replacement = User::findOrFail((int) $data['replacement_id']);
            $service->requestReplacement(auth()->user(), $shift, $replacement, $data['reason']);
            $msg = 'Permohonan penggantian shift berhasil diajukan dan menunggu persetujuan rekan.';
        } elseif ($data['type'] === 'swap') {
            $targetShift = Shift::with('user')->findOrFail((int) $data['target_shift_id']);
            $service->requestSwap(auth()->user(), $shift, $targetShift, $data['reason']);
            $msg = 'Permohonan pertukaran jadwal berhasil diajukan dan menunggu persetujuan rekan.';
        } else {
            // change_shift atau change_off_day
            $targetShift = Shift::with(['position', 'branch'])->findOrFail((int) $data['target_shift_id']);
            $service->requestOpenSlotExchange(
                auth()->user(),
                $data['type'],
                $targetShift,
                $shift,
                $data['reason'],
                $data['target_date'] ?? null
            );
            $msg = ($data['type'] === 'change_shift' ? 'Permohonan ganti shift ke jadwal kosong' : 'Permohonan ganti libur ke jadwal kosong') . ' berhasil diajukan dan menunggu persetujuan Super Admin / HRD.';
        }

        return redirect()->route('shifts.exchanges')->with('ok', $msg);
    }

    public function shiftExchangeOpenSlotStore(ShiftExchangeStoreRequest $request, ShiftExchangeService $service)
    {
        $data = $request->validated();
        $targetShift = Shift::with(['position', 'branch'])->findOrFail((int) $data['target_shift_id']);
        $reqShift = ! empty($data['requester_shift_id']) ? Shift::findOrFail((int) $data['requester_shift_id']) : null;

        if (! Access::admin() && ! Access::manager()) {
            if ($reqShift) {
                abort_unless($reqShift->user_id === auth()->id(), 403, 'Shift asal harus milik Anda sendiri.');
            }
        }

        try {
            $service->requestOpenSlotExchange(
                auth()->user(),
                $data['type'],
                $targetShift,
                $reqShift,
                $data['reason'],
                $data['target_date'] ?? null,
                ! empty($data['user_id']) ? (int) $data['user_id'] : null
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $msg = ($data['type'] === 'change_shift' ? 'Permohonan ganti shift ke jadwal kosong' : 'Permohonan ganti libur ke jadwal kosong') . ' berhasil diajukan dan menunggu persetujuan Super Admin / HRD.';

        return redirect()->route('shifts.exchanges')->with('ok', $msg);
    }

    public function shiftExchangePeerRespond(ShiftExchangePeerRequest $request, int $id, ShiftExchangeService $service)
    {
        $exchange = ShiftExchange::findOrFail($id);
        $data = $request->validated();
        $isAccept = $data['action'] === 'accept';

        $service->peerRespond($exchange, auth()->user(), $isAccept, $data['note'] ?? null);

        $msg = $isAccept
            ? 'Anda telah menyetujui pergantian shift. Menunggu persetujuan manajerial.'
            : 'Anda telah menolak permohonan pergantian shift.';

        return back()->with('ok', $msg);
    }

    public function shiftExchangeReview(ShiftExchangeReviewRequest $request, int $id, ShiftExchangeService $service)
    {
        $exchange = ShiftExchange::findOrFail($id);
        $data = $request->validated();
        $isApprove = $data['decision'] === 'approve';

        $service->managerReview($exchange, auth()->user(), $isApprove, $data['note'] ?? null);

        $msg = $isApprove
            ? 'Permohonan pergantian shift berhasil disetujui dan jadwal telah diperbarui.'
            : 'Permohonan pergantian shift telah ditolak.';

        return back()->with('ok', $msg);
    }

    public function shiftDirectReassign(ShiftDirectReassignRequest $request, int $id, ShiftExchangeService $service)
    {
        $shift = Shift::findOrFail($id);
        $data = $request->validated();
        $replacement = User::findOrFail((int) $data['replacement_id']);

        $service->directReassign($shift, $replacement, auth()->user(), $data['reason']);

        return back()->with('ok', "Shift berhasil dialihkan langsung ke {$replacement->name}.");
    }

    public function shiftCreate()
    {
        abort_unless(Access::manager(), 403);
        $branches = Access::scopedBranches();
        $positions = \App\Models\Position::orderBy('name')->get();
        $people = User::active()->whereIn('role', ['employee', 'manager'])
            ->when(Access::listBranchIds() !== null, fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->orderBy('name')->get();

        return view('shifts-create', compact('branches', 'people', 'positions'));
    }

    public function shiftShow(int $id)
    {
        abort_unless(Access::manager(), 403);
        $shift = Shift::with(['user.position', 'user.branch', 'branch', 'attendance', 'exchanges.requester', 'exchanges.replacement'])->findOrFail($id);
        if (! Access::admin()) {
            abort_unless(in_array((int) $shift->branch_id, Access::listBranchIds() ?? [(int) $shift->branch_id], true), 403);
        }

        $people = User::active()->with(['branch', 'position'])->whereIn('role', ['employee', 'manager'])
            ->when(! Access::admin(), fn ($q) => $q->where('branch_id', $shift->branch_id))
            ->where('id', '!=', $shift->user_id)
            ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [(int) $shift->branch_id])
            ->orderBy('name')->get();

        $candidateShifts = Shift::with('user')
            ->where('branch_id', $shift->branch_id)
            ->where('id', '!=', $shift->id)
            ->where('user_id', '!=', $shift->user_id)
            ->whereDate('start_at', '>=', now('Asia/Jakarta')->toDateString())
            ->whereDoesntHave('attendance')
            ->orderBy('start_at')
            ->take(30)
            ->get();

        $openSlots = Shift::with(['branch', 'position'])
            ->whereNull('user_id')
            ->where('branch_id', $shift->branch_id)
            ->where('end_at', '>', now('Asia/Jakarta'))
            ->orderBy('start_at')
            ->take(20)
            ->get();

        return view('shifts-show', compact('shift', 'people', 'candidateShifts', 'openSlots'));
    }

    public function shiftEdit(int $id)
    {
        abort_unless(Access::manager(), 403);
        $shift = Shift::with(['user.position', 'branch'])->findOrFail($id);
        if (! Access::admin()) {
            abort_unless(in_array((int) $shift->branch_id, Access::listBranchIds() ?? [(int) $shift->branch_id], true), 403);
            abort_if($shift->status === 'approved', 409, 'Shift sudah disetujui, tidak bisa diedit langsung. Silakan batalkan shift dan buat shift baru bila ingin mengubah jadwal.');
        }
        abort_if($shift->attendance()->exists(), 409, 'Shift sudah memiliki rekaman absensi dan tidak dapat diedit langsung.');

        return view('shifts-edit', compact('shift'));
    }

    public function shift(ShiftStoreRequest $request, ShiftService $service)
    {
        $data = $request->validated();

        if (($data['mode'] ?? 'single') === 'recurring' || isset($data['start_date'])) {
            $result = $service->createBatch($data, auth()->user());
            $created = $result['created_count'];
            $skipped = $result['skipped_count'];

            $msg = "Berhasil membuat {$created} jadwal shift.";
            if ($skipped > 0) {
                $msg .= " ({$skipped} jadwal dilewati karena sudah ada shift yang tumpang tindih).";
            }

            return redirect()->route('shifts')->with('ok', $msg);
        }

        [$start, $end] = $this->times($data);
        $this->noOverlap($data['user_id'], $start, $end);
        $shift = $service->create($data, auth()->user());

        $msg = $shift->status === 'approved' ? 'Jadwal shift berhasil dibuat dan langsung disetujui.' : 'Shift draf berhasil dibuat.';

        return redirect()->route('shifts.show', $shift->id)->with('ok', $msg);
    }

    public function shiftUpdate(ShiftUpdateRequest $request, int $id, ShiftService $service)
    {
        $shift = Shift::findOrFail($id);
        if (! Access::admin()) {
            abort_unless(in_array((int) $shift->branch_id, Access::listBranchIds() ?? [(int) $shift->branch_id], true), 403);
            abort_if($shift->status === 'approved', 409, 'Shift sudah disetujui, tidak bisa diedit langsung. Silakan batalkan shift dan buat shift baru bila ingin mengubah jadwal.');
        }
        $data = $request->validated();
        [$start, $end] = $this->times($data);
        $this->noOverlap($shift->user_id, $start, $end, $id);
        abort_if($shift->attendance()->exists(), 409, 'Shift dengan absensi harus dikoreksi melalui alur koreksi.');

        $isApprovedBefore = $shift->status === 'approved';
        $before = ['start_at' => $shift->start_at->toDateTimeString(), 'end_at' => $shift->end_at->toDateTimeString()];
        $service->update($shift, $data);
        Audit::record('shift', $shift->id, 'revision', $data['reason'], $before, ['start_at' => $start, 'end_at' => $end]);

        $msg = $isApprovedBefore
            ? 'Perubahan jadwal shift berhasil disesuaikan dan langsung berlaku.'
            : 'Perubahan shift tercatat dan menunggu persetujuan ulang.';

        return redirect()->route('shifts.show', $shift->id)->with('ok', $msg);
    }

    public function shiftApprove(int $id, ShiftService $service)
    {
        $this->admin();
        $shift = Shift::findOrFail($id);
        abort_unless($shift->status === 'draft', 409);
        $service->approve($shift, auth()->user());

        return back()->with('ok', 'Shift disetujui.');
    }

    public function shiftDestroy(int $id)
    {
        abort_unless(Access::manager(), 403);
        $shift = Shift::with(['attendance', 'exceptions', 'user'])->findOrFail($id);
        if (! Access::admin()) {
            abort_unless(in_array((int) $shift->branch_id, Access::listBranchIds() ?? [(int) $shift->branch_id], true), 403);
        }

        $hasAttendances = $shift->attendance()->exists();
        $hasExceptions = $shift->exceptions()->exists();

        if ($hasAttendances || $hasExceptions) {
            if (! Access::admin()) {
                return back()->withErrors([
                    'shift' => 'Shift yang sudah memiliki rekaman absensi atau tiket kendala presensi tidak dapat dihapus oleh manajer demi integritas data audit. Silakan gunakan alur koreksi absensi atau revisi jadwal.'
                ]);
            }

            // Otoritas Penuh Super Admin: Force Delete Shift & Rekaman Terkait
            $date = $shift->start_at->translatedFormat('d M Y');
            $userName = $shift->user?->name ?? 'Karyawan';

            DB::transaction(function () use ($shift, $id, $userName, $date) {
                $attSnapshot = $shift->attendance()->get()->toArray();
                $exSnapshot = $shift->exceptions()->get()->toArray();

                if (\Illuminate\Support\Facades\Schema::hasTable('shift_exchanges')) {
                    ShiftExchange::where('requester_shift_id', $id)->orWhere('target_shift_id', $id)->delete();
                }

                $shift->attendance()->delete();
                $shift->exceptions()->delete();
                $shift->delete();

                $auditMsg = "Jadwal shift {$userName} pada {$date} beserta presensi terkait dihapus paksa oleh Super Admin.";
                Audit::record('shift', $id, 'admin_force_delete', $auditMsg, null, [
                    'attendances' => $attSnapshot,
                    'exceptions'  => $exSnapshot,
                ]);
            });

            return redirect()->route('shifts')->with('ok', "Jadwal shift beserta rekaman presensi untuk {$userName} berhasil dihapus paksa oleh Super Admin.");
        }

        $date = $shift->start_at->translatedFormat('d M Y');
        $userName = $shift->user?->name ?? 'Karyawan';

        DB::transaction(function () use ($shift, $id, $userName, $date) {
            if (\Illuminate\Support\Facades\Schema::hasTable('shift_exchanges')) {
                ShiftExchange::where('requester_shift_id', $id)->orWhere('target_shift_id', $id)->delete();
            }

            $shift->delete();
            $auditMsg = "Jadwal shift {$userName} pada {$date} dibatalkan dan dihapus.";
            Audit::record('shift', $id, 'delete', $auditMsg);
        });

        return redirect()->route('shifts')->with('ok', "Jadwal shift untuk {$userName} berhasil dibatalkan.");
    }

    public function manualAttendance(ManualAttendanceStoreRequest $request, int $shiftId, AttendanceService $service)
    {
        $this->admin();
        $shift = Shift::findOrFail($shiftId);
        $data = $request->validated();
        $service->createManual($shift, $data, auth()->user());

        return back()->with('ok', 'Presensi manual berhasil dicatat oleh Super Admin.');
    }

    public function attendanceDestroy(int $id)
    {
        $this->admin();
        $attendance = \App\Models\Attendance::with(['user', 'shift'])->findOrFail($id);

        $shiftId = $attendance->shift_id;
        $userName = $attendance->user?->name ?? 'Karyawan';
        $snapshot = $attendance->toArray();

        DB::transaction(function () use ($attendance, $id, $shiftId, $userName, $snapshot) {
            $attendance->delete();

            $auditMsg = "Rekaman presensi karyawan {$userName} pada shift #{$shiftId} dihapus oleh Super Admin.";
            Audit::record('attendance', $id, 'admin_delete', $auditMsg, $snapshot);
        });

        return back()->with('ok', "Rekaman presensi untuk {$userName} pada shift #{$shiftId} berhasil dihapus oleh Super Admin.");
    }


    private function times(array $data): array
    {
        [$start, $end] = \App\Support\ShiftWindow::resolve($data['date'], $data['start_time'], $data['end_time']);

        return [$start->toDateTimeString(), $end->toDateTimeString()];
    }

    private function noOverlap(int $userId, string $start, string $end, ?int $except = null): void
    {
        $conflict = Shift::where('user_id', $userId)
            ->where('start_at', '<', $end)
            ->where('end_at', '>', $start)
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->exists();
        abort_if($conflict, 409, 'Shift karyawan bertumpang tindih.');
    }

    public function settings()
    {
        $this->admin();
        $settings = [];
        foreach (Rules::DEFAULTS as $key => $default) {
            $settings[$key] = Rules::get($key);
        }

        return view('settings', compact('settings'));
    }

    public function settingsSave(SettingsSaveRequest $request)
    {
        $data = $request->validated();
        $before = [];
        foreach ($data as $key => $value) {
            $before[$key] = Rules::get($key);
        }

        foreach ($data as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => (string) $value]);
        }
        Audit::record('settings', 1, 'update', 'Pembaruan aturan dan kebijakan sistem oleh Super Admin.', $before, $data);

        return back()->with('ok', 'Aturan diperbarui.');
    }

    public function importForm()
    {
        $this->admin();

        return view('import');
    }

    public function importPreview(ImportPreviewRequest $request, EmployeeImport $import)
    {
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($ext, ['csv', 'xlsx'], true), 422);
        $path = $file->store('imports', 'local');

        try {
            $rows = $import->read(Storage::disk('local')->path($path), $ext);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            return back()->withErrors(['file' => $e->getMessage()]);
        }

        if (count($rows) < 2 || count($rows) > 2001) {
            Storage::disk('local')->delete($path);

            return back()->withErrors(['file' => 'File harus berisi 1–2000 baris data.']);
        }

        session(['import_path' => $path, 'import_ext' => $ext]);
        $headers = $rows[0];
        $sample = array_slice($rows, 1, 5);

        return view('import', compact('headers', 'sample'));
    }

    public function importCommit(ImportCommitRequest $request, EmployeeImport $import)
    {
        $path = session('import_path');
        $ext = session('import_ext');
        abort_unless($path && Storage::disk('local')->exists($path), 409, 'Unggah file lagi.');

        $map = $request->validated();
        $rows = $import->read(Storage::disk('local')->path($path), $ext);
        $result = $import->run($rows, $map);
        Storage::disk('local')->delete($path);
        session()->forget(['import_path', 'import_ext']);
        Audit::record('import', 0, 'complete', null, null, ['imported' => $result['imported'], 'failed' => $result['failed']]);

        return view('import', compact('result'));
    }
}

