# Graph Report - app  (2026-12-14)

## Corpus Check
- Corpus is ~42,644 words - fits in a single context window. You may not need a graph.

## Summary
- 1131 nodes · 2602 edges · 69 communities (16 shown, 53 thin omitted)
- Extraction: 95% EXTRACTED · 5% INFERRED · 0% AMBIGUOUS · INFERRED: 121 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- Admin Controller Closures
- Admin Branch Management
- Attendance API Endpoints
- Payroll API Endpoints
- Attendance Attempts & Document Settings
- Candidate Onboarding Portal
- Branch Form Requests
- Identity Submissions Model
- Attendance Web Controller
- Auth & Contract Controllers
- Shift API Closures
- Document Template Admin
- User Profile & Capabilities
- Admin People & Shifts UI
- Leave Controller Closures
- Shift Model Relations
- Biometric Liveness Checks
- Leave API Closures
- Employment Contract Actions
- Shift Exchange Actions & API
- Admin Attendance & Person Requests
- Admin API Closures
- Attendance Correction Review
- Leave Request Model
- Mobile Profile & Onboarding API
- Onboarding & Resource CRUD
- Document Signing Requests
- Organization Chart Controller
- Attendance & Shift Core Services
- Document Template Versioning
- Payroll Lines & Service
- Shift Exchange Service
- Onboarding Approval Workflow
- Leave Submission & Manual Entry
- Auth & Session Middleware
- Web Dashboard Controller
- Attendance Record Model
- Document Instance Model
- Shift Reassignment & Open Slots
- Branch Model
- Attendance Exception Model
- Payroll Run Model
- Leave Approval Service
- Audit Log Controller
- Shift Creation Validation
- Organization Assignment Model
- Import Commit Request
- Employee Update Request
- Company Settings Validation
- Attendance Exception Request
- SSO Account Resolution
- Login Validation Request
- Leave Review Validation
- Position Update Validation
- Import Preview Validation
- Position Store Validation
- Shift Exchange Peer Validation
- Shift Exchange Review Validation
- Open Slot Claim Validation
- Password Update Validation
- Application Service Provider
- Payroll Adjustments Model

## God Nodes (most connected - your core abstractions)
1. `User` - 97 edges
2. `Access` - 58 edges
3. `AdminController` - 55 edges
4. `Shift` - 45 edges
5. `OnboardingCase` - 38 edges
6. `Controller` - 30 edges
7. `ShiftExchangeService` - 27 edges
8. `Branch` - 26 edges
9. `ShiftExchange` - 26 edges
10. `DocumentInstance` - 25 edges

## Surprising Connections (you probably didn't know these)
- `{closure#1}()` --references--> `Branch`  [EXTRACTED]
  Http/Controllers/KioskController.php → Models/Branch.php
- `EmploymentContractController` --references--> `DocumentTemplateService`  [EXTRACTED]
  Http/Controllers/EmploymentContractController.php → Services/DocumentTemplateService.php
- `OnboardingController` --references--> `OnboardingService`  [EXTRACTED]
  Http/Controllers/OnboardingController.php → Services/OnboardingService.php
- `CandidatePortalController` --references--> `OnboardingService`  [EXTRACTED]
  Http/Controllers/CandidatePortalController.php → Services/OnboardingService.php
- `EmploymentContractController` --references--> `ESignService`  [EXTRACTED]
  Http/Controllers/EmploymentContractController.php → Services/ESign/ESignService.php

## Import Cycles
- None detected.

## Communities (69 total, 53 thin omitted)

### Community 0 - "Admin Controller Closures"
Cohesion: 0.03
Nodes (4): {closure#21}(), {closure#72}(), {closure#73}(), {closure#74}()

### Community 1 - "Admin Branch Management"
Cohesion: 0.06
Nodes (7): AdminController, {closure#22}(), HrGroupAuthController, AuthController, EmployeeImport, HrGroupClient, ShiftService

### Community 2 - "Attendance API Endpoints"
Cohesion: 0.05
Nodes (7): AttendanceApiController, AttendanceController, {closure#1}(), KioskController, AttendanceResource, BranchResource, AttendanceService

### Community 3 - "Payroll API Endpoints"
Cohesion: 0.08
Nodes (9): PayrollApiController, Controller, {closure#6}(), PayrollController, PayrollAdjustmentRequest, PayrollSelectionRequest, PayrollSlipResource, PayrollCalculator (+1 more)

### Community 4 - "Attendance Attempts & Document Settings"
Cohesion: 0.08
Nodes (8): AttendanceAttempt, AuditLog, DocumentTemplate, HrGroupLink, LeaveDay, Position, Setting, SignatureEvent

### Community 5 - "Candidate Onboarding Portal"
Cohesion: 0.08
Nodes (3): CandidatePortalController, OnboardingCase, OnboardingService

### Community 6 - "Branch Form Requests"
Cohesion: 0.08
Nodes (6): BranchStoreRequest, BranchUpdateRequest, ShiftDirectReassignRequest, ShiftUpdateRequest, AttendanceActRequest, ForcePasswordUpdateRequest

### Community 13 - "Admin People & Shifts UI"
Cohesion: 0.17
Nodes (3): {closure#51}(), AdminApiController, LeaveController

### Community 14 - "Leave Controller Closures"
Cohesion: 0.10
Nodes (3): {closure#1}(), {closure#12}(), LeaveStoreRequest

### Community 16 - "Biometric Liveness Checks"
Cohesion: 0.14
Nodes (4): LivenessCheck, LivenessAdapterInterface, LivenessService, SystemBiometricAdapter

### Community 17 - "Leave API Closures"
Cohesion: 0.16
Nodes (4): {closure#1}(), LeaveApiController, LeaveRequestResource, LeaveService

### Community 20 - "Admin Attendance & Person Requests"
Cohesion: 0.14
Nodes (3): ManualAttendanceStoreRequest, PersonStoreRequest, Access

### Community 22 - "Attendance Correction Review"
Cohesion: 0.12
Nodes (3): AttendanceCorrectionRequest, AttendanceExceptionReviewRequest, AttendanceOvertimeRequest

### Community 27 - "Document Signing Requests"
Cohesion: 0.21
Nodes (3): SigningRequest, ESignProviderInterface, InternalESignAdapter

### Community 34 - "Leave Submission & Manual Entry"
Cohesion: 0.33
Nodes (4): {closure#1}(), {closure#2}(), {closure#3}(), Rules

### Community 35 - "Auth & Session Middleware"
Cohesion: 0.25
Nodes (3): ActiveUser, EnsurePasswordChanged, SecurityHeaders

## Knowledge Gaps
- **53 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `User` connect `User Profile & Capabilities` to `Admin Controller Closures`, `Admin Branch Management`, `Payroll API Endpoints`, `Attendance Attempts & Document Settings`, `Identity Submissions Model`, `Attendance Web Controller`, `Auth & Contract Controllers`, `Shift API Closures`, `Leave Controller Closures`, `Leave API Closures`, `Shift Exchange Actions & API`, `Admin API Closures`, `User Relation Accessors`, `Onboarding & Resource CRUD`, `Organization Chart Controller`, `Attendance & Shift Core Services`, `Payroll Lines & Service`, `Shift Exchange Service`, `Leave Submission & Manual Entry`, `Mobile Profile API Closures`, `Web Dashboard Controller`, `Shift Reassignment & Open Slots`, `Branch Model`, `Employee Spreadsheet Importer`, `HR Group SSO Auth`, `Leave Approval Service`, `Employee Update Request`, `SSO Account Resolution`, `User Auth & Sanctum Traits`?**
  _High betweenness centrality (0.172) - this node is a cross-community bridge._
- **Should `Admin Controller Closures` be split into smaller, more focused modules?**
  _Cohesion score 0.02702702702702703 - nodes in this community are weakly interconnected._
- **Why does `Access` connect `Admin Attendance & Person Requests` to `Admin Controller Closures`, `Attendance API Endpoints`, `Payroll API Endpoints`, `Attendance Attempts & Document Settings`, `Branch Form Requests`, `Attendance Web Controller`, `Auth & Contract Controllers`, `Shift API Closures`, `Document Template Admin`, `Admin People & Shifts UI`, `Leave Controller Closures`, `Leave API Closures`, `Admin API Closures`, `Attendance Correction Review`, `Onboarding & Resource CRUD`, `Organization Chart Controller`, `Attendance & Shift Core Services`, `Shift Exchange Service`, `Leave Submission & Manual Entry`, `Web Dashboard Controller`, `Leave Approval Service`, `Audit Log Controller`, `Shift Creation Validation`, `Import Commit Request`, `Employee Update Request`, `Company Settings Validation`, `Leave Review Validation`, `Position Update Validation`, `Import Preview Validation`, `Position Store Validation`, `Shift Exchange Review Validation`, `Password Update Validation`?**
  _High betweenness centrality (0.094) - this node is a cross-community bridge._
- **Should `Admin Branch Management` be split into smaller, more focused modules?**
  _Cohesion score 0.05921325051759834 - nodes in this community are weakly interconnected._
- **Why does `Shift` connect `Shift Model Relations` to `Admin Controller Closures`, `Shift Exchange Service`, `Attendance API Endpoints`, `Leave Submission & Manual Entry`, `Mobile Profile API Closures`, `Web Dashboard Controller`, `Attendance Attempts & Document Settings`, `Admin Branch Management`, `Attendance Web Controller`, `Shift Reassignment & Open Slots`, `Shift API Closures`, `User Profile & Capabilities`, `Leave Controller Closures`, `Leave Approval Service`, `Onboarding & Resource CRUD`, `Attendance & Shift Core Services`, `Payroll Lines & Service`?**
  _High betweenness centrality (0.058) - this node is a cross-community bridge._
- **Should `Attendance API Endpoints` be split into smaller, more focused modules?**
  _Cohesion score 0.0531986531986532 - nodes in this community are weakly interconnected._
- **Should `Payroll API Endpoints` be split into smaller, more focused modules?**
  _Cohesion score 0.08140610545790934 - nodes in this community are weakly interconnected._