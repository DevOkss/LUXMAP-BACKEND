# SOMS — Laravel Admin Portal

## Latest Session (December 13, 2026) — semester student import now syncs enrollment (absent students deactivated)

- **Import is now a semester sync**: the uploaded file is the authoritative list of enrolled students. Every valid student in the file is marked **enrolled** (`users.is_enrolled = true`) regardless of their previous status — and regardless of an `is_enrolled` column value if a legacy file still has one (the column is no longer required and is ignored).
- **Absent students are deactivated**: after the rows are processed, any non-staff student account whose student number is **not** in the file gets `is_enrolled = false` and a `student_enrollments` snapshot (`is_enrolled = false`) for the active term when one exists. **Students who hold a student-officer post also lose their assignment for the semester** — current-term and legacy untagged `organization_user` officer rows are revoked, while past-term assignments stay intact as history. **Heads and super admins are never deactivated**, soft-deleted accounts are untouched, and an **empty file never deactivates anyone** (guard against wiping the roster by mistake). Rows that fail validation still count as "present" so a bad cell can't deactivate an otherwise-listed student.
- **Template changes**: `is_enrolled` was removed from the Students sheet headers (now 10 columns: `student_number, lastname, firstname, middlename, email, phone, year_level, sex, institute, program`); instructions document the semester sync semantics including officer-assignment revocation.
- **UI / result**: `Import.vue` adds a **Deactivated** result card (created / updated / deactivated / failed / rows) and updated guidance; `StudentImportController@store` flash message includes the deactivated count and revoked officer-assignment count. Streaming endpoint (`/admin/students/import/stream`) returns the same extended result payload automatically.
- **Tests**: `StudentImportTest` now 20 tests — added absent-student deactivation (with term snapshot), officer-assignment revocation (current-term + legacy revoked, past term preserved), returning-student re-enrollment (file `is_enrolled = 0` ignored), staff exclusion, empty-file guard, and failed-row keep-alive. Full suite **previous run: 340 passed (1734 assertions)**; Pint + `npm run build` clean.

## Previous Session (December 10, 2026) — student import splits name into lastname / firstname / middlename

- **New user columns**: migration `2026_12_10_000001_add_name_parts_to_users_table` adds nullable `lastname`, `firstname`, `middlename` to `users` (after `name`); `User::$fillable` updated. Existing accounts keep their full `name` and have null parts until re-imported.
- **Import format (breaking)**: the admin Student Import now requires **`lastname`** and **`firstname`** columns; **`middlename`** is optional (column may be omitted entirely or left blank). A legacy single `name` column is rejected with the normal missing-column error. Header aliases: `surname`/`family name`, `given name`, `middle name`/`middle initial`/`mi`.
- **Full name stays in sync**: `StudentImportService::import()` composes `users.name` as `firstname middlename lastname` (middle skipped when blank), so PWA login/profile, admin lists, receipts, payments, notifications and exports are unchanged. `UserResource` now also exposes `lastname`/`firstname`/`middlename` (additive).
- **Template**: `buildTemplate()` ships 11 headers (`student_number, lastname, firstname, middlename, email, phone, year_level, sex, is_enrolled, institute, program`), updated instructions and example row; `Import.vue` required-column chips + guidance updated.
- **Student-officers are importable (fix)**: the staff-account guard now rejects only **super admins and heads**; students holding officer pivots (`ssc_officer`/`isc_officer`/`sro_officer`) are updated normally. `organization_user` role/position/assigned_at and all payment/password data are never touched, so the officer designation survives the import. New regression test.
- **Tests**: `StudentImportTest` fixtures converted to split columns (+ assertions on parts/composed name), new tests for legacy `name`-only rejection, a missing `middlename` column, and student-officer updates. Full suite **329 passed (1560 assertions)**; `npm run build` clean.
- **Deploy (Dec 10) — SHIPPED**: SOMS `f483f05` → `tests` + `linter` success → `deploy-production` success (33s). `2026_12_10_000001_add_name_parts_to_users_table` ran on production (`DONE`); live `Import-DWnSgQ9u.js` contains `lastname`/`firstname`/`middlename`. Verified `luxmap` login + import page, `labsync`, `hulagway` and the PWA all 200. No PWA changes.
- **Follow-up deploy (Dec 10) — SHIPPED**: student-officer guard fix `f19f7d7` → `tests` success → `deploy-production` success (`Nothing to migrate`); all sites re-verified 200.

## Previous Session (November 18, 2026) — live progress overlay for student import

- **Streaming progress**: `StudentImportService::import(string $path, ?callable $onProgress = null)` now reports `(processed, totalRows)` after every non-empty row. The existing `store()` flow is unchanged when no callback is passed.
- **New `POST /admin/students/import/stream`** (`StudentImportController@stream`, `admin.students.import.stream`, super admin only): same upload validation, responds `application/x-ndjson` with `X-Accel-Buffering: no` and flushed output buffers (skipped under tests). Emits `progress` lines (`processed`, `total`, `percent`), then one `result` line with the same payload as `flash.import_result`, or an `error` line for header/validation failures.
- **`Import.vue`**: replaced Inertia `form.post` with `fetch` + `ReadableStream` NDJSON parsing (CSRF via new `<meta name="csrf-token">` in `app.blade.php`). A modal overlay blocks the page and shows the file name, animated bar, `X of Y rows` + percentage; success closes into the existing result card, failures stay in the overlay with a Close button. Result falls back to `flash.import_result`.
- **Tests / build**: new `super admin can stream import progress and result events`; full suite **326 passed (1533 assertions)**; Prettier applied; `npm run build` clean.
- **Deploy (Nov 18) — SHIPPED**: SOMS `9449031` → `tests` + `linter` success → `deploy-production` success. Verified: commit live on the VPS, `admin/students/import/stream` route registered, built `Import-RZjHS8Cq.js` contains the `ndjson` reader, and `luxmap`/`labsync`/`hulagway`/PWA all 200. (An unauthenticated POST returns 419 CSRF, as expected.) No PWA changes.

## Previous Session (November 13, 2026) — admin student import replaces institution login; forced first-login password change; shift requests removed

> PWA pairing in `PWA-SUMMARY.md` (change-password screen, onboarding/shift removal, `/user` refresh). **Deploy order matters: ship the PWA first.** The new `UserResource` drops `needs_onboarding`; the old live PWA treats a missing flag as `true` and would redirect to an onboarding page whose API was removed. New PWA + old backend is safe.

### Student accounts: admin Excel import (super admin only)
- **Routes** (`routes/web.php`, inside the `role:super_admin` group): `GET/POST /admin/students/import`, `GET /admin/students/import/template` (`admin.students.import.*`). New **`Admin\StudentImportController`** (`create`/`store`/`template`) + **`App\Services\StudentImportService`**.
- **Import format**: `.xlsx/.xls/.csv/.txt` up to 10 MB (PhpSpreadsheet). Header aliases cover `student_number` (student no/id), `name`, `email`, `phone`, `year_level`, `sex`, `is_enrolled`, `institute`, `program`; all nine columns are required (missing columns reject the whole file). Institute/program match by code **or** full name, and the program must belong to the institute. Year accepts `1–6` / `1st–6th`; sex `M/F/Male/Female`; enrolled `1/0`, `Yes/No`, `True/False`.
- **Matching rules**: existing users matched by **student number** (soft-deleted accounts restored) and updated **without touching password or payments**; staff accounts (super admin/officers) are rejected; duplicate student numbers in the file and duplicate emails are rejected; per-row failures don't stop valid rows; only the first 50 errors are returned in the payload.
- **New accounts** get the temporary password `student` + `must_change_password = true`; an enrollment snapshot is synced to the active academic term (`AcademicTermService::syncEnrollment`). The downloadable template has a **Students** sheet (headers only) and an **Instructions** sheet (rules + example row).
- **Admin UI**: `resources/js/pages/admin/students/Import.vue` — upload, template download, created/updated/failed/rows result cards, per-row error table; the result is shared as `flash.import_result` (`HandleInertiaRequests`). Sidebar `student_import` module ("Import Students", Upload icon) replaces `shift_requests` in `PermissionRegistry` (super admin only). `Admin\StudentController` search now also matches email.

### Local-only student auth + forced password change
- **`AuthService::attempt` is now local-only**: exact `student_number` lookup + `Hash::check`; email login removed; super admins rejected ("use the Admin Portal"); `is_enrolled = false` rejected. Registration, institution-API login fallback/sync, `/me/refresh`, onboarding, and stored institution passwords are gone.
- **Migrations** (`2026_11_13_000001..000004`): add `users.must_change_password` (default false, boolean cast); drop `users.institution_password_enc`; drop `institution_accounts`; drop `shift_requests`.
- **New `POST /api/change-password`** (`Api\AuthController@changePassword`, `ChangePasswordRequest`: `current_password`, `password` min 8 + `confirmed` + `different:current_password`) → `AuthService::changePassword` clears the flag and returns the refreshed `user`.
- **New `EnsurePasswordChanged`** middleware (alias `password.changed`) wraps the authenticated API group. While `must_change_password` is true it allows only `api.user`, `api.logout`, `api.password.change`; every other API call returns **403** `{code: "password_change_required"}`.
- **`UserResource`**: `needs_onboarding` → `must_change_password`; `User::needsOnboarding()` removed. Removed API routes: `POST /api/register`, `POST /api/institution/auth`, `POST /api/me/refresh`, `GET/PATCH /api/onboarding`, `GET/POST /api/shift-requests*`.

### Shift requests removed (admin + API)
- Deleted web/API controllers, requests, `ShiftRequest` model/factory, admin UI (`admin/shift-requests/Index.vue`), `notifyShiftRequestSubmitted()`/`notifyShiftRequestReviewed()`, and the super-admin sidebar module. `student_import` takes its slot in `PermissionRegistry`.

### Portal polish
- **`StatCard`** supports an optional `href` (renders an Inertia `Link` + `ArrowUpRight`); dashboard cards now link to Transactions / Students / Officers / Pending Verification, and "Total Income" is labeled **"Total Collection"**.
- **Event dates** must be **today or later**: `after_or_equal:today` in `EventRequest` + `EventDraftRequest`, plus a `min` date on the admin create/edit inputs. Covered by `AdminEventsTest` and `EventTest` cases.
- **`NotificationService`** payment/event notification strings restored to proper UTF-8 (`₱`, `—`, `•`) after an encoding regression.

### Tests / build
- Suite **325 passed (1524 assertions)**; SOMS `npm run build` clean; PWA `npm run build` (vue-tsc + Vite) clean.

### Deploy (Nov 13) — SHIPPED
- PWA `40e543a` deployed first (Vercel), then SOMS `b30e9e4` (CI `tests` + `linter` success → `deploy-production` success in 55s). Deploy path: pull → composer → `npm ci && vite build` → `migrate --force` → caches → `php8.3-fpm reload`; no proxy/nginx changes.
- All four `2026_11_13_*` migrations ran on production; `php artisan about` confirms PHP 8.3.6, `production`, debug OFF, `APP_URL=https://luxmap.devokss.online`, `PWA_URL=https://luxmap-topaz.vercel.app`.
- Verified: `luxmap`/`labsync`/`hulagway` + PWA all 200; `POST /api/change-password` → 401 unauthenticated; `/api/register`, `/api/me/refresh`, `/api/onboarding` → 404. **Destructive drops** (`institution_accounts`, `shift_requests`) are irreversible on rollback beyond `migrate:rollback`; students only in `institution_accounts` can't log in until imported (temp password `student`).

## Previous Session (September 14, 2026) — one receipt per batch + preview, payment/shift notifications, term-based scoping, fee edit fix

> Two CI-deployed pushes, no proxy touch: `c2ea597` (one-receipt-per-batch, preview modal, payment + shift notifications) then `cafc647` (outstanding officers, dashboard term card, term-based officer assignments, fee edit fix). Both went `tests` + `linter` success → `deploy-production` success (pull → composer → `npm ci && vite build` → `migrate` → caches → `php8.3-fpm reload`). Verified live chunks `app-Dzhyhtia.css`/`app-B1O_4Bfu.js`, `luxmap`/`labsync`/`hulagway` + PWA all 200.

### One payment transaction → one receipt (batch receipts)
- **Migration** `2026_09_14_000001_add_batch_id_to_receipts`: `receipts.batch_id` (string36, indexed, backfilled from each receipt's `payments.batch_id`). `Receipt` fillable + `batchPayments()` relation (`app/Models/Receipt.php`); `ReceiptRepository::findByBatchId` guard (`app/Repositories/ReceiptRepository.php`).
- **`PaymentService`** (`app/Services/PaymentService.php`): `recordCash`/`exemptObligations` now run in `DB::transaction` — N `Payment` rows sharing one `batch_id`, then `generateReceiptForBatch()` creates **exactly one** `Receipt` (`payment_id` = first row, `batch_id` = batch; reuses existing on retry). Cashless approvals use new `settleBatchFromSubmissions()` (`PaymentSubmissionService::approve` calls it) for the same guarantee.
- **API**: `ReceiptResource` now returns `batch_id`, `total` (batch sum), `items` (fee breakdown) + `payments`; `PaymentResource` exposes `uuid`/`batch_id`/`created_at`. PWA History groups by `batch_id` (see `PWA-SUMMARY.md`).

### Receipt preview before recording (admin)
- **`admin/payments/StudentDetail.vue`**: `Record Cash Payment` / `Exempt / Waive` now open a **Receipt Preview modal** (student, org, term, fee table, total + amount-in-words, “one receipt for all selected fees”) instead of posting directly. `Confirm Payment` saves, `Cancel` closes with nothing saved; exempt preview requires the reason first.

### Payment + shift notifications
- **`notifyPaymentRecorded`** (`app/Services/NotificationService.php`): one notification per cash batch — `₱total`, org, date, `receipt_number`, fee list, `url: /receipts/{id}` (DB + WebPush, push failures `report()`ed without rolling back the payment).
- **Shift requests**: `notifyShiftRequestSubmitted()` notifies all `super_admin`s (`url: /admin/shift-requests`) on student submit (`Api\ShiftRequestController::store`); `notifyShiftRequestReviewed()` notifies the student on approve/reject (`url: /shift`, includes remarks). Admin notifications controller now exposes `data`/`url` and `admin/notifications/Index.vue` rows are clickable (`markRead` + `router.visit`).

### Outstanding includes student officers; dashboard card tracks selected term
- **`EligibilityService::excludeStaff`** narrowed: drops only `headRoles + SUPER_ADMIN` (was `officerRoles + super_admin`), so **student officers appear in Outstanding** when enrolled in scope with a balance; heads/superadmin stay excluded. (Revises the Sept 13 `6aa04e8` exclusion.)
- **Dashboard**: `$term` resolved before scope; new `$displayTerm = $term ?? $currentTerm` drives the green card (`id/name/start/end/is_active` + `active_term_id`), so the card updates with the picker; badge shows **Active** vs **Selected**. Scope + officer counts are term-aware (legacy `NULL`-term rows count for any term).

### Term-based officer assignments (ISC/SSC/SRO)
- **Migration** `2026_09_14_000002` (MySQL + SQLite safe): `organization_user.academic_term_id` FK + index, `user_id` standalone index (required before dropping the old unique, which backed the `user_id` FK), backfill officer rows to the active term, unique `(user_id,organization_id)` → `(user_id,organization_id,academic_term_id)`.
- **`OfficerController`**: Assign form has a term picker (defaults to active term), `store` validates `academic_term_id`, rejects duplicates per user/org/term but allows the same officer across different terms, preserves prior terms; `index` filters per selected term; `destroy` revokes per-term. `AccessScopeService::scopeOrganizations/Ids/isWithinScope/viewableIds` all accept an optional term. `PaymentController`/`DashboardController` pass the selected term through.

### Heads' fee edit “does nothing” — fixed
- **Root cause**: `FeeRequest` requires `organization_id`, but `admin/fees/Edit.vue` never sent it → silent 422 with no visible error field. Fix: Edit form now includes the Organization dropdown (pre-filled from the fee), `FeeRequest` uses `sometimes|required` on PUT/PATCH (still `required` on POST), and `FeeController::update` scope-checks the *target* org on moves.

### Tests
- Full suite **325 passed (1493 assertions)**; `AdminFeesTest` 12 passed; `npm run build` clean. Temporary per-feature verification tests (batch receipts, shift notifications, term scoping) passed and were removed after verification.

## Previous Session (September 13, 2026) — notifications delete, receipt Processed by + Centavos words, walk-in without payment account

> Follow-up to the Sept 13 PWA push — student PWA got matching notification/delete + receipt fixes (`PWA-SUMMARY.md`). **Deployed via SSH without touching the shared proxy**: `f213b81` pulled and `deploy/deploy.sh` rerun on `76.13.220.161` (`git pull --ff-only` → `composer install` → `npm ci && vite build` → `migrate` none → `config/route/view cache` → `php8.3-fpm reload`). Verified `luxmap` new chunks `app-80Tj6Zfd.js`/`Index-D6mkC2nI.js` contain `Delete All` + `Processed by`, siblings `labsync`/`hulagway` stay 200.

### Notification delete (all + single) — all accounts
- **`NotificationService::delete` / `clearAll`** (`app/Services/NotificationService.php:47`): scoped deletes via `$user->notifications()->where('id',$id)` / `->delete()` (all). 
- **API** (`app/Http/Controllers/Api/NotificationController.php:47`): `DELETE /api/notifications` → `clear` + `DELETE /api/notifications/{id}` (UUID `where('[0-9a-fA-F\-]{36}')`, ordered after `push-subscription` so `DELETE .../push-subscription` no longer 404). Returns `{message,count}` / 404.
- **Web** (`app/Http/Controllers/Admin/NotificationController.php:47`): `DELETE /admin/notifications` + `DELETE /admin/notifications/{id}` inside `role:$adminRoles` group → visible to `super_admin` + all heads/officers. Inertia `redirect()->back()`.
- **Admin UI** (`resources/js/pages/admin/notifications/Index.vue:37`): per-row **Delete** (trash, `confirm`) + header **Delete All** (`confirm` “cannot be undone”, `router.delete` `preserveScroll`). Unread dot logic unchanged. All roles now see controls on `https://luxmap.devokss.online/admin/notifications`.
- **Fix**: previous PWA `fetchNotifications` did `response.data.data || response.data.notifications` — but Laravel returns `{notifications:{data:[...]}}` wrapped, so `notifications` became object and `delete` appeared to do nothing. Fixed robust parsing in PWA (`stores/notificationStore.ts:15` handles array / `{data:[...]}` nested).
- Tests green: `Api\NotificationTest` + `PushNotificationsTest` 14 passed; `AdminPaymentsTest` 16 passed; full suite 323 passed after initial `push-subscription` 404 fix.

### Receipt Processed by + amount in words Centavos
- **Amount words** (`resources/js/pages/admin/payments/Show.vue:140`): was always ` Pesos and 00/100` (`550 → Five Hundred Fifty Pesos and 00/100 Only`). Now `numberToWords` uses `Peso/Pesos` + `Centavo/s` words: `550 → Five Hundred Fifty Pesos Only`, `550.50 → ... and Fifty Centavos Only`, `1.01 → One Peso and One Centavo Only`, `0.50 → Zero Pesos and Fifty Centavos Only`. New helper `pwa-soms/src/utils/amountWords.ts:1` mirrors logic; `receipts/Show.vue:58` shows same line.
- **Processed by verifier** — every cash/cashless payment now carries verifier on the receipt:
  - `PaymentRepository::query`/`find`/`findByUuid` now eager loads `processedBy`, `submission.verifiedBy`, `receipt.issuedBy` (`app/Repositories/PaymentRepository.php:78`).
  - `PaymentResource` (`app/Http/Resources/PaymentResource.php:113`) exposes `processedBy`/`exemptedBy`/`verifiedBy`; `ReceiptResource` (`app/Http/Resources/ReceiptResource.php:18`) exposes `payment.processedBy/verifiedBy/exemptedBy` + `issued_by`.
  - `PaymentSubmissionService::settleFromSubmission` already sets `processed_by` (=approving officer) and `Receipt::issued_by`; admin `PaymentController::batchDetailRow` (`app/Http/Controllers/Admin/PaymentController.php:580`) now derives `processed = $first->processedBy ?: $first->submission?->verifiedBy` + `verified_at` and `submissionGroupRow` adds `verifiedBy`/`verified_at`; `groupTransactionBatches` adds `processedBy`/`exemptedBy`.
  - **Admin receipt** (`resources/js/pages/admin/payments/Show.vue:246`): under amount-words, `Processed by OfficerName on date` when `!isExempted && (processedBy||verifiedBy)` (exempted keeps `Granted by`). `Batch` type now `verifiedBy?`/`verified_at?`.
  - **API** (`app/Http/Controllers/Api/PaymentController.php:100`): `submissions`/`submissionDetail` now include `verified_by:{id,name}|null` + `verified_at`; PWA `Submissions.vue:110` shows `Processed by ... on ...`.

### Walk-in without payment account — officers scoped
- **No backend guard** already — `PaymentController::recordCash` (`app/Http/Controllers/Admin/PaymentController.php:214`) only checks `authorizeProcessor` (`staffRoles` + `isWithinScope`), never `PaymentAccount`. `RecordCashRequest` has no account rule. Verified officer can `Record Cash Payment` for own org even when `payment_accounts` empty.
- **UI hint** (`resources/js/pages/admin/payments/StudentDetail.vue:188`): when `feeAccount` exists note “Walk-in cash does not require…”, else amber panel “No online payment account… Walk-in cash still available — officers can record cash for their scoped organization without an online recipient account.” (resolves the “cannot cater walk-in” report).
- **Crash fix `f423ea1`**: recording still failed in production — `Cannot read properties of null (reading 'account_name')` from the StudentDetail chunk. Root cause: `feeAccount` was a **function**, so `v-if="feeAccount"` tested the function reference (always truthy) → the null branch rendered `feeAccount().account_name`. Now a `computed()` (auto-unwrapped in template) so `v-if` correctly falls through to the amber hint panel and **Record Cash stays enabled with no account**. Deployed + verified (new `StudentDetail-BaHscm0W.js` served; siblings 200).
- **Follow-up (same day, `6aa04e8`)**: the real cause of officers seeing an empty `/obligations` page was the **Outstanding tab listing heads** (SSC/ISC/SRO) — enrolled staff appeared in the list (no obligations in the officer's scope → nothing to select → Record Cash disabled). **`EligibilityService::studentIds` now excludes staff**: any user holding a head/officer/adviser/super_admin pivot role is dropped (`excludeStaff` → `whereDoesntHave('organizations', role in officerRoles+super_admin)`) in both enrollment and legacy paths. Fixes Outstanding, dynamic fee obligations, penalties, dashboard student counts and event QR requirements at once; officers/heads still get org notifications via the explicit officer union. Two `AdminPaymentsTest` regressions added (enrolled heads excluded from outstanding; walk-in cash with **no** PaymentAccount recorded end-to-end with `processed_by` + receipt). Suite: **325 passed (1493 assertions)**; SSH-deployed (`deploy.sh`, siblings verified 200).

### Deploy verification
- `curl -sI https://luxmap.devokss.online/login` 200 (new `app-80Tj6Zfd.js`), `labsync`/`hulagway` 200, `curl /build/manifest.json` shows `Index-D6mkC2nI.js` with `Delete All`, `Show-Bnzqx-gf.js` with `Processed by` + `Centavo`. PWA `2e67699` pushed to `DevOkss/LUXMAP-PWA:main` (Vercel auto). Follow-ups `6aa04e8` (Outstanding students-only eligibility fix) and `f423ea1` (StudentDetail null-account crash fix) SSH-deployed same day; all three domains re-verified 200.

## Previous Session (September 5, 2026) — production infra rescue: TLS vhost restored, shared-VPS cookie fix, per-project proxy configs

> No app-code changes — this was all deployment infrastructure on the shared VPS (`76.13.220.161`), which hosts **three** Laravel projects behind one Docker nginx proxy: labsync (`AVILA/labsync`), hulagway (`SABACAHAN/hulagway-backend`), and LuxMap/SOMS here, plus the student PWA on Vercel. New **`DEPLOYMENT.md`** (repo root) is the orientation doc; runbook fixes in `deploy/setup-vps.md`.

### Incident 1 — `ERR_CERT_COMMON_NAME_INVALID` on luxmap.devokss.online
- **Cause**: the public proxy config (labsync's Docker nginx `default.conf`) had **no luxmap vhost** — lost when sibling projects were added. SNI for luxmap fell through to the labsync default 443 block → wrong cert (`CN=labsync...`); HSTS `includeSubDomains` on `devokss.online` made Chrome hard-block.
- **Fix**: restored a luxmap vhost proxying to the existing internal host nginx (`172.18.0.1:8090` → `deploy/nginx-soms.conf` → php8.3-fpm); the already-valid certbot cert at `/etc/letsencrypt/live/luxmap.devokss.online` (synced to `/opt/labsync/certs/luxmap/`) is used.

### Incident 2 — perpetual "419 Page Expired" on labsync (SOMS at same risk)
- **Cause**: the hulagway app's **server** `.env` (repo was clean, VPS had drifted) had `SESSION_DOMAIN=.devokss.online`, leaking its `XSRF-TOKEN`/`hulagway_session` cookies onto EVERY subdomain. Browsers then sent two `XSRF-TOKEN`s (different APP_KEYs) to labsync → CSRF mismatch on all POSTs.
- **Fix**: `SESSION_DOMAIN=null` on the server + `config:clear && config:cache` (cached config silently overrides `.env`); all three proxy vhosts now send delete-headers purging stale domain-scoped cookies. **Hard rule for every app on this box: cookies stay host-scoped.**

### Structural changes (why the repos changed)
- Proxy nginx config split into **one file per project**: `/opt/labsync/.docker/nginx/conf.d/{00-labsync,10-hulagway,20-luxmap}.conf` (directory-mounted — no more single-file clobbering, no inode/restart gotcha). `00-labsync` must stay first (default/catch-all vhost). Canonical copies now tracked: labsync file in the AVILA repo; `deploy/proxy/20-luxmap.conf` here; `deploy/proxy/10-hulagway.conf` in SABACAHAN.
- `deploy/nginx-soms.conf` refreshed to match live (adds `listen 172.18.0.1:8090` for Docker→host traffic; ufw allows `172.16.0.0/12 → 8090`).
- **TLS automation**: labsync's own cert was a static file nothing renewed (would've died Nov 20) — adopted by host certbot; the luxmap-only renewal hook replaced by `/etc/letsencrypt/renewal-hooks/deploy/devokss-sync-certs.sh` syncing all three certs + reloading the proxy (`certbot renew --dry-run` verified).
- `deploy/setup-vps.md` §7 rewritten — the old `certbot --nginx -d luxmap...` instructions would have broken the shared proxy on a fresh setup.
- Incident during verification: recreating the proxy container with only the base compose (not `docker-compose.prod.yml`) 404'd all Vite assets → white screen on labsync; fixed + documented there. Lesson: the proxy is shared infra — always deploy it with **both** compose files, and verify all three domains + `certbot certificates` after any change.

## Previous Session (August 22, 2026) — production launch on Hostinger VPS + security/cleanup pass

> Backend work. The student PWA got matching changes (face verification hardening, verification persistence, env-config fallbacks fixing the Vercel 405) — see `PWA-SUMMARY.md`. **The system is now LIVE**: admin portal at `https://luxmap.devokss.online`, student PWA at `https://luxmap-topaz.vercel.app`.

### Production deployment (Hostinger VPS, native LEMP behind a shared reverse proxy)
- **Topology**: Internet → labsync project's **Docker nginx** (owns ports 80/443, terminates TLS for both domains) → host nginx serving SOMS on `127.0.0.1:8090`/`172.18.0.1:8090` → php8.3-fpm socket. A luxmap vhost was appended to `/opt/labsync/.docker/nginx/default.conf` proxying to the host (labsync itself untouched).
- **Stack installed** on Ubuntu 24.04: nginx, MySQL 8 (`soms` db + least-privilege user), PHP 8.3-fpm + extensions (incl. gd/zip/xml/gmp for PhpSpreadsheet/DomPDF/WebPush), Node 20, Composer, certbot.
- **HTTPS**: cert issued via certbot webroot through the existing labsync certbot volume (`certonly --webroot -w /opt/labsync/certbot/www -d luxmap.devokss.online`); certs copied into `/opt/labsync/certs/luxmap/` (mounted read-only into the container at `/etc/nginx/certs/luxmap/`). Renewal deploy hook `/etc/letsencrypt/renewal-hooks/deploy/luxmap-cert-sync.sh` recopies certs + reloads the container nginx.
- **Scheduler cron** `/etc/cron.d/luxmap-scheduler`: `* * * * * www-data cd /var/www/soms && php artisan schedule:run` (drives the daily fee reminder). No queue worker needed — the app has zero queued jobs.
- **Fresh install**: migrations + seeders run on the VPS (super admin `admin@soms.edu` / `admin123`; seeder data includes institutes/orgs/institution accounts/terms).
- **Deployment artifacts** committed under `deploy/`: `env.production.example` (domain pre-filled, secret generation instructions), `nginx-soms.conf` (internal-port server block), `deploy.sh` (`--first-deploy` seeds; otherwise pull→composer→npm build→migrate→cache→FPM reload), `setup-vps.md` (full guide incl. CI/CD setup).
- **Gotchas solved along the way** (documented here because they WILL recur):
  - `.env` values containing `#` must be double-quoted (`DB_PASSWORD="..."`) or dotenv truncates them as comments.
  - Editing a **single-file bind mount** (labsync's nginx conf) requires same-inode writes AND a container restart — `sed -i` replaces the inode so the container keeps seeing the old file.
  - Container→host traffic is blocked by ufw by default; allowed via `ufw allow from 172.16.0.0/12 to any port 8090`.
  - Static brand assets moved out of gitignored `public/storage/` into tracked `public/branding/` (favicons/logo) and `public/images/` (landing screenshots) — fresh clones would otherwise miss them.

### CI/CD (GitHub Actions)
- **`.github/workflows/deploy.yml`** (new): after the `tests` workflow passes on `main`, SSHes to the VPS and runs `deploy/deploy.sh`; also supports manual `workflow_dispatch`. Secrets: `DEPLOY_SSH_KEY` (required; validated with `ssh-keygen -y` before use), optional `DEPLOY_HOST`/`DEPLOY_USER` with hardcoded fallbacks. Password auth forbidden (`BatchMode=yes`), concurrency-grouped.
- **`tests.yml`**: PHP pinned 8.3 to match production; pest output tee'd and dumped in annotations on failure.
- **Linux CI fix**: Inertia's package default page path is `resources/js/Pages` (capital P) but this repo uses lowercase `pages` — invisible on Windows, broke every component assertion on Linux. New **`config/inertia.php`** pins `page_paths`/`testing.page_paths` to `resource_path('js/pages')`.
- Lint failures fixed (unused vars in academic-terms/fees/payment-accounts pages). Suite green on ubuntu-latest: **318 passed (1437 assertions)**.

### Face verification hardened (false-accept fix — another person could pass before)
- Backend `FaceController::enroll` now requires **min:3 descriptor samples** (was min:1); new `Api\FaceTest` case locks it in.
- Matching/threshold changes live in the PWA (see PWA-SUMMARY) — threshold tightened 0.55→0.45, consensus matching instead of best-sample, 3-sample enrollment template required.

### Bug fixes & cleanup
- **Attendances migration made idempotent** (`2026_08_02_135628`): drops are guarded by actual schema state (`getForeignKeys`/`getIndexes`/`hasColumn`) — the old in-closure try/catch never fires because Blueprint executes statements after the closure returns, which caused `1091 Can't DROP 'attendances_webauthn_credential_id_foreign'` and left the DB partially migrated. All 22 pending migrations then ran cleanly against production MySQL.
- **Dead code removed**: `GpsValidationService`, `AttendanceStatus` enum, `AttendancePolicy` (never authorized against; read dropped columns), `QrCodeService` trimmed to the two used methods (`encryptPayload`, `generateQrSvg`) + its dead-method unit test deleted, unused `EventPolicy` import, unused frontend stores (`eventStore.ts`, `organizationStore.ts`), dead `'is_active' => true` in `HeadController::store`.
- **Latent bugs fixed**: unreachable `event_id` fallback in `AttendanceService::scan()` that called undefined `findByEventAndUser()`; broken route `GET /api/attendance/event/{event}` (controller method never existed) removed; duplicate `/dashboard` route definition removed (kept `/dashboard`, which everything actually uses).
- **Inertia data-passing bugs** (silent request failures): `admin/device-bindings/Index.vue` unbind passed `{ reason }` as the options object so the DELETE went out with no payload → silent 422, button "did nothing". Same misuse in `shift-requests/Index.vue` approve/reject silently dropped admin remarks. Both now send `data:` correctly and close dialogs onSuccess only.
- **Reverse-proxy correctness**: `$middleware->trustProxies(at: '*')` in `bootstrap/app.php` — behind TLS-terminating proxies Laravel now sees https scheme/secure cookies properly.

### Admin portal UI tweaks
- Dashboard subtitle no longer enumerates all org codes ("across ICS-ISC · ..." removed); green Current-Term card shows only the **Active** badge (Scope block removed).
- LuxMap branding: favicon (`luxmap.ico`) + apple-touch/png links in `app.blade.php` and the `/app` landing; logo swapped to `public/branding/luxmap.png` everywhere (`AppLogo`, auth card, error page, institutes fallback); `/app` hero mockup enlarged (320px → 460px, wider image column).

## Previous Session (August 10, 2026) — single active session + PWA install landing page + deploy readiness

> Backend + admin-portal work. The student PWA got matching changes (offline map fallback, install prompt, security-gate hardening) — see `PWA-SUMMARY.md`.

### One active session per account (device-bound tokens)
- **Migration** `2026_08_12_000005` adds nullable, indexed `personal_access_tokens.device_fingerprint`.
- **`AuthService`** (`attempt`, `register`, new `issueToken`) tags every API token with the calling device's fingerprint (from the `X-Device-Fingerprint` header) and **revokes that device's previous token** so each device holds at most one session.
- **`AuthController`** passes the fingerprint header into `attempt()`/`register()`.
- **`DeviceBindingService`** now revokes the old device's tokens when a binding transfer is **approved** (and on **unbind**), so the previous device is logged out immediately after the binding moves.
- Tests (`DeviceTest` +3): token tagged per device / one session per device; approving a transfer revokes the old device's token while the new device's survives.
- **Login 500 fix**: the pending `device_fingerprint` migration had never been run against MySQL (`Unknown column 'device_fingerprint'`). Ran `php artisan migrate --force`. Two stray `create_paymongo_tables` / `drop_payment_submissions_table` migrations (from the abandoned PayMongo plan) were **rolled back and deleted** — `payment_submissions` table + `payments.payment_submission_id` FK restored via a new `2026_08_12_000006_restore_payment_submission_fk_on_payments` migration. Full suite **321 passed**.

### PWA install landing page (`GET /app`)
- **`LandingController::app()`** + public route `GET /app` (`app.landing`), renders `resources/views/pwa-landing.blade.php` — a promotional page (LuxMap green/amber theme, Plus Jakarta Sans): hero with **Open App** + **Install App** buttons and a large `dashboard.png` mockup (no phone frame / no image shadows), feature cards, a 3-screenshot showcase (shadow removed), a 3-step "How to install", and an amber CTA band.
- **Install button** uses `beforeinstallprompt`; since the prompt only fires on the PWA's own origin, the button navigates to `PWA_URL` where the PWA auto-surfaces its install banner.
- `services.pwa.url` config (`PWA_URL` env) drives the target; `.env`/`.env.example` updated.
- Tests (`LandingPageTest`): public page renders install content + configurable URL.

### Deploy readiness (PWA on Vercel, API on Hostinger)
- **`config/cors.php`** added (env-driven): `paths: api/* + sanctum/csrf-cookie`, `allowed_methods: *`, `allowed_origins` from `CORS_ALLOWED_ORIGINS` (comma-separated), `allowed_headers` incl. `Authorization` + `X-Device-Fingerprint`.
- **`.env`/`.env.example`** gain `PWA_URL`, `CORS_ALLOWED_ORIGINS`, and clarified `APP_URL`.
- PWA side: `vercel.json` (SPA rewrite + `no-cache` on `/sw.js`), `.env.example` documenting `VITE_API_URL`/`VITE_QR_KEY`/`VITE_VAPID_PUBLIC_KEY`; API already returns relative `/storage/...` URLs and the PWA prefixes the `VITE_API_URL` origin.
- **LuxMap rename**: `APP_NAME=LuxMap`; admin login subtitle, landing page meta, and test updated.

## Earlier on August 9, 2026 — admin dashboard overview + transactions Excel export

> Backend/admin-portal only; the student PWA was unchanged this session (see PWA-SUMMARY.md for the device-binding pairing).

### Admin dashboard rewrite (`/admin/dashboard`)
- **`Admin\DashboardController`** rebuilt as a single overview: scope (heads/officers → their org, session `current_organization_id` override, super admin → all), selected-term resolution, and a rich prop set.
- **Income is paid-only**: `total_income` sums `Payment::paid()` (status `paid`) scoped to org + term; exempted money is reported separately as `exempted_amount` (`Payment::exempted()`). `income_breakdown` splits paid income into `fees` vs `penalties`.
- **`income_chart`** — monthly paid-income series; grouping happens in PHP (not DB date functions) so SQLite tests and MySQL agree; the current month is highlighted for an active term. `seriesAxis()` builds the months inside the term's start/end window (fallback: months present in data, then current month).
- **`org_breakdown`** — per-org `students` (via `EligibilityService::studentIds`) + `officers`; `stats` add distinct student/officer counts and pending verifications.
- **`officerQuery` fixed**: replaced `whereHas('organizations', wherePivotIn(...))` (which emits a broken `pivot_in` SQL clause) with a direct subquery on `organization_user` selecting distinct `user_id` for staff roles — heads are not counted as their own org's officers.
- **Frontend**: `admin/Dashboard/Index.vue` rewritten (stat cards Income/Exempted/Students/Officers/Pending, term picker via router + axios reload, income bar chart, income donut, org breakdown chart, recent payments, upcoming events). New `components/charts/DashboardBarChart.vue` (income-focused, currency `formatPhp`, on-top bar labels, tooltips) + `DashboardDonut.vue` (Net Expenses donut with center revenue).
- Tests: `DashboardTest` (9) — guests redirect, admin access, non-admin forbidden, term exposure + active default, income scoped to term, fee/penalty breakdown, org students+officers, officer unified dashboard, no-term render. (An incidental term-year collision in the income test was fixed.)

### Transactions total excludes waived/exempted amounts
- `PaymentService::totalAmount()` now passes `exclude_exempted`; `PaymentRepository::sum()` filters out `status = 'exempted'` **or** `isExempted = true`. The Payments Transactions summary card therefore shows only actually-collected money (matches the earlier dashboard income semantics). Regression test added.

### Transactions Excel export (new)
- **Route** `GET /admin/payments/export` → `PaymentController::export` (officers + heads; super admin forbidden), registered **before** the `{uuid}` route.
- **`app/Services/PaymentExportService.php`** (PhpSpreadsheet, mirrors `AttendanceExportService`): one row per transaction item with columns **Receipt No. | Date | Student Name | Student No. | Organization | Academic Term | Type | Description | Amount | Payment Method | Reference No. | Status | Processed/Exempted By | Notes**. Exempted rows get an amber row fill (`FFFEF3C7`); header row styled. Filename `payments-{term-slug}.xlsx`.
- **`PaymentController::export()`** builds filters (scope org ids, selected term, `include_fees`/`include_penalties` toggles, `fee_ids[]`/`event_ids[]` item filters via `parseIdList()` for comma-separated or repeated ids). Index props `export_fees` (posted fees in scope+term) + `export_penalty_events` (published/completed events in scope+term) feed the picker.
- **`admin/payments/Index.vue`** — **Export** button in the Transactions toolbar opens a dialog: Include Fees / Include Penalties toggles plus scrollable multi-select lists of specific fees and penalty events (empty selection = all of that type; Download disabled when both toggles off). Download builds the query and triggers the streamed download.
- Tests (`AdminPaymentsTest`, +3): officer/head allowed + super admin 403 + xlsx content-type/disposition; workbook parsed back with receipt numbers present and exempted row amber-filled; fee-only/penalty-only/individual-fee filtering. Full suite: **317 passed (1429 assertions)**.

## Earlier on August 9, 2026 — device binding + face recognition (attendance/device security)

### One-device binding (new `DeviceController` API)
- **Tables** (all migrated `2026_08_12_0000xx`):
  - `device_bindings` — `user_id` (FK cascade), `device_fingerprint` (unique index), `device_meta` (JSON), `bound_at`. A student account can be bound to exactly **one** device at a time.
  - `device_transfer_requests` — pending moves of a binding to a new phone: `user_id`, `from_fingerprint`, `to_fingerprint`, `to_meta`, `status` (pending/approved/rejected), `expires_at` (24h), `status_changed_by`.
  - `device_unbind_audits` — admin action trail: `user_id`, `device_fingerprint`, `device_meta`, `reason`, `unbound_by`.
- **Endpoints** (`Api\DeviceController`, auth + the `X-Device-Fingerprint` header):
  - `GET /api/device/status` — current binding (+ `bind_token`, managed state, face-enrolled flag) or `null` before any bind.
  - `POST /api/devices/bind` — idempotent: binds the presented fingerprint; same fingerprint re-binds silently (rotates the bind token); rejects a fingerprint already bound to another account.
  - `POST /api/devices/transfer/request` — new phone requests a transfer (pending); a phone matching the **already-bound** fingerprint is rejected (422 — it must just re-bind).
  - `GET /api/devices/transfer/requests` — list with an `incoming`/`outgoing` direction per request.
  - `POST /api/devices/transfer/requests/{transfer}/approve` / `.../reject` — only callable **from the currently bound device**; approving moves the binding to the new fingerprint; the requester cannot approve their own transfer.
  - Transfer request creation emits a **notification** for the account owner.

### Face enrollment / verification (new `Face` API)
- **`face_enrollments`** table (`2026_08_12_000001`): `user_id` (FK cascade), `descriptors` (JSON, **encrypted at rest** via the app key), `enrolled_at`.
- **Endpoints** (`Api\FaceController`):
  - `POST /api/face/enroll` — upsert: replaces the previous 128-float descriptor array; validates 128 floats in `[-1, 1]`.
  - `GET /api/face/enrollment` — own descriptors only (another user's id → 404).
  - `DELETE /api/face/enrollment` — remove own enrollment.
- `User` gained `hasOne(FaceEnrollment)` (`User.php`), and `deviceBinding()`.
- Adviser enrollment requirement: `GET /api/device/status` reports `is_face_enrolled`; the PWA new-app onboarding gates /security check on both presence + binding.

### Admin device-binding portal (`/admin/device-bindings`)
- **`Admin\DeviceBindingController`**: `index` (super_admin sees all; heads auto-scoped to their organizations' students; search by student number / fingerprint), `unbind` (admin only, **reason required** via `DeviceUnbindRequest`).
- `unbind` **removes only the binding** and writes a `device_unbind_audits` row — the student's **face profile + enrollment are kept** so they can re-bind without re-enrolling.
- New Inertia page **`admin/device-bindings/Index.vue`** — search + scoped list + Unbind-with-reason **Dialog**.
- **`PermissionRegistry`**: `device_bindings` module added for `super_admin` + all heads (officers/students → 403). Sidebar shows "Device Bindings".

### Tests / verification
- 25 new tests: `Api\FaceTest` (7), `Api\DeviceTest` (11), `Admin\DeviceBindingTest` (7). Full suite: **307 passed (1263 assertions)**; admin `npm run build` + ESLint clean; PWA `npm run build` (incl. `vue-tsc`) clean — face models verified in `dist/models/` + SW `/models/` cache-first route.

## Earlier on August 9, 2026 — payment accounts viewable by officers + QR image view; receipt number parity with the student PWA

### Payment accounts: officers can view; QR image now viewable
- **`routes/web.php`**: `GET /admin/payment-accounts` is now open to **heads + officers** (read-only for officers); `POST`/`DELETE` remain heads-only.
- **`PaymentAccountController::index`**: new `can_manage` prop (`isSuperAdmin() || $user->hasRole(UserRole::headRoles())`) replaces the dead `can_manage_all`; officers receive `can_manage = false`.
- **`PermissionRegistry`**: `payment_accounts` added to `ADMIN_OFFICER_MODULES` so officers get the "Payment Account" sidebar item (view-only). (An accidental `payment_submissions` module for officers was reverted — the Pending Verification tab is reached through the Payments module.)
- **`admin/payment-accounts/Index.vue`**: each account now renders a **QR thumbnail** + a **"View QR" modal** (large image, account details, "Open in new tab"); the Configure form **previews the newly selected file**; the **Configure form and Remove button are gated on `can_manage`** (officers see a read-only list).

### Officer-side receipt number matches the student side
- **`admin/payments/Show.vue`**: the Official Receipt panel header now shows the **actual `receipt_number`** from the batch's receipts (the same number the student sees in the PWA) instead of the batch UUID, with a "+N more" note when a batch issued multiple receipts. The UUID is retained in the page title/breadcrumbs.

### Tests / verification
- `AdminPaymentsTest`: "payment accounts are viewable by officers but managed only by heads" — officer `GET` ok + `can_manage=false`, officer `POST` forbidden, super admin `GET` still forbidden.
- `AdminEventsTest`: `/admin/payment-accounts` removed from the officer-forbidden module list.
- `PermissionRegistryTest`: officer modules now include `payment_accounts`.
- Full suite: **282 passed (1165 assertions)**; `npm run build` passes; prettier clean.

## Earlier on August 8, 2026 — payment transaction batches, UUID ids, receipt UI, outstanding ordering

### Payments: one row per transaction session (membership + penalty exemptions collapse into a single row)
- New `payments.batch_id` (uuid): every payment created in the same cash / exemption / submission-approval session shares one `batch_id`. `PaymentService::recordCash`, `exemptObligations`, and `settleFromSubmission` stamp the batch (`PaymentService.php`); `PaymentRepository::paginateBatches()` + `forBatches()` paginate/slice by batch so a batch is never split across pages.
- `PaymentController::index` now renders the Transactions tab as grouped **batches** (`groupTransactionBatches()`): one row per session showing student, obligation item badges, batch total + count, method, status (`paid` / `exempted`), date, uuid link. Pagination covers # of batches; `transactions_total` still sums all matched payments.

### Payment detail page — receipt design + exemption visibility
- `admin/payments/Show.vue` rewritten around a new controller payload (`batch`, `student`, `organization`, `term`, `history`, `can_process`):
  - **Official-receipt-style card** (dashed border): header `#UUID8` + date + term; Payer / Organization spread with `justify-between`; itemized table with per-item exempt/amount; total + count + **amount in words**; reference; issued receipt numbers; a highlighted **"Exemption Granted"** panel showing the exemption **reason** (`notes`), the officer who granted it, and when.
  - **"All Payments This Term"** — every other batch the student made for the same term, each linkable; the current batch is highlighted.
- `show()` now resolves by `uuid` (`showByUuid` / `findByUuid`) instead of int id.

### Payment identifiers are now UUIDs (admin-facing)
- New columns `uuid` (unique) + `batch_id` (indexed) on `payments`. Model auto-generates `uuid` on create; factory seeds both. Migration `2026_08_11_000002` backfills existing rows (`uuid` = `batch_id` = fresh uuid per row).
- Admin URLs are `/admin/payments/{uuid}` (route param `{uuid}`, string binding). Legacy DB int PK + int `id` are retained for the **mobile API** (`/api/payments/{id}`) so the existing app client keeps working; `PaymentResource` ids unchanged.

### Outstanding / receipts / per-page polish
- **Outstanding tab sorted by balance desc** (`sortByDesc('total_balance')`) — students with an outstanding balance stay on top; students just cleared (e.g. newly exempted) sink to the bottom.
- Receipt card Payer/Organization row now uses `justify-between` (spread instead of bunched left).
- Payments index `per_page` **default changed 25 → 30** (applies to Transactions, Pending Verification, and Outstanding tabs).

### Tests
- `AdminPaymentsTest` updated (`transactions.*.amount` → `transactions.*.total`, pagination meta stays on batches) + two new tests: **exempted fee+penalty appear as one transaction batch**, and **show page exposes batch, exemption reason, and term history**. `AdminPaymentsTest` 12 passing; `Api\PaymentTest` 9 passing. Full suite: **280 passed (1141 assertions)** + the 1 pre-existing flaky `AcademicTermsAdminTest` "heads cannot review shift requests" (duplicate `institutes.code` in seeding).
- `pint` formatted changed files; `eslint` clean on `Index.vue`/`Show.vue`. `vue-tsc` blocked by pre-existing global tsconfig type-root errors, unrelated to these files.

## Earlier on August 8, 2026 — payments portal role reallocation + term-scoped monitoring

### Role reallocation: fees / payments / pending verification / payment-accounts
- **Super admin is fully removed** from fees, payments, pending verification, and payment-accounts — direct URLs return 403 via the `routes/web.php` role groups (not just hidden sidebar items).
- **Heads only** (`ssc_head, institute_head, sro_head`): set fee + penalty amounts, create/manage payment accounts, monitor paid/unpaid by term (view-only, no processing). **Officers only** (`ssc_officer, isc_officer, sro_officer`): record cash payments, grant exemptions, approve/reject pending cashless submissions.
- `PermissionRegistry`: super admin modules trimmed to `dashboard, heads, users, institutes, notifications, activity_logs, shift_requests, academic_terms`; `payment_submissions` dropped from `HEAD_MODULES` + `ADMIN_OFFICER_MODULES` (sidebar "Pending Verification" item removed — reached only via the Payments tab); `payment_accounts` dropped from `OFFICER_MODULES` (later re-added to `ADMIN_OFFICER_MODULES` for officer **view** access — see Latest Session Aug 9); `OFFICER_CAPABILITIES` swapped `manage_*` for `view_fees` / `view_penalties`.
- New semantic: `UserRole::staffRoles()` (officers only) gates processing actions — `PaymentController::authorizeProcessor()` / `canProcess()`, `PaymentSubmissionService::authorizeVerifier()` (drives `can_verify`); `officerRoles()` (heads + officers) is unchanged for PWA/API scoping. Heads are monitor-only: `admin/payments/StudentDetail.vue` hides Record Cash / Exempt / reason when `can_process` is false.
- `PaymentSubmissionController::scopedOrgIds()` signature fixed (took `Request`, called with `User`); `PaymentController` undefined-method 500 fixed (`accountRow` → `accountFor`).

### Payments admin page — term dropdown, search, date filters, pagination, totals
- `PaymentController::index` resolves the selected term (dropdown, default `AcademicTermService::current()`), threads it into **transactions, pending, and outstanding** datasets.
- **Summary card**: a single context-aware card above the tab bar — the active tab decides which total shows (Transactions / Outstanding / Pending). Totals reflect **all** matched records, not just the current page.
- **Transactions**: student search (name/#); date range moved into a **Date Filters dialog** (no inline date inputs; Apply lives in the dialog, outside Apply button removed); paginated via the reusable `Pagination.vue`. `PaymentRepository` refactored into a shared filter builder + `paginate()` / `sum()`; `PaymentService` gains `paginatedList()` / `totalAmount()`.
- **Pending Verification**: searchable (`pending_search`), scoped to the selected term, grouped per `group_key`, paginated, with aggregate total (`pendingSnapshot`).
- **Outstanding**: now computed for **all eligible students in scope/term** (was search-only) — paginated list + aggregate total (`outstandingSnapshot`). Heavier per page load by design (user-approved).
- Fixed latent bug: `ObligationService::forUser()` read `$item['organization_id']` but `feeObligations()` emits `org_id` — undefined array key whenever fees exist.

### Tests / verification
- `AdminPaymentsTest` (10 tests): role access, term default + filter, transaction search/date-range, **pagination + full-scope totals**, pending search/term/total, outstanding aggregate/pagination, payment-accounts **head-managed** (opened to officer *view* on Aug 9 — see Latest Session), `can_process` / `can_verify`. Updated `AdminFeesTest`, `AdminEventsTest`, `PermissionRegistryTest` (sidebar module removal locked in). Full suite: **279 passed (1096 assertions)**; `npm run build` passes.

## Earlier on August 8, 2026 — payments ledger + fee/penalty refactor

### `payments` is now a transaction ledger only (fees/penalties computed on demand)
- **Core rule**: the `payments` table holds **only actual transactions** — a row is created only when a student pays or a head grants an exemption. It is **never pre-populated** with unpaid obligations. Outstanding balances are computed dynamically on every request.
- **Fees**: `FeeService::studentObligations()` is unchanged and already dynamic — posted fees scoped by org (SSC/ISC/SRO) × institute/program × `required_years`, annotated `obligation_status` (`paid` via completed payment, `exempted` via exempted payment, else `due`). Nothing writes fee obligations to `payments`.
- **Penalties**: new `app/Services/PenaltyService.php` → `studentOutstanding(User)` computes penalties **without persisting**:
  - orgs of the student (`EligibilityService::userOrganizations` — extracted/shared with `FeeService`),
  - required events with `status IN (published, ongoing, completed)` (completed always; published/ongoing must be `ended()`),
  - every required `qr_configuration` with no attendance = **1 absence**,
  - `amount = total absences × latest org `penalty_fee` (`PenaltyFee::currentAmountFor`)`,
  - skips events already settled (completed **or** exempted payment for that event). Never writes rows.
- **Pre-population removed**: deleted `PenaltyGenerationService`, the `GenerateEventPenalties` command (`penalties:generate`), the `everyThirtyMinutes()` scheduler entry, and the `generateForEvent()` call in `EventService::completeAttendance`.
- **New endpoint**: `GET /api/fees/my/penalties` → `FeeController::penalties` returns the computed obligations `{ data: [...] }` (event + event.organization, absences, missing_qr_configurations with type/valid_from/valid_until, amount, status `pending`).
- **Tests**: `PenaltyTest` rewritten for dynamic computation — per-missing-QR charge, full-attendance → none, latest-amount, settled/exempted exclusion, **never persists** (payments count stays 0), ended-published included, draft/future excluded. Full suite: **258 passed, 2 pre-existing** (`EventTest` `/start` + `/cancel` 404).

### Fee/Penalty refactor (unified obligations model) — same period
- Dropped `fee_user` pivot + `penalties` table (`2026_08_08_000003`); unified `payments` reworked (`2026_08_08_000002`): `fee_type` (`fee`|`penalty`), `event_id`, `isExempted`, `exempted_by`, `exempted_at`, `paid_at`, `notes`, unique `(user_id, event_id)`; `penalty_fee` table (`2026_08_08_000001`): org-scoped `amount`/`effective_at`/`set_by`, seed carry-over from `organizations.config.penalty_amount`.
- `PaymentResource` adds derived `absences` + `missing_qr_configurations` (from event QR configs minus scanned attendance) for penalty rows — computed, no column.
- Admin **Fees page** (`/admin/fees`, `admin/fees/Index.vue`) now owns both fees **and** the penalty amount: segmented **Fees / Penalty** toggle, per-org penalty amount input → `POST /admin/fees/penalty` (`FeeController::storePenalty`, head-only + scope-checked). `PenaltyFeeService::current()` added. Removed `/admin/penalty-fees` routes + `Admin\PenaltyFeeController`; `PenaltyFeeRequest` deleted. Sidebar `penalties` module removed.
- Backend `npm run build` passes.

## Previous Session (August 7, 2026)

### Push notifications (Web Push / VAPID) — new
- **Recipients**: for an org-scoped message the recipient set is the union of the org's covered students and the org's officers/heads. `NotificationService::recipientsForOrganization()` — SSC covers all enrolled students; ISC covers its institute's students; SRO covers its program's students — merged with everyone holding a `UserRole::officerRoles()` pivot role in that org (deduped).
- **Delivery**: every DB notification now also triggers a Web Push via **`minishlink/web-push`** (new composer dep). `WebPushService::sendToUser()` queues a VAPID-signed push to each of the user's `push_subscriptions`; on `isSubscriptionExpired()` it auto-deletes the dead subscription. No third-party account — keys are P-256 VAPID.
- **Storage**: new `push_subscriptions` table (`user_id`, `endpoint` unique, `p256dh`, `auth`) replaces the single-string `users.push_token`. `PUT /api/notifications/push-token` now validates/upserts a full subscription `{ endpoint, keys: { p256dh, auth } }`; new `DELETE /api/notifications/push-subscription` removes it. (The old `push_token` column is now unused.)
- **Triggers**:
  - `FeeController::publish` → `notifyFeePosted` — "Fee posted: {name} — {amount} due by {date}".
  - `EventController::publish` → `notifyEventPosted` — "New activity: {title} — {org} • {date} • {venue}".
  - **Fee due reminders**: new `FeeDueDateReminder` command (`php artisan notifications:fees-due`) picks `posted` fees with `due_date` in `[now, now+3days]` and sends `notifyFeeDue` — "Fee due in N day(s)". Scheduled `dailyAt('08:00')` in `routes/console.php`.
- **PWA**: `vite-plugin-pwa` switched to `injectManifest` + a custom `src/sw.ts` (push + notificationclick handlers), `services/push.ts` subscribes/unsubscribes, wired into `authStore.login()`/`logout()`; `VITE_VAPID_PUBLIC_KEY` added. See `pwa-soms/PWA-SUMMARY.md`.
- **Config**: VAPID keys in `.env`/`.env.example` (`VAPID_SUBJECT`, `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`) read through `config/services.php → services.webpush`. `.env.example` also gained the missing `QR_ENCRYPTION_KEY` placeholder parity note (existing known gap, unchanged behavior).
- **Tests**: `Api\NotificationTest` reworked for the subscription endpoint (+ upsert + delete cases); new `Feature\PushNotificationsTest` covers recipient union, fee/event posting notifications, the 3-day reminder command, and the out-of-window exclusion. Full suite: **248 passed, 2 failed (pre-existing `/start` + `/cancel`)**.

### Officer Workspace Migration (Laravel admin panel)
- **Architecture**: The PWA is now **students-only**. All officer functionality moved into the Laravel admin panel. Officers authenticate, manage events + QR configs, and export attendance there; heads are view-only for events; super admin retains full control.
- **Separate login pages**:
  - `/login` → **`OfficerSessionController`** + **`OfficerLoginRequest`** — **ID number** (`student_number`) + password, requires a staff/officer role (`hasStaffRole()`). Renders `auth/OfficerLogin` (PWA-style design).
  - `/admin/login` → **`AdminSessionController`** + existing `LoginRequest` — **email** + password (heads/super admin). Renders `auth/AdminLogin` (PWA-style design). Old `auth/Login.vue` removed.
  - `/logout` redirects back to the right login based on role. Root `/` → officer login.
- **Role gates** (`EnsureUserHasRole`): base admin group now includes `ssc_officer,isc_officer,sro_officer`. Fees/payments/penalties wrapped in a heads+super_admin-only group (officers 403). Event **view** (index/show/calendar) for all admin roles; event **control** (create/edit/update/delete/publish/unpublish/complete, QR config, attendance export) gated to `role:super_admin,ssc_officer,isc_officer,sro_officer` — heads are view-only.
- **Permissions**: `PermissionRegistry::ADMIN_OFFICER_MODULES = ['dashboard','events','calendar','notifications']`; `AppSidebar` branches on `permissions.role` (not module count) so officers get the admin nav.
- **Admin event management (backend)**: `Admin\EventController` gained create/store/edit/update/destroy/publish/unpublish/complete (+ `qr` page + `exportAttendance`); new **`Admin\QrConfigurationController`** (store/update/generate/destroy, same-event config guard + scope). **`AttendanceExportService`** extracted (shared by the API + admin export) — `AttendanceController::exportEvent` now delegates to it.
- **Admin frontend**: new `admin/events/{Create,Edit,QrConfig}.vue` (Leaflet added to the admin frontend + `GeofenceMap.vue` ported), `Index.vue` (uuid links + New Activity button + `can_manage_events`), `Show.vue` rewritten to current schema with officer action buttons + Download Attendance; officer-aware dashboard (`DashboardController` `officer_mode` + `Dashboard/Index.vue` officer view).
- **Prerequisite fixed**: admin events/calendar now expose `uuid` and link `/admin/events/{uuid}` (was numeric-id → 404); `Show.vue` no longer references dropped columns.
- **PWA students-only**: `WorkspaceService::getAvailableWorkspaces` returns only the student workspace; PWA officer routes/pages removed (see PWA-SUMMARY.md).
- Tests: `OfficerAuthenticationTest`; updated `AdminAuthenticationTest` (admin at `/admin/login`) + `RoleMiddlewareTest` (officer role passes); new **`AdminEventsTest`** (uuid scoping, officer control/head view-only, officer module 403s, super admin control); updated `WorkspaceServiceTest`.
- **Login form matches the PWA (post-migration)**: `resources/js/layouts/auth/TcgcAuthLayout.vue` rewritten to the PWA login layout — full-page `#f4f7f5`, TCGC `/bg.webp` banner on top for small screens / left for desktop, **no `/logo.png` on small screens**, PWA-style green heading + amber accent bar. `auth/OfficerLogin.vue` no longer shows a "Sign in as admin/head" cross-link.
- **QR Config "Reuse last session"**: `admin/events/QrConfig.vue` — the reuse checkbox is **disabled until a QR is generated** on the event (`lastGeneratedConfig`); when checked it **fills the form** with the last generated session's location/radius/required-years, and `saveConfig()` submits `reuse_from` (omitting those fields) so the backend copies them. (Earlier the form always sent default radius/years, which blocked reuse.) Added `AdminEventsTest` reuse case.
- **QR code PDF download**: `GET /admin/events/{event}/qr-configurations/{config}/download` → `Admin\QrConfigurationController@download` (officer + super admin only). Renders `resources/views/pdf/qr-config.blade.php` via **`barryvdh/laravel-dompdf`** (new dependency): event title on top, date + time below, Time In/Out, `valid_from – valid_until`, and the QR **centered at 70% width**. Embeds the stored SVG QR (dompdf renders SVG natively — avoids the imagick-only PNG backend in simple-qrcode). `QrConfigurationController` now shares a `buildPayload()` between `generate` and `download`. `QrConfig.vue` "Download" now links to the PDF (was the raw SVG). Added `AdminEventsTest` PDF cases.

### Completed
- **New endpoint `GET /api/attendance/events`** → `AttendanceController@studentEvents`. Returns `{ organization: {id,name,type}, data: [...] }` where each item is a per-event attendance summary: `event` (uuid, title, event_date, venue, status, organization), `attended_count`, `total_qr_configs` (event's QR config count), `complete` (all QR sessions attended), and `attendances[]` (id, qr_configuration_id, type, scanned_at, synced_at).
- `AttendanceService::getStudentEventsByOrg()` — groups the user's attendances by `qrConfiguration.event_id` (filters out null-config rows) and computes counts. Drives the PWA per-org attendance view.
- **Fixed SQLite/MySQL schema mismatch**: migration `2026_08_02_135628` now drops the old attendances columns on **all** drivers (rebuilds the table on SQLite since `ALTER TABLE DROP COLUMN` can't remove an FK-referenced column). Previously the SQLite test schema kept `event_id` NOT NULL, so every attendance write failed in tests. This un-broke the whole `AttendanceTest` file.
- `QrConfiguration` model now uses `HasFactory` (factory existed but wasn't wired → `QrConfiguration::factory()` was undefined).
- Updated stale tests: `AttendanceServiceTest::rejects duplicate attendance` now uses `qr_configuration_id` (old test wrote the dropped `event_id` column). Added tests for the new endpoint.
- **Events expose required years**: `EventResource` now includes `required_years` — the merged, unique `required_years` list across all the event's QR configurations (`['all']` takes precedence). `EventRepository::all()`/`getUpcoming()` and `EventController@show` eager-load `qrConfigurations` to avoid N+1. Added `EventTest` cases for aggregation and the `all` precedence.

### Security fix — event/QR-config authorization (same session)
- **`AccessScopeService::scopeOrganizationIds()` no longer falls back to a student's enrollment orgs.** Previously a pure student got their SSC/ISC/SRO in the *manage* scope, so `isWithinScope()` (used by `EventController@store/storeDraft`, `SomEventPolicy@update/delete`, and every QR-config mutation via `Gate::authorize('update', $event)`) let any student create/update/delete events and QR configs in their own orgs. Now the manage scope is only orgs where the user holds an officer/head role; **read access** (`viewableOrganizationIds`) is unchanged, so students still browse their orgs' events.
- **`QrConfigurationController` now scopes configs to their event**: `update`/`generate`/`destroy` abort 404 if `$config->event_id !== $event->id` (prevents cross-event manipulation via the `{config}` id), and `store` rejects `reuse_from` unless it references a config of the same event (422).
- Tests: `AccessScopeServiceTest` "pure student has no manageable organizations"; `EventTest` student cannot create/update/delete their org's events (403), officer of another org cannot modify (403), creating org's officer can; new **`QrConfigurationTest`** (student/other-org officer 403s, own-org officer allowed, cross-event config 404, `reuse_from` same-event 422).
- **Officer workspace isolation (same session)**: `EventController@index` and `SomEventPolicy::view` no longer use `viewableOrganizationIds` for users with officer roles. New `resolvedScopeIds()` returns **manage scope only** (`scopeOrganizationIds`) when `hasOfficerRole()`, and viewable (student) scope for pure students; super admin gets all orgs. This means an officer can only **list, view, and manage events of their own organization(s)** — no-org-filters and tampered `organization_id` values now resolve to the officer's manage orgs (403 for others). `GET /api/events/upcoming` is likewise scoped (was returning SSC events to anyone); `EventService::getUpcoming()`/`EventRepository::getUpcoming()` now accept an org-id array. QR-config view endpoints inherit the tightened `view` policy.
- Tests: officer lists only their own org's events, cannot list/view another org's event (403), can list/view own org's; pure student can list/view their own org's events.

- **Event attendance export (same session)**: new `GET /api/events/{event}/attendance/export` → `AttendanceController@exportEvent`, gated by `Gate::authorize('update', $event)` (org's officers + super admin only; others 403). `AttendanceService::getEventExportData()` builds an attendance matrix (per-QR-config time columns, students sorted by name). Streams a real **.xlsx** via `phpoffice/phpspreadsheet` (new dependency): header block `EVENT NAME / DATE / TIME FROM-TO`, then `ID NUMBER | NAME | TIME IN (QR CONFIG {id}) | TIME OUT (QR CONFIG {id}) | ...`, blank cell when a config wasn't scanned. Test count updated below.

### Notes
- **Offline sync fix (same session)**: `POST /api/attendance/sync` now processes records **inline** via `AttendanceService::syncOffline` (was dispatching the `ProcessAttendanceSync` queue job and returning success immediately — with `QUEUE_CONNECTION=database` and no worker running, attendance was never saved). Response is now `{ processed, saved, skipped, results }`; duplicates are skipped. The `ProcessAttendanceSync` job was deleted. Added tests proving records are saved and duplicate batches yield one row.
- **Attendance export timezone fix (same session)**: `getEventExportData()` now formats `scanned_at` in **`Asia/Manila`** (`->setTimezone('Asia/Manila')`) — the app stores `scanned_at` as UTC (PWA sends `toISOString()`), so the Excel previously showed UTC times (e.g., 08:25 AM) while the app showed Manila time (04:25 PM). Added `AttendanceExportTest` timezone case (08:25 UTC → "04:25 PM").
- **QR removal confirmation (same session)**: `admin/events/QrConfig.vue` now uses a proper **Dialog** ("Remove QR Configuration") instead of `window.confirm`, warning that **attendances recorded using this QR will be deleted**. To match, both `Admin\QrConfigurationController::destroy` and the API `QrConfigurationController::destroy` now delete `attendances` with that `qr_configuration_id` before deleting the config. Added `AdminEventsTest` case (attendances removed).
- **"Published" → "Posted" (admin)**: `admin/events/Index.vue` status badges now render friendly labels (`published` → "Posted") like the PWA and `Show.vue` already did. No backend value changes.
- **Activity Log (same session)**: every officer action is logged to `event_logs` with the acting user + timestamp — event create/update/delete/publish/unpublish/complete (via `EventService::log`, now public) and new entries for **QR config create/update/generate/delete** + **attendance export** (logged in `Admin\QrConfigurationController` / `Admin\EventController@exportAttendance`). New **`/admin/activity-logs`** page (`Admin\ActivityLogController` + `admin/activity-logs/Index.vue`) lists Officer / Action / Event / Timestamp, scoped to the user's manage orgs — **heads see their officers' actions**; officers + super admin see it too. Added `activity_logs` module to `PermissionRegistry` (all portal roles) and the sidebar (icon History; also renamed the old "Logs" label for notifications to "Notifications"). Tests: action logging + org-scoped activity log.
- **Activity Log filters + pagination (same session)**: `/admin/activity-logs` now supports a **From/To date range filter** (`from`/`to` query params → `whereDate('event_logs.created_at', ...)`), an Apply/Reset UI, and uses the reusable **`Pagination`** component (rows-per-page selector 10–100 + Previous/Next that preserve the filters via `withQueryString()`). Added an `AdminEventsTest` date-filter case.
- **Heads-managed Fees (same session)**:
  - Schema: `fees` gained `term` (free text) + `required_years` (JSON, default `["all"]` — 1st–4th year); dropped `type`/`frequency`; `status` is now `draft`/`posted`. New **`fee_user`** pivot (`fee_id`, `user_id`, `amount`, `status` pending/paid, unique pair).
  - `FeeService`: `create` (draft), `update` (syncs assignments when posted), `publish` (**assigns students**: SSC → all enrolled; ISC → institute students; SRO → program students; filtered by `required_years`), `unpublish` (removes assignments), `delete` (removes assignments; **payment records preserved** — `payments.fee_id` is `nullOnDelete`).
  - `PaymentService::complete` marks the student's `fee_user` row `paid`; `FeeResource`/API `GET /fees` scoped to the student's assignments with pivot; API fee mutations now require a **head** role (explicit checks — the `Gate::before` super-admin override would otherwise bypass the policy).
  - `FeePolicy` + admin routes: fees **control** is heads-only; fees **view** is heads + super admin; **super admin is view-only for fees and events** (event control group is now officers-only; `canManageEvents` = staff roles only).
  - Admin frontend: `fees/Index.vue` (term/required-years/assigned/status columns + New Fee), `Create.vue`, `Edit.vue` (with All / 1st–4th year checkboxes), `Show.vue` (Post/Unpost/Edit/Delete). PWA fees page shows real pivot pending/paid + term/org.
  - Tests: `FeeServiceTest` (assignment scoping SSC/ISC/SRO × years, draft no-assign, unpost/delete, update sync, payments kept), rewritten `Api\FeeTest` (student sees only assigned fees with pivot; students/super admin cannot create), new `AdminFeesTest` (heads control, super admin view-only, officer 403), `AdminEventsTest` super admin view-only.
- Remaining pre-existing failures: `EventTest` "can start event" / "can cancel event" — the `/start`/`/cancel` endpoints don't exist (documented in prior sessions). Test count: **241 passed, 2 failed (pre-existing)**.
- New composer dependencies: `phpoffice/phpspreadsheet` (event attendance export), `barryvdh/laravel-dompdf` (QR PDF download).
- Behavior note: an officer who is *also* enrolled as a student now sees only their officer orgs' events via the API (strict isolation). The student events browser lists events of the student's enrolled orgs and works for pure students; officer-role users are scoped to their manage orgs everywhere.

## Previous Session (August 6, 2026)

### Completed
- **Organizations now link to institutes/programs**: New migration `2026_08_05_153115` adds `institute_id` + `program_id` (nullable FKs) to `organizations` with a **unique `[institute_id, program_id]` pair**. `Organization` model gained `institute()`, `program()`, `scopeForInstitute()`, `scopeForProgram()`. ISC/SRO orgs are now discovered via these FKs instead of name/code matching.
- **Org-based resolution refactor**: `AccessScopeService`, `EventService::getStudentOrganizationStats()`, and `AttendanceService::getStudentStats()` now resolve ISC/SRO through `organization.institute_id` / `organization.program_id`.
- **New student events route**: `GET /api/events/student` → `EventController@studentEvents` (student-facing org/event browser for the PWA).
- **Seeder updates**: `OrganizationSeeder` populates `institute_id`/`program_id` for ISC/SRO orgs (with `update()` fallback for existing rows).

### Notes / Known Discrepancies
- `POST /api/events/{event}/start` and `POST /api/events/{event}/cancel` do **NOT exist** (older summary listed them). `EventService` has no start/cancel methods; `EventRequest` status allows only `draft`, `published`, `completed`.
- `GET /api/attendance/event/{event}` is registered in `routes/api.php` but `AttendanceController@eventAttendance` is **undefined** → the route 500s if hit.
- `AttendanceService::scan()` no longer calls `decryptPayload()` — it looks up the `QrConfiguration` (or `Event` by id) directly and dedups on `[qr_configuration_id, user_id]` / `[event_id, user_id]`. `QrCodeService::decryptPayload()` is defined but **never called** app-wide (the PWA does its own Web Crypto decrypt).
- **Dead code**: `GpsValidationService` (no callers), `AttendanceStatus` enum (no references).
- **Latent bugs**: `AttendanceRepository::findByEventAndUser()` referenced at `AttendanceService.php:37` but never defined; `AttendancePolicy::manageable()` reads dropped `attendance.organization_id`; `QrCodeService::generatePayload()` references dropped `events.attendance_end`; `AppServiceProvider` imports non-existent `EventPolicy` (dead import; the registered policy is `SomEventPolicy`).
- `QR_ENCRYPTION_KEY` is set in `.env` but **missing from `.env.example`** — fresh setups fall back to `app.key` (base64), and `hex2bin()` of it produces garbage. Must be added to `.env.example`.
- **Admin Events pages are stale** vs the schema: `resources/js/Pages/admin/events/Show.vue` still renders dropped columns (`type`, `latitude`, `longitude`, `geofence_radius`, `max_participants`, `attendance_start`, `attendance_end`), and event links use numeric `event.id` while `getRouteKeyName()` = `'uuid'` → **broken event detail navigation** (should use `event.uuid`).

### Key Files Modified
- `database/migrations/2026_08_05_153115_add_institute_id_program_id_to_organizations.php` — NEW org↔institute/program FKs + unique pair
- `app/Models/Organization.php` — institute()/program() relations + forInstitute/forProgram scopes
- `app/Models/User.php` — push_token (from `2026_07_24_000080`)
- `app/Services/AccessScopeService.php` — resolves orgs via institute/program FKs
- `app/Services/EventService.php` — getStudentOrganizationStats via org FKs
- `app/Services/AttendanceService.php` — getStudentStats via org FKs
- `app/Http/Controllers/Api/EventController.php` — new studentEvents()
- `database/seeders/OrganizationSeeder.php` — populates institute_id/program_id

### Previous Sessions (August 2, 2026)
- **Attendances table simplified**: Dropped `organization_id`, `qr_data`, `gps_latitude`, `gps_longitude`, `gps_accuracy`, `device_info`, `ip_address`, `is_offline`. Now `qr_configuration_id`, `user_id`, `scanned_at`, `synced_at`.
- **ProcessAttendanceSync queue job**: Bulk sync dispatches a queued job that processes records in background.
- **EventRequest**: `organization_id` required only on POST (create), nullable on PUT (update).
- **QrCodeService**: `hex2bin($key)` + `OPENSSL_RAW_DATA` for AES-256-CBC encrypt/decrypt matching PWA Web Crypto.
- **QR config times**: `valid_from`/`valid_until` explicit UTC via `setTimezone('UTC')->toIso8601String()`. Added `valid_time_from`/`valid_time_until` raw time strings to payload.
- **ReportService**: Attendance report joins `events` table for `organization_id`.
- **Event logs**: All event actions logged to `event_logs` (created, updated, published, unpublished, started, completed, cancelled, deleted).
- **Event UUID**: `uuid` column, `getRouteKeyName()` returns `'uuid'`, `EventResource` returns `uuid` as `id`.
- **Events**: `type` and `latitude/longitude/geofence_radius/max_participants` dropped; these live on `qr_configurations` now.

## 1. Tech Stack
- **Backend**: Laravel 12, PHP 8.3 (production; composer constraint `^8.2`)
- **Frontend**: Inertia.js 2.x + Vue 3.5 (Composition API, TypeScript)
- **UI**: shadcn-vue (Tailwind CSS)
- **Auth**: Laravel Sanctum (API tokens), `EnsureUserHasRole` middleware
- **PDF/QR**: `simplesoftwareio/simple-qrcode` (QR generation), `openssl_encrypt` (AES-256-CBC payload encryption)
- **Testing**: Pest

## 2. Database Schema

### Users
| Column | Type | Purpose |
|---|---|---|
| id | bigint | PK |
| student_number | varchar(20) unique nullable | Student ID for PWA login |
| name | varchar | Full name |
| email | varchar unique | Login identifier for admin portal |
| password | varchar | Hashed (bcrypt) |
| remember_token | varchar | Laravel "remember me" cookie |
| must_change_password | boolean default false | **NEW (Nov 13)** — forces the PWA change-password screen; cleared on change |
| phone | varchar(20) | nullable |
| year_level | tinyint(1-5) | nullable |
| sex | varchar(10) | nullable (M/F) |
| profile_photo | varchar | nullable |
| push_token | text | nullable | Device push token for notifications |
| is_enrolled | boolean default false | TRUE = onboarded/propagated |
| institute_id | FK → institutes | nullable | Student's institute |
| program_id | FK → programs | nullable | Student's program |
| email_verified_at | timestamp | nullable |
| created_at, updated_at | timestamp | |
| deleted_at | timestamp | soft deletes |

**Removed columns**: `is_active` (replaced by `is_enrolled`), `institute` (string, replaced by `institute_id` FK), `program` (string, replaced by `program_id` FK), `institution_password_enc` (Nov 13 — no institution API re-auth anymore)

### Organizations
| Column | Type | Purpose |
|---|---|---|
| id | bigint | PK |
| parent_id | FK → organizations | nullable | Parent org for hierarchy |
| institute_id | FK → institutes | nullable | **NEW (Aug 5)** — links ISC orgs to their institute |
| program_id | FK → programs | nullable | **NEW (Aug 5)** — links SRO orgs to their program |
| name | varchar | |
| code | varchar unique | e.g. `SSC`, `ICS-ISC`, `BSCS-SRO` |
| type | enum(ssc,isc,sro) | OrganizationType |
| description | text | nullable |
| config | json | e.g. `{"penalty_amount": 50}` |
| is_active | boolean | |
| created_at, updated_at, deleted_at | | |

Unique constraint: `[institute_id, program_id]` (nullable columns). ISC/SRO orgs are matched to students via `institute_id`/`program_id` rather than name/code string matching.

### Organization Hierarchy
```
SSC (ssc)
└── ICS-ISC (isc) — e.g. Institute of Computer Studies
│   └── BSCS-SRO (sro)
│   └── BSBA-SRO (sro)
└── IAS-ISC (isc)
    └── AB English-SRO (sro)
```

### Organization_User (pivot)
| Column | Type |
|---|---|
| organization_id, user_id | FKs |
| role | varchar (`UserRole` enum value) |
| position | varchar nullable |
| assigned_at | timestamp nullable |

### Institutes
| Column | Type |
|---|---|
| id | bigint |
| code | varchar unique (e.g. `ICS`) |
| name | varchar |
| logo_path | varchar nullable |
| is_active | boolean |

### Programs
| Column | Type |
|---|---|
| id | bigint |
| institute_id | FK → institutes |
| code | varchar (e.g. `BSCS`) |
| name | varchar |
| is_active | boolean |

### Institution Accounts (REMOVED Nov 13, 2026)
`institution_accounts` (mock institution API: `stud_id`, hashed `password`, name/sex/year, `is_graduated`/`is_enrolled`) was dropped by migration `2026_11_13_000003`. Student accounts now come from the admin **Student Import**; there is no institution-login fallback or profile sync. (Historical: seeded with 100 BSCS students, password `12345678`.)

### Events
| Column | Type |
|---|---|
| id | bigint |
| organization_id | FK → organizations |
| title | varchar |
| description | text nullable |
| venue | varchar nullable |
| attendance_start, attendance_end | datetime |
| event_date | date |
| qr_secret | text nullable |
| status | varchar default 'draft' |
| created_at, updated_at, deleted_at | |

Status flow: `draft` → `published` → `ongoing` → `completed` or `cancelled`

**Removed columns**: `type`, `latitude`, `longitude`, `geofence_radius`, `max_participants`

### QR Configurations
| Column | Type |
|---|---|
| id | bigint |
| event_id | FK → events |
| type | enum(time_in, time_out) |
| valid_from, valid_until | time (event_date + time = full datetime) |
| latitude, longitude | decimal(10,7) nullable | Geofence center |
| geofence_radius | int nullable |
| required_years | json | e.g. `["1","2","3","4"]` or `["all"]` |
| qr_data | text | Base64 SVG data URI (the QR image) |
| is_generated | boolean |

### Event Logs
| Column | Type |
|---|---|
| id | bigint |
| event_id | FK → events |
| user_id | FK → users |
| action | varchar | created, updated, deleted, published, unpublished, started, completed, cancelled |
| details | json nullable |
| created_at | timestamp |

### Attendances
| Column | Type |
|---|---|
| id | bigint |
| user_id | FK → users |
| qr_configuration_id | FK → qr_configurations, nullable, nullOnDelete |
| scanned_at | datetime |
| synced_at | datetime nullable |
| created_at, updated_at | timestamp |

Unique constraint: `[qr_configuration_id, user_id]`
**Removed**: `event_id`, `organization_id`, `qr_data`, `gps_latitude`, `gps_longitude`, `gps_accuracy`, `device_info`, `ip_address`, `is_offline`, `webauthn_credential_id`

### Removed Tables
- **enrollments** — replaced by `institute_id` + `program_id` + `is_enrolled` on users
- **webauthn_credentials** — passkey feature removed entirely
- **webauthn_credential_id** FK from attendances — removed

### Device Binding + Face Recognition (Aug 9)
| Table | Column | Purpose |
|---|---|---|
| `device_bindings` | user_id FK, device_fingerprint (unique), device_meta json, bound_at | One device per account |
| `device_transfer_requests` | user_id FK, from/to_fingerprint, to_meta json, status (pending/approved/rejected), expires_at, status_changed_by | Move a binding to a new phone |
| `device_unbind_audits` | user_id FK, device_fingerprint, device_meta, reason, unbound_by | Admin unbind trail |
| `face_enrollments` | user_id FK, descriptors json (encrypted at rest), enrolled_at | Biometric descriptor (128 floats) for the PWA |

## 3. Auth & Roles

### UserRole Enum
```php
enum UserRole: string {
    case STUDENT = 'student';
    case SRO_OFFICER = 'sro_officer';
    case ISC_OFFICER = 'isc_officer';
    case SSC_OFFICER = 'ssc_officer';
    case SRO_HEAD = 'sro_head';
    case INSTITUTE_HEAD = 'institute_head';
    case SSC_HEAD = 'ssc_head';
    case SUPER_ADMIN = 'super_admin';
}
```

### Role Groups
- `adminPortalRoles()`: super_admin, ssc_head, institute_head, sro_head
- `headRoles()`: ssc_head, institute_head, sro_head
- `staffRoles()`: ssc_officer, isc_officer, sro_officer
- `officerRoles()`: heads + staff officers
- `adviserRoles()`: institute_head, sro_head (shown on Advisers page)

### Route Middleware
```php
// web.php
$adminRoles = 'super_admin,ssc_head,institute_head,sro_head';
Route::middleware(['auth', 'verified', "role:{$adminRoles}"])->group(...)
```

`EnsureUserHasRole` middleware checks `$user->hasRole($roles)` via the `organization_user` pivot.

### Permission Registry
`App\Support\PermissionRegistry` — maps roles to capabilities and UI modules:

| Role | Sidebar Modules |
|---|---|
| SUPER_ADMIN | dashboard, heads, users, institutes, notifications, **device_bindings**, **student_import** |
| SSC_HEAD | dashboard, advisers, officers, events, calendar, fees, payments, notifications, **device_bindings** |
| INSTITUTE_HEAD / SRO_HEAD | dashboard, students, officers, events, calendar, fees, payments, notifications, **device_bindings** |

> Fees + Penalty management are consolidated under the single **Fees** module (`/admin/fees` has a Fees/Penalty toggle); there is no separate `penalties` sidebar module.

### Auth Flow (Admin Portal)
1. Login via email + password (web login page)
2. `HandleInertiaRequests` resolves permissions via `PermissionRegistry::permissionsFor($user)`
3. Sidebar renders modules from `permissions.modules`

### Auth Flow (PWA / API) — local-only since Nov 13, 2026
1. Login via `student_number` + password → `AuthService::attempt()` (exact `student_number` only; email no longer accepted)
2. `Hash::check` against `users.password`; super admins are rejected here (Admin Portal only); `is_enrolled = false` rejected
3. Accounts are provisioned by the super admin's **Student Import** (`/admin/students/import`) — new users get the temporary password `student` and `must_change_password = true`
4. First PWA login with the temp password redirects to the change-password screen; `POST /api/change-password` clears the flag
5. While the flag is set, `EnsurePasswordChanged` (`password.changed`) only allows `/api/user`, `/api/logout`, `/api/change-password`; other endpoints 403 (`password_change_required`)

## 4. API Endpoints

### Auth (api.php)
```
POST   /api/login                 — { student_number, password, device_name? }
POST   /api/logout
GET    /api/user
POST   /api/change-password       — { current_password, password, password_confirmation }
GET    /api/workspaces
PUT    /api/workspace/{organization}
```
> Removed Nov 13: `POST /api/register`, `POST /api/institution/auth`, `POST /api/me/refresh`, `GET/PATCH /api/onboarding`, and all `/api/shift-requests*` routes.

### Events
```
GET    /api/events
POST   /api/events
POST   /api/events/draft/store
GET    /api/events/{event}
PUT    /api/events/{event}
DELETE /api/events/{event}
POST   /api/events/{event}/publish
POST   /api/events/{event}/unpublish
POST   /api/events/{event}/complete
GET    /api/events/upcoming
GET    /api/events/student        — NEW: student-facing org/event browser
```

> **Note**: `POST /api/events/{event}/start` and `POST /api/events/{event}/cancel` are **NOT implemented** (older docs listed them). There is no start/cancel endpoint in the API.

### QR Configurations
```
GET    /api/events/{event}/qr-configurations
GET    /api/events/{event}/qr-configurations/last
POST   /api/events/{event}/qr-configurations
PUT    /api/events/{event}/qr-configurations/{config}
POST   /api/events/{event}/qr-configurations/{config}/generate
DELETE /api/events/{event}/qr-configurations/{config}
```

### Attendance
```
POST   /api/attendance/scan          — { qr_configuration_id, scanned_at } → server looks up config/event, dedups
POST   /api/attendance/sync          — { records: [{ qr_configuration_id, user_id, scanned_at }] } → dispatches ProcessAttendanceSync
GET    /api/attendance/history       — ?organization_id=&per_page=&page=
GET    /api/attendance/student-stats — per-org (SSC/ISC/SRO) attendance totals
```

### Device Binding (Api\DeviceController — auth + `X-Device-Fingerprint` header)
```
GET    /api/device/status          — current binding (or null) + bind_token + is_face_enrolled
POST   /api/devices/bind           — idempotent bind of the presented fingerprint
POST   /api/devices/transfer/request — request moving the binding to a new device (pending; 422 if from the bound device)
GET    /api/devices/transfer/requests — transfer list (incoming/outgoing direction)
POST   /api/devices/transfer/requests/{transfer}/approve — only from the bound device; moves the binding
POST   /api/devices/transfer/requests/{transfer}/reject   — only from the bound device
```

### Face Enrollment (NEW, descriptors encrypted at rest)
```
POST   /api/face/enroll         — upsert 128-float descriptor array (validated) by/for the user
GET    /api/face/enrollment      — own descriptors (another user's id → 404)
DELETE /api/face/enrollment      — remove own enrollment
```

### Fees, Payments, Penalties, Receipts, Notifications, Reports, Audit Logs, Organizations
```
GET    /api/fees/my                 — student's computed outstanding fees (obligation_status per fee)
GET    /api/fees/my/penalties       — student's computed outstanding penalties (never persisted; derived from attendance)
POST   /api/fees                    — create fee (head-only)
PUT    /api/fees/{id}               — update fee (head-only)
DELETE /api/fees/{id}               — delete fee (head-only; payment records preserved)
GET    /api/payments                — payment/transaction history (filters: organization_id, user_id, status, payment_method, fee_type)
POST   /api/payments                — record an actual payment/exemption transaction (fee_type fee|penalty, fee_id/event_id, amount, payment_method)
PATCH  /api/payments/{id}/complete  — mark transaction completed (+ auto receipt)
PATCH  /api/payments/{id}/exempt    — waive/exempt (clears payment_method, sets isExempted)
PATCH  /api/payments/{id}/refund    — refund a completed transaction
GET    /api/payments/{id}/receipt   — receipt for a transaction
GET    /api/receipts                — receipt index
GET    /api/reports/attendance|financial|penalty — reports (penalty report reads transactions; no auto-generated obligations)
GET    /api/audit-logs              — activity log index
GET    /api/notifications           — notification list (+ read / read-all / push-token / push-subscription)
GET    /api/organizations           — organizations
```
> **Design rule**: outstanding fees and penalties are **computed dynamically**; `payments` only stores transactions (payment or exemption). There is no `penalties` resource — penalty obligations come from `GET /api/fees/my/penalties`.

## 5. Key Architectural Decisions

### Enrollment Removal
Students' institute/program affiliation is stored directly on `users` as `institute_id` + `program_id` FKs. The `enrollments` table was dropped. Onboarding no longer requires ISC/SRO organizations to exist — a student can be placed in an institute/program without an org record.

### `is_active` → `is_enrolled`
`is_enrolled` represents "has completed onboarding and is fully propagated in the system." Replaced `is_active` everywhere. Students are NOT considered enrolled until they complete onboarding.

### Institute/Program Strings → FK
Old `institute` (varchar, e.g. "ICS") and `program` (varchar, e.g. "BSCS") columns on users replaced with `institute_id` and `program_id` foreign keys to the `institutes` and `programs` tables.

### Organizations → Institute/Program FK (Aug 5)
`organizations` also gained nullable `institute_id`/`program_id` FKs (unique pair). ISC orgs are tied to an institute, SRO orgs to a program. `AccessScopeService`, `EventService`, and `AttendanceService` resolve a student's ISC/SRO workspaces via these columns instead of name/code matching.

### Stub User Pattern (REMOVED Nov 13, 2026)
Historically, first login via the institution API created a stub User (`student_number`, `name`, temp password, `is_enrolled = false`) and onboarding set institute/program. This whole flow was deleted: students are now provisioned by the super admin's Student Import (temp password `student` + forced password change), and login requires an existing, enrolled local user.

### Passkey/WebAuthn Removal
`web-auth/webauthn-lib` package removed from the backend. All backend models, controllers, services, migrations, routes for WebAuthn deleted. `webauthn_credential_id` dropped from attendances. The PWA's old Biometric Settings page (`profile/Settings.vue` + `services/webauthn.ts`) and its route/type were removed on Aug 9, 2026 — no remaining `/webauthn/*` callers.

### QR Encryption
QR data is AES-256-CBC encrypted. The key is `config('services.qr_key')` (`QR_ENCRYPTION_KEY` env, 64-hex) falling back to `app.key`. Payload fields: `event_id`, `qr_config_id`, `type`, `event_title`, `event_date`, `time_from`, `time_to`, `valid_time_from`, `valid_time_until`, `venue`, `valid_from`, `valid_until` (UTC ISO8601), `latitude`, `longitude`, `geofence_radius`, `issued_at`.
- Backend only **encrypts** (`QrCodeService::encryptPayload()`) when generating QR images. `decryptPayload()` exists but is **unused** — attendance validation is done server-side by looking up the `QrConfiguration`/`Event` directly; the PWA decrypts the QR client-side with Web Crypto.

### QR Storage
`qr_data` on qr_configurations stores the SVG data URI (base64 image), not the encrypted text. The encrypted payload is embedded within the QR image itself.

## 6. Admin Web Routes

```
/admin/dashboard         — Dashboard
/admin/users             — User list (super_admin only)
/admin/heads             — Head management (super_admin only)
/admin/advisers          — Advisers read-only list (ssc_head only)
/admin/officers          — Officer management (all heads)
/admin/officers/assign   — Assign officer
/admin/officers/search   — Search candidates (JSON)
/admin/institutes        — Institute CRUD (super_admin only)
/admin/students          — Student list (institute_head, sro_head only); search now also matches email
/admin/students/import   — **NEW (Nov 13)** Student Excel import (super_admin only; template download + result table)
/admin/events, /calendar — event views (officers control; heads view-only; event dates must be today or later)
/admin/fees              — Fees **and Penalty** management (Fees/Penalty toggle; per-org penalty amount via POST /admin/fees/penalty; heads control)
/admin/payments          — payment transactions view (tabs: Transactions / Pending Verification / Outstanding; per_page default 30)
/admin/payments/{uuid}   — payment batch detail (receipt view + student term history + exemption reason)
/admin/notifications     — Notification log
```
- `/admin/device-bindings` (NEW Aug 9) — device binding management (super_admin all; heads scoped to their orgs' students), search + Unbind-with-reason (audit trail kept), in the heads+admin role group (officers/students 403).

## 7. Frontend Architecture

### Layout Stack
```
AppShell → SidebarProvider
  ├── AppSidebar (modules from permissions)
  └── AppContent (SidebarInset)
      ├── AppSidebarHeader (breadcrumbs + avatar initials)
      └── <slot> (page content, wrapped in p-4 md:p-6)
```

### Key Components
- `AppSidebar.vue` — renders nav items from `permissions.modules`, active detection via `page.url`
- `AppSidebarHeader.vue` — top bar with breadcrumb + notification bell + avatar initials
- `Pagination.vue` — reusable pagination with per-page selector (10/30/50/100)
- `StatCard.vue`, `PageHeader.vue` — UI primitives
- `useFlashToast.ts` — watches `router.on('finish')` for session flash messages, shows vue-sonner toasts

### Sidebar Module Rendering
```ts
// modules from backend permissions
const officerModules = modules.filter(m =>
  ['dashboard', 'heads', 'advisers', 'users', 'officers', 'events', 
   'calendar', 'fees', 'payments', 'penalties', 'notifications', 
   'institutes', 'students'].includes(m)
)
// Rendered if modules.length >= 5 (admin, not student)
```

## 8. Testing
- Framework: Pest
- Test count: **329 tests, 1560 assertions** (Dec 10 — student import name-split + student-officer tests added; suite green locally on PHP 8.2 and in CI on PHP 8.3)
- Test files: `Feature/Api/{Auth,LoginFlow,InstitutionAuth,Event,Attendance,Fee,Payment,Penalty,Notification,Organization,Report,Face,Device}Test`, `Feature/Admin/{AdminUsers,AdminHeads,AdminOfficers,AdminAdvisers,AdminInstitutes,DeviceBinding,Payments,Fees,Events}Test`, `Feature/Auth/{OfficerAuthentication,AdminAuthentication,RoleMiddleware,EmailVerification,PasswordConfirmation}Test`, `Feature/Settings/*`, `Unit/Services/{AccessScopeService,AttendanceService,QrCodeService,WorkspaceService,PermissionRegistry}Test`
- **Caveat**: `phpunit.xml` runs SQLite `:memory:` while `.env` uses MySQL. The attendances migration (`2026_08_02_135628`) only drops the old columns on MySQL — on SQLite the old columns remain, so test writes using `event_id` pass locally but the column doesn't exist in production MySQL.

## 9. Migrations (Chronological List)

| Migration | Purpose |
|---|---|
| 0001_01_01_000000 | Users table (base) |
| 2026_07_24_000001 | Organizations |
| 2026_07_24_000002 | Organization_user pivot |
| 2026_07_24_000004 | Soms fields: student_number, phone, institute, program, year_level, profile_photo, is_active |
| 2026_07_24_000010 | Events table |
| 2026_07_24_000020 | Attendances (webauthn_credential_id removed) |
| 2026_07_24_000030–000090 | Penalties, Fees, Payments, Receipts, Notifications, push_token, Audit logs |
| 2026_07_31_000001 | Institution accounts |
| 2026_07_31_000002 | Email nullable, sex column on users |
| 2026_08_01_000001 | Institution password on users |
| 2026_08_01_000002 | Institutes table |
| 2026_08_01_000003 | Programs table |
| 2026_08_01_000010 | Add logo_path to institutes |
| 2026_08_01_082638 | is_enrolled, institute_id, program_id on users; drop enrollments |
| 2026_08_01_084432 | Drop institute, program string columns from users |
| 2026_08_01_095516 | Drop is_active from users |
| 2026_08_01_123343 | QR configurations table |
| 2026_08_01_144032 | Drop type from events |
| 2026_08_01_145346 | Event logs table |
| 2026_08_01_152448 | QR config: session→type, time_in/time_out→valid_from/valid_until (datetime) |
| 2026_08_01_153043 | QR config: valid_from/valid_until back to time |
| 2026_08_01_155409 | Drop latitude, longitude, geofence_radius, max_participants from events |
| 2026_08_02_030559 | Add uuid to events |
| 2026_08_02_040155 | Drop attendance_start/end, add time_from/to to events |
| 2026_08_02_135628 | Replace event_id with qr_configuration_id in attendances (MySQL-only drop) |
| **2026_08_05_153115** | **Add institute_id, program_id to organizations (+ unique pair)** |
| **2026_08_08_000001** | **Create `penalty_fees` table** (org-scoped amount/effective_at/set_by; seeds orgs' config.penalty_amount) |
| **2026_08_08_000002** | **Rework `payments`**: add fee_type, event_id, isExempted, exempted_by/at, paid_at, notes, unique (user_id, event_id); drop penalty_id |
| **2026_08_08_000003** | **Drop `fee_user` and `penalties` tables** — obligations are computed, `payments` is transaction-only |
| **2026_08_11_000001** | **Create `payment_submissions` and `payment_accounts` tables** |
| **2026_08_11_000002** | **Add `uuid` (unique) + `batch_id` (indexed) to `payments`** and backfill existing rows (`uuid` = `batch_id` = fresh uuid) |
| **2026_08_12_000001** | **Create `face_enrollments`** (user_id FK, encrypted descriptors json, enrolled_at) |
| **2026_08_12_000002** | **Create `device_bindings`** (user_id FK, unique device_fingerprint, device_meta json, bound_at) |
| **2026_08_12_000003** | **Create `device_transfer_requests`** (from/to fingerprint + status + expires_at) |
| **2026_08_12_000004** | **Create `device_unbind_audits`** (user_id, fingerprint, reason, unbound_by) |
| **2026_08_12_000005** | **Add `device_fingerprint` to `personal_access_tokens`** (one active session per device) |
| **2026_08_12_000006** | **Restore `payment_submissions` FK on `payments`** (abandoned PayMongo cleanup) |
| **2026_09_12_000001** | **Add `trusted_fingerprints` to `device_bindings`** (same-hardware different-browser binds) |
| **2026_09_12_000002** | **Change `device_fingerprint` unique → index** (multiple trusted fingerprints per user) |
| **2026_09_14_000001** | **Add `batch_id` to `receipts`** (one receipt per payment batch, backfilled) |
| **2026_09_14_000002** | **Add `academic_term_id` to `organization_user`** (term-based officer assignments, unique per term) |
| **2026_11_13_000001** | **Add `users.must_change_password`** (forced first-login password change) |
| **2026_11_13_000002** | **Drop `users.institution_password_enc`** (institution API re-auth removed) |
| **2026_11_13_000003** | **Drop `institution_accounts`** (students provisioned via Student Import) |
| **2026_11_13_000004** | **Drop `shift_requests`** (feature removed) |

**Deleted migrations**: `_create_enrollments_table`, `_create_webauthn_credentials_table`, `_add_credential_public_key_to_webauthn_credentials`

## 10. Known Dead Code & Bugs

> **Aug 22, 2026**: every item in this table has been resolved — see "Bug fixes & cleanup" in the Latest Session. Table kept for historical reference.

| Item | Location | Status |
|---|---|---|
| ~~`GpsValidationService`~~ | `app/Services/GpsValidationService.php` | ✅ Deleted (Aug 22) |
| ~~`AttendanceStatus` enum~~ | `app/Enums/AttendanceStatus.php` | ✅ Deleted (Aug 22) |
| ~~`AttendanceRepository::findByEventAndUser()`~~ | called from `AttendanceService.php:37` | ✅ Fixed — unreachable `event_id` fallback branch removed from `scan()` |
| ~~`AttendancePolicy::manageable()`~~ | `app/Policies/AttendancePolicy.php:31` | ✅ Policy deleted + Gate registration removed |
| ~~`QrCodeService::generatePayload()`~~ | `app/Services/QrCodeService.php:52` | ✅ Fixed — all dead methods removed; only `encryptPayload()` + `generateQrSvg()` remain |
| ~~Dead `EventPolicy` import~~ | `app/Providers/AppServiceProvider.php:15` | ✅ Removed |
| ~~`QR_ENCRYPTION_KEY` missing from `.env.example`~~ | `.env.example` | ✅ Added with generation note |
| ~~Stale admin Events pages~~ | `resources/js/Pages/admin/events/Show.vue` | ✅ Already resolved pre-Aug-22 (pages use `event.uuid`; no dropped columns rendered) |
| ~~Event detail links use numeric id~~ | admin frontend | ✅ Already resolved pre-Aug-22 (all links use `event.uuid`) |
| ~~Dead admin stores~~ | `resources/js/stores/eventStore.ts`, `organizationStore.ts` | ✅ Deleted (Aug 22) |
| ~~`/dashboard` registered twice~~ | `routes/web.php:10` + `:114` | ✅ Fixed — duplicate admin-group definition removed; `/dashboard` kept |
| ~~`HeadController::store()` passes `is_active`~~ | `app/Http/Controllers/Admin/HeadController.php` | ✅ Removed |
| ~~Broken attendance route~~ | `routes/api.php` `GET /api/attendance/event/{event}` | ✅ Route removed (controller method never existed) |
