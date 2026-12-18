# Project Map — HR Group Enterprise HRIS (Core Laravel)

Peta struktur modul Core HRIS (`d:\Website\hrghrd`) sebagai rujukan hemat token untuk penerapan `/sdlc-promax`.

> Peta adalah **petunjuk, bukan bukti**. Sebelum mengedit, buka file aslinya dan pastikan simbol serta barisnya ada (*Focused Change Protocol*).

## Header
- **Dibuat pada:** 2026-12-16
- **Hash commit saat dipetakan:** `4829735`
- **Cakupan:** Aplikasi Web & Mobile API HRIS Laravel (`app/`, `routes/`, `resources/`, `database/`, `tests/`). Companion Time Tracking dipetakan terpisah di [time-tracking/docs/sdlc/PROJECT-MAP.md](../../time-tracking/docs/sdlc/PROJECT-MAP.md).
- **Graf arsitektur:** [graphify-out/GRAPH_REPORT.md](../../graphify-out/GRAPH_REPORT.md)
- **Perintah tes:** `vendor\bin\phpunit` (`623+` tes SQLite `:memory:` via `phpunit.xml`)
- **Versi kunci:** PHP `8.4.12`, Laravel `13.47.0`, Vite `8.3.2`, Tailwind CSS `4.3.3`

## Cara Memeriksa Keusangan
```bash
git rev-parse --short HEAD
git diff --name-only 4829735..HEAD -- app/ routes/ resources/ database/
```

## Modul Utama (`30` Controller, `31` Model, `48` Migrasi)
| Modul | Tanggung jawab | Controller / Service Kunci | Rute Utama | Tabel Utama | Tes |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Autentikasi & SSO** | Login lokal, paksa ganti password, SSO Keycloak HR Group, sinkronisasi otomatis Brand/Unit/Staf & kredensial ke Admin Portal (`KeycloakSyncService`), Sanctum mobile token | `AuthController`, `HrGroupAuthController`, `KeycloakSyncService`, `SyncHrGroupCommand`, `Api\AuthApiController` | `/login`, `/auth/hr-group/*`, `/api/v1/auth/*`, `/api/v1/integration/hrgroup/trigger-sync` | `users`, `hr_group_links`, `personal_access_tokens` | `AuthAndRbacNegativeTest`, `KeycloakSyncServiceTest`, `Api\AuthApiTest` |
| **RBAC & Keamanan** | Scoping peran (`admin`, `hr`, `brand_admin`, `manager`, `approver`, `auditor`, `employee`), security headers, audit | `Support\Access`, `Support\Audit`, `SecurityHeaders`, `ActiveUser`, `AuditController` | Middleware `auth`, `active`, `must.change.password` | `audit_logs` | `SecurityHeadersTest`, `BrandAdminAccessTest`, `AuditTrailVerificationTest` |
| **Master SDM & Organisasi** | Karyawan, cabang, brand, posisi, import CSV/XLSX, bagan organisasi drag-and-drop | `AdminController`, `BrandController`, `OrgChartController`, `EmployeeImport`, `OrgChartService` | `/people/*`, `/branches/*`, `/positions/*`, `/brands`, `/import`, `/organization-tree/*` | `users`, `branches`, `brands`, `positions`, `org_assignments` | `MasterDataNegativeTest`, `EmployeeSearchEnhancementTest`, `OnboardingAndOrgChartTest` |
| **Shift & Tukar Shift** | Penjadwalan shift, kalender, approval, tukar shift open-slot/peer, reassign | `AdminController`, `ShiftService`, `ShiftExchangeService`, `Api\ShiftApiController` | `/shifts/*`, `/api/v1/shifts/*` | `shifts`, `shift_exchanges` | `ShiftCalendarTest`, `ShiftExchangeLifecycleAndIntegrationTest`, `MultiShiftResolutionTest` |
| **Presensi, QR & Selfie** | Check-in/out GPS + QR rotasi 3 menit + selfie kamera, koreksi massal, exception, kiosk | `AttendanceController`, `AttendanceBulkController`, `AttendanceSelfieController`, `AttendanceRecapController`, `KioskController`, `AttendanceService`, `SelfieGuard` | `/attendance/*`, `/kiosk/qr/*`, `/branch-qr`, `/api/v1/attendance/*` | `attendances`, `attendance_attempts`, `attendance_exceptions`, `attendance_selfies` | `AttendanceAntiFraudNegativeTest`, `CheckinNetworkAndSelfieTest`, `QrThreeMinuteRotationDeepUnhappyPathTest` |
| **Cuti, Lembur & SP** | Pengajuan/review cuti & sakit (sertifikat), lembur + tarif, surat peringatan | `LeaveController`, `OvertimeController`, `WarningLetterController`, `Api\LeaveApiController` | `/leave/*`, `/overtime/*`, `/warning-letters/*`, `/api/v1/leave/*` | `leave_requests`, `leave_days`, `overtime_entries`, `overtime_rules`, `warning_letters` | `LeaveAndScheduleIntegrationTest`, `OvertimeEntryTest`, `WarningLetterTest` |
| **Payroll & KPI** | Kalkulasi gaji prorata, denda telat, tunjangan/kasbon, lock payroll, slip gaji, KPI gabungan HRIS + detail/log Time Tracking + kategori app/website | `PayrollController`, `KpiController`, `PayrollCalculator`, `PayrollService`, `KpiService`, `TimeTrackingKpiClient`, `Api\PayrollApiController` | `/payroll/*`, `/kpi`, `/kpi/{userId}`, `/kpi/categories`, `/api/v1/payroll/*` | `payroll_runs`, `payroll_lines`, `payroll_adjustments`, `payroll_exclusions` | `PayrollEngineNegativeTest`, `PayrollCutoffAndFlatOvertimeTest`, `KpiPageTest`, `TimeTrackingIntegrationTest` |
| **Onboarding, Kontrak & Dokumen** | Portal token kandidat publik (offer, NDA, KTP, liveness), template versi legal, e-sign, PKWT | `OnboardingController`, `CandidatePortalController`, `MasterSettingsDocumentController`, `EmploymentContractController`, `OnboardingService`, `DocumentTemplateService`, `ESignService` | `/onboarding/*`, `/onboarding/portal/{token}`, `/settings/documents/*`, `/contracts/*` | `onboarding_cases`, `document_templates`, `document_template_versions`, `document_instances`, `signing_requests`, `identity_submissions`, `liveness_checks` | `ComprehensiveOnboardingNoHappyPathUatTest`, `OnboardingAndOrgChartTest` |
