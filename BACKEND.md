# NORA-PPC Backend Foundation

## BF-01 model inventory

The models target the SQL Server `dbo` schema created by the 20 active V1.2 clean-baseline migrations. All models use the integer identity `Id` and physical PascalCase column names. The relationships below list the dependent-to-parent direction. Model collections also expose the corresponding inverse relationships.

| Model | Table | Parent relationships and foreign keys |
| --- | --- | --- |
| `User` | `Users` | — |
| `Customer` | `Customers` | — |
| `CarModel` | `CarModels` | `customer` via `CustomerId` |
| `MasterCv` | `MasterCvs` | — |
| `CvMapping` | `CvMappings` | `masterCv` via `CvId`, `customer` via nullable `CustomerId` |
| `ImportBatch` | `ImportBatches` | `customer` via nullable `CustomerId`, `user` via `UserId`, `targetSnapshot` via nullable `TargetSnapshotId` |
| `ImportValidation` | `ImportValidations` | `importBatch` via `ImportBatchId` |
| `Snapshot` | `Snapshots` | `customer` via `CustomerId` |
| `SnapshotVersion` | `SnapshotVersions` | `snapshot` via `SnapshotId`, `importBatch` via `ImportBatchId` |
| `SnapshotWorksheet` | `SnapshotWorksheets` | `snapshotVersion` via `SnapshotVersionId`, `carModel` via `CarModelId` |
| `SnapshotProduct` | `SnapshotProducts` | `snapshotWorksheet` via `SnapshotWorksheetId`, `duplicateOf` via nullable `DuplicateOfProductId` |
| `SnapshotPeriod` | `SnapshotPeriods` | `snapshotWorksheet` via `SnapshotWorksheetId` |
| `SnapshotOrderDetail` | `SnapshotOrderDetails` | `snapshotProduct` via `SnapshotProductId`, `snapshotPeriod` via `SnapshotPeriodId` |
| `VarianceRun` | `VarianceRuns` | `previousVersion` via nullable `PreviousVersionId`, `latestVersion` via `LatestVersionId` |
| `VarianceResult` | `VarianceResults` | `varianceRun` via `VarianceRunId`, `previousProduct` via nullable `PreviousProductId`, `latestProduct` via nullable `LatestProductId` |
| `VarianceDetail` | `VarianceDetails` | `varianceResult` via `VarianceResultId`, `previousOrderDetail` via nullable `PreviousOrderDetailId`, `latestOrderDetail` via nullable `LatestOrderDetailId` |
| `ExportRequest` | `ExportRequests` | `user` via `UserId`, `customer` via `CustomerId` |
| `ActivityLog` | `ActivityLogs` | `actor` via nullable `UserId`. `User` is the stored actor label. |

For composite FKs, Eloquent looks up the parent by its globally unique `Id`. SQL Server still enforces the additional `CustomerId` or `SnapshotWorksheetId` component. A write that associates a parent must also supply the correct scope column where the schema requires it. `ImportBatch::snapshotVersion()` uses `HasOne` because `ImportBatchId` is unique in `SnapshotVersions`. Product lookups use record IDs or an explicit scope and preserve `ProductNo` as text.

`MasterCv::cvMappings()` includes active and historical rows. `CvMapping::customer()` returns `null` for a global mapping. Resolution priority and workbook formats still need confirmation before matching or import logic is introduced.

## Attribute and audit mapping

| Physical data | Eloquent representation |
| --- | --- |
| `INT`, `BIGINT`, `BIT` | Integer keys, counters, and metrics. `BIT` fields are boolean. |
| `DATE`, `DATETIME` | Immutable dates and datetimes. The application and audit defaults use UTC. |
| `DECIMAL(18,3)` | Scale-three decimal strings, including values beyond floating-point exact precision. |
| JSON in `VARCHAR(MAX)` | Associative arrays for `OldValues`, `NewValues`, `FilterParameters`, and `SourceReferences`. |
| Product, CV, employee, and other codes | Text, including leading zeros, case, and punctuation. |

Nullable fields retain SQL `NULL`. `RegisterDate`, `RegisterUser`, `RegisterPc`, `UpdateDate`, `UpdateUser`, and `UpdatePc` are mapped on all 18 tables. Laravel automatic timestamps are disabled. BF-02 supplies the six audit attributes through the trusted context described below. SQL Server retains its UTC registration default, and absent verified device identities remain `NULL`.

## Mass assignment and user compatibility

The allowlists are `User.Nik`, `User.FullName`, `Customer.CustomerName`, `CarModel.CarModelName`, `MasterCv.CvCode`, and `CvMapping.ProductNo`. Other models use Laravel's default fully guarded configuration. Identity, FK, audit, actor, password, activation, processing status, and variance result attributes require explicit assignment. Factory fixtures use Laravel's factory API in tests.

`User` remains Laravel `Authenticatable`. Its session identifier is `Id`, the original credential lookup used `User`; BF-05A changes the login identifier to `Nik`, while `User` remains the username and audit actor label, and its password attribute is `Password`. Explicit password assignment uses the native `hashed` cast, and serialization hides that attribute. The remember-token column name is disabled. Application authentication, authorization, and account provisioning are subsequent work. The pre-existing Laravel sample seeder was outside BF-01 and was never executed.

## Data access strategy

Use Eloquent for individual records and master data. Use `with()` or `load()` for the relationships a screen or operation needs. For future imports, variance writes, and exports, use Query Builder and batch statements under the conservative **2,000 bindings per SQL statement** limit. Calculate batch size using the number of bound columns and other predicates. CSV or Excel values, CV precedence, authorization, actor assignment, and historical export references remain responsibilities of the relevant future workflow.

## Verification

- `Nora_ppc_BF01_Test` was created separately on SQL Server 2022 and migrated from an empty database with all 20 active migrations. Before write tests, the default connection, Query Builder, Schema facade, and all 18 model connections were checked for `DB_NAME()`, instance `SQL2022`, port `14333`, and trusted TLS. Fixtures ran inside a transaction that was rolled back.
- PHPUnit passed **77 tests and 1,178 assertions** against the isolated configuration. Coverage includes the 18 table mappings and models, both directions of all 28 FKs, schema-driven casts, identity, UTC audit fields, decimal precision, nullable attributes, leading zeros, mass assignment, password serialization, Master CV scopes/history, and Eloquent eager loading.
- To rerun the isolated SQL checks, use the existing clean `Nora_ppc_BF01_Test` database and set `NORA_BF01_SQL_TEST=1` before running `php vendor/bin/phpunit tests/Feature/EloquentModelFoundationTest.php`. Without the opt-in, the SQL write test is skipped.
- Chrome verified Login, Dashboard, Impor Data, Master Customer, Master CV, Kelola Pengguna, Admin and Staff preview, and Advanced Export. Bulk selection preserved 10,001 codes while rendering at most 50 per page. Console and local assets passed with external requests blocked.
- The primary database was read only during BF-01. Its catalog matched the Phase 05E checkpoint after accounting for the two retired history rows. It still had 20 migration entries and zero records in its business and queue tables.
- Pint, PHP lint, and the diff whitespace check for BF-01 files passed. The Import view whitespace found during BF-01 was cleaned up in BF-02.

## BF-02 hybrid audit management

`AuditContext` is the immutable handoff from a trusted caller. It carries a verified actor, an optional verified device, and a timestamp normalized to UTC. Construct it once per operation or batch. Actor and device strings must fit the existing SQL columns. Constructing the context checks that the values can be stored. The authenticated boundary, approved CLI caller, or verified job orchestration must establish the identities before passing them in. The service does not resolve actors from request payloads, IP addresses, or hostnames. Unknown devices remain `NULL`.

`AuditService` is scoped to the Laravel request or job lifetime. Use `runWithContext` around model writes. It restores a previous nested context and clears the operation context on success or failure. Concurrent fibers receive separate contexts. A queue job must establish its own trusted actor and enter a fresh operation scope, including on retries. A CLI write requires the same explicit context. Missing actors fail closed for model writes.

```php
$context = new AuditContext($verifiedActor, $verifiedDevice);

$audit->runWithContext($context, function () use ($customer, $validatedName): void {
    $customer->update(['CustomerName' => $validatedName]);
});
```

### Model and batch rules

| Operation | Audit behavior |
| --- | --- |
| Eloquent insert | Replaces any supplied audit values with UTC `RegisterDate`, the context actor and device, and three `NULL` update fields. |
| Eloquent update | Restores the original registration audit, discards supplied update audit values, and stamps only an actual dirty business change. Audit-only or unchanged saves issue no update. |
| Eloquent delete | Requires a verified actor for a delete. `ActivityLog` rejects model edits and deletes to preserve historical records. |
| Query Builder insert | Pass each validated row through `AuditService::insertAttributes($context, $row)` before batching. Reuse one context and timestamp for that batch. |
| Query Builder update | Pass the validated change set through `AuditService::updateAttributes($context, $changes)`. The helper removes incoming registration and update audit values, then returns only the new update audit fields alongside the business changes. Target rows whose business values actually change. |

The shared model event hooks apply to all 18 business models and perform no actor lookup, additional database query, or recursive save. Eloquent mass assignment continues to exclude the six audit columns. Query Builder, Eloquent bulk operations, raw SQL, and quiet model writes bypass model events. Use the explicit audit helper for trusted bulk writes and keep `ActivityLogs` append-only on those paths as well. Instance atomic counter helpers reject calls because their SQL updates do not include attributes stamped by `saving`; use an explicitly audited Query Builder update for atomic counters. `maxRowsPerInsert` calculates the chunk size under the **2,000 binding** limit, including the six insert audit fields and any reserved bindings.

### BF-02 verification and remaining work

`Nora_ppc_BF02_Test` was created independently with all 20 active migrations. Before any fixture writes, the default connection, Query Builder, Schema facade, and each model connection verified their database name and the trusted SQL2022 endpoint on port 14333. Tests covered inserts on all 18 models, updates on the 17 mutable models, preservation of registration audit, UTC timestamps, optional and verified device handling, missing actors, audit spoofing, no-op saves, query count, append-only logs, nesting and fiber isolation, direct batch writes, and rollback.

The final combined run passed 85 tests and 1,692 assertions, including all 77 BF-01 regressions. The audited single-record update issued exactly one SQL statement. An audit-only save issued zero. The primary catalog still matched the Phase 05E checkpoint, with 20 migration records and empty business and queue tables. Pint, PHP lint, and the workspace-wide `git diff --check` passed.

To rerun both isolated SQL suites, set `NORA_BF01_SQL_TEST=1` and `NORA_BF02_SQL_TEST=1`, then run `php vendor/bin/phpunit tests/Feature`. Fixture writes are rolled back. The production-facing identity sources for authenticated actors, CLI principals, workers, and verified devices belong to their future integrations. Activity Logging, Import, CV matching, Variance, and Export engines remain outside BF-02.

## BF-03 native authentication

The Laravel `web` guard uses the native session driver and an Eloquent provider for `App\Models\User`. The provider delegates to Laravel's Eloquent password verification and rehash behavior. Its only additions are accepting Bcrypt hashes and scoping a native rehash to the verified user's audit context. The original BF-03 login field `username` mapped to `Users.User`; BF-05A replaces it with `nik` mapped to `Users.Nik` (see BF-05A below). In both versions, the hash is `Users.Password`, and `Users.Id` identifies the session account. An account must have `IsActive = 1`. Login uses Bcrypt and preserves the submitted password bytes. Validation does not flash the password, and the form never renders it. Failed credentials, unknown users, and inactive users share the same error message.

The login and logout forms use Laravel's web request-forgery protection. Sign-in regenerates the session ID and sends the user to Dashboard or an allowed internal GET page. The intended redirect is matched against named application routes and discards query parameters. POST logout clears the guard, invalidates the file session and rotates the CSRF token. Remember-me is disabled. Authenticated users who visit Login are redirected to Dashboard. A disabled account is signed out on its next protected request. For HTTPS deployment, configure the session cookie for the HTTPS endpoint.

### Rate limits and route protection

The default limits are five failed attempts per normalized login identifier and IP (username in BF-03; NIK in BF-05A), and 30 failed attempts per IP, both per 60-second window. A successful login clears the credential counter. The IP counter expires normally. `AUTH_LOGIN_CREDENTIAL_ATTEMPTS`, `AUTH_LOGIN_IP_ATTEMPTS`, and `AUTH_LOGIN_DECAY_SECONDS` configure the limits through `config/auth.php`. Tune the IP limit for shared corporate network addresses. The existing file cache stores throttle counters.

All internal pages require an active web session. Preview query parameters grant no access or roles. At the BF-03 checkpoint, Master Customer and Kelola Pengguna required the actual `Admin` role as an interim read-page restriction; BF-04 superseded this with the three-role permission matrix. Master CV exposes a read-only interface to Staff. Management writes and full RBAC remain subsequent work. The navbar displays the authenticated user's name and role.

### Audit context and provisioning

The internal route middleware binds BF-02's audit context using the authenticated model's `User` value. Device identity stays `NULL` until a verified source is available. The context clears when the request ends or throws. Native Bcrypt rehash has a separate short audit scope based on the already-verified account, so it works before the login session is established.

At the BF-03 checkpoint, `Nora_ppc` was empty of accounts. Initial Super Admin provisioning was reserved for BF-05 through a secure mechanism. No default credential or Admin seeder was added. Full RBAC is BF-04.

### Verification

- The final PHPUnit run passed **97 tests and 2,054 assertions**, including all **85 BF-01 and BF-02 tests**. BF-03 coverage includes wrong passwords, unknown and inactive accounts, CSRF, both rate limits, session rotation, disabled sessions, preview bypass, password protection, and audit cleanup on exceptions.
- The BF-03 tests use `Nora_ppc_BF03_Test`, migrated from the 20-file baseline, after checking the Laravel connections and trusted SQL Server endpoint. To rerun, set `NORA_BF03_SQL_TEST=1` and run `php vendor/bin/phpunit tests/Feature/NativeAuthenticationTest.php`.
- Chrome exercised authenticated Staff and Admin sessions using the isolated database and separate file sessions and cache. It verified guest protection, login and logout, denial of old session cookies, CSRF rejection, navbar identity and local Vite assets. The three browser fixtures were deleted from the isolated database. The fixture password was absent from response markup and the isolated application logs.
- The `Nora_ppc` catalog still matched the Phase 05E checkpoint with 20 migration records and empty business and queue tables. Pint, PHP lint, Vite build, Blade compilation, and `git diff --check` passed.

## BF-04 Native Authorization

`UserRole` is the PHP backed enum for `SuperAdmin`, `Admin`, and `Staff`. `User.Role` and nullable `ActivityLog.Role` cast to it. Blade displays `Super Admin` for `SuperAdmin`. A future request that accepts a role must validate it with `Rule::enum(UserRole::class)`, then authorize the requested role and target with `UserPolicy`. The database enforces the same exact values. [Database role standard](DATABASE.md#bf-04-three-role-storage)

`Permission` defines the role-to-permission mapping. `AppServiceProvider` registers a native Gate for each permission, requiring an active user. Internal routes apply BF-03 authentication and audit middleware followed by Laravel's `can` middleware. Blade uses the same Gates. An authenticated user without permission receives HTTP 403; a guest follows the existing login redirect. Login reads the role from the SQL Server account, ignores preview and submitted role values, and reflects persisted role changes on the next request. Super Admin has no global Gate bypass. [Laravel authorization](https://laravel.com/docs/13.x/authorization)

The three role names are fixed. Super Admin retains access to all defined feature permissions, subject to account safeguards. Admin and Staff permissions and menu assignments below are provisional and require a final review before deployment.

| Ability | Super Admin | Admin | Staff |
| --- | --- | --- | --- |
| Dashboard, import Order, riwayat import, revisi snapshot | Yes | Yes | Yes |
| Select Customer/Model Type, all-product export, selected export, bulk codes, export by CV | Yes | Yes | Yes |
| View Master CV | Yes | Yes | Yes, read only |
| Manage Master Customer and Master CV, import CV, restore snapshot | Yes | Yes | — |
| Variance processing | Yes | — | — |
| User management | All roles, subject to account safeguards | Staff targets only | — |
| Assign elevated roles or change an existing account role | Yes, subject to account safeguards | — | — |
| View Activity Logs | Yes | — | — |
| View own profile and change own password | Own account | Own account | Own account |

`UserPolicy` checks both the acting user and the target or requested role. Admin can create Staff and manage Staff targets. An account-role change requires `changeRole`, regardless of whether the caller also passes `update`. The own-profile and password abilities require the target to match the authenticated account. At the BF-04 checkpoint, account writes still awaited BF-05, which subsequently implemented them. In BF-05, any action that could deactivate, demote, or delete an active Super Admin must lock and check the qualifying active Super Admin records in the same transaction as the write, and fail if none would remain. The UI can limit available role choices, but this transaction is the authoritative safeguard.

Permissions for future Order and CV imports, revision and restore, variance, selective/bulk/CV export, viewing Activity Logs, and account management are defined now. Each future controller or action must authorize the relevant permission and perform its own object-level checks. Variance processing is restricted to Super Admin because it was not assigned to Admin or Staff. Activity Log creation is an internal append-only workflow and is not a public capability. Activity Log viewing is reserved for Super Admin when BF-09 adds its route. The CV workbook format remains unverified. BF-04 adds no CRUD or processing endpoint.

### Verification

- All 20 active migrations ran in the clean `Nora_ppc_BF04_Test` database using the verified SQL2022 instance and trusted TLS. `DBCC CHECKDB` passed for the backup restore and clean baseline.
- PHPUnit passed **103 tests and 2,418 assertions**, including all **97 BF-01 through BF-03 regressions**. HTTP tests exercised login, routes, sidebar, navbar, and Master CV controls for all three roles, denied direct and preview access, and showed that a changed database role takes effect in an existing session. Policy tests covered scoped account management and privilege escalation prevention.
- Pint, PHP lint, Vite build, Blade compilation, and `git diff --check` passed. All SQL fixtures were rolled back in isolated databases. Super Admin provisioning remains in BF-05.

## BF-05 provisioning and user management

### First Super Admin

Run the command below in an interactive terminal on the NORA-PPC host under a named, authorized Windows account. Use Windows Integrated Authentication and the configured certificate-validating connection to `Nora_ppc` on `SQL2022`, port `14333`.

```shell
php artisan nora:create-super-admin
```

Check the displayed server and database, then type `Nora_ppc` to confirm the target. Enter the username, NIK as text, full name, and password twice using the hidden prompts. The command disables echo fallback and accepts no password argument. It requires SQL Server 2022 and verified TLS, and takes the operator identity from `ORIGINAL_LOGIN()` on the same NTLM or Kerberos connection. Audit device stays `NULL`. The command creates one active `SuperAdmin` only while the Users table is empty. Use the registered NIK and password on `/login` after BF-05A. BF-05 did not run provisioning against `Nora_ppc`; the operator subsequently reported creating the first Super Admin and successfully signing in.

### Accounts and authorization

Kelola Pengguna uses a 15-row server-side paginator, a literal substring search across username, name and NIK, and role and status filters. Queries for lists and edit forms select only the six public account fields. Super Admin can list all roles. Admin queries are scoped to Staff before filtering. Staff is denied at the route. Creation, editing, activation, deactivation, and reset all require `UserPolicy` authorization, which the write service checks again against the persisted actor and target inside the transaction. Only Super Admin can change a role. Admin can create or manage Staff. Role and status updates consume validated fields, while the audit service generates the audit values. The model preserves registration audit and user history. There is no hard-delete route. An account cannot deactivate itself.

Bootstrap and web account writes take the same database-scoped, exclusive `sys.sp_getapplock` with transaction ownership. A second writer waits up to five seconds. The emptiness check and the check for a remaining active Super Admin run after acquiring the lock and before the write. Role changes and status updates that would remove the last active Super Admin fail and roll back. Every supported writer must use this service so the invariant remains serialized. SQL Server unique indexes on `User` and `Nik` remain the database backstop for duplicates. [Microsoft Learn: SQL Server application locks](https://learn.microsoft.com/sql/relational-databases/system-stored-procedures/sp-getapplock-transact-sql)

### Passwords and sessions

Bootstrap, user creation, reset, and self-service password changes all require at least 12 characters, a maximum of 72 UTF-8 bytes, and confirmation. Password whitespace is preserved. The backend rejects NUL and oversized input before hashing with Laravel Bcrypt. The reset route acts on another authorized account; an account owner must use the self-service page and provide the current password. Laravel CSRF protection and a limit of five password requests per minute apply to the two password endpoints. Login continues to use the BF-03 throttle limits, with the credential key changed to NIK in BF-05A.

At login, the file session stores Laravel's HMAC fingerprint of the password hash. Protected routes use Laravel's session authentication check with a required fingerprint. A reset changes the hash, so old sessions fail on their next protected request. A self-service change updates the fingerprint, regenerates the current session and CSRF token, and leaves other sessions with an obsolete fingerprint. Sessions from before this fingerprint was introduced must sign in again. Inactive accounts fail both login and the active-session check. Password fields are never returned in listing data or flashed back as old input.

### Audit and remaining work

Web writes use the verified persisted username, and provisioning uses the verified Windows SQL login. `RegisterUser`, `UpdateUser`, and the other audit fields come from BF-02. The write service refreshes the actor inside the account lock, so a role or password change that wins a race takes effect before the next protected account operation. Full Activity Logging remains BF-09. BF-05 adds no schema or migration changes.

### Verification

- `Nora_ppc_BF05_Test` was built with all 20 three-role migrations and all database write connections were verified against SQL2022 and trusted TLS. The Artisan command was tested with interactive prompts, hidden input, target confirmation, Bcrypt, actual operator identity, and refusal on a nonempty Users table.
- Two separate SQL connections contested initial provisioning and later contested two simultaneous Super Admin demotions. The first transaction committed in each race, the second waited and was rejected, and exactly one active Super Admin remained. The isolated fixtures were cleaned up.
- PHPUnit passed **112 tests and 2,740 assertions**, including all **103 BF-01 through BF-04 tests**. Coverage includes duplicates, filtered pagination, role and target restrictions, audit, password-byte validation, old-session rejection, CSRF, and absence of a hard-delete endpoint. PHPUnit fixtures rolled back after each SQL test. To rerun BF-05 alone, set `NORA_BF05_SQL_TEST=1` and run `php vendor/bin/phpunit tests/Feature/UserManagementTest.php` against `Nora_ppc_BF05_Test`.
- Chrome verified all three roles, including Staff access denial and self-service password change, Admin Staff creation, edit, duplicate validation and reset, and Super Admin activation and deactivation. The previous Staff session was rejected after reset. All four browser fixtures were removed from the isolated database, and no fixture password appeared in the isolated application logs.
- `Nora_ppc` still matched the BF-04 schema and migration history, with 20 migration rows and empty business and queue tables. Pint, PHP lint, Vite build, Blade compilation, and `git diff --check` passed.


## BF-05A NIK authentication and profile refinement

**Status: implementation and initial manual verification reported; automated regression verification pending.**

### Authentication

- The sole login identifier is `nik` mapped to `dbo.Users.Nik`, together with the existing password. Username is not an alternative login credential. `Users.Id` remains the session identifier; `Users.User` remains the username and verified audit actor label.
- NIK is text, with leading zeros and alphanumeric values supported. `UserAccountInput::identityRules()` enforces required UTF-8 text, a 50-byte maximum and no NUL. Browser `autocomplete="username"` identifies the credential field for password managers, not the database column.
- `SessionController` requires an active account, retains native authentication and the audited Bcrypt provider, regenerates the session and stores the password-hash fingerprint. Error messages for incorrect credentials, unknown NIK and inactive accounts remain generic. Existing account-management and password-session safeguards remain in place.
- The configured default limits remain five failed attempts per NIK/IP and 30 per IP per 60 seconds. The credential key uses the `login:nik:` prefix and a SHA-256 digest of the stored NIK spelling (resolved using the database collation), a NUL separator and the IP; unknown NIKs use a lowercase fallback. Successful login clears the credential counter. Case and whitespace behavior must be verified in regression tests.

### Profile navigation

The authenticated navbar uses a clickable profile button with the actual name and role, a disclosure indicator, and a dropdown with **Ubah Password** (`profile.password`) and **Logout** (POST `logout` with CSRF). The self-service password page requires the current password; resetting another account remains a separate authorized action in Kelola Pengguna.

Frontend changes are confined to the Blade navbar, modular Vanilla CSS and Vanilla JavaScript. The dropdown is designed to close on outside clicks and Escape, returning focus to its toggle on Escape. No additional dependencies or schema changes are required.

Relevant files:

- `app/Http/Controllers/Auth/SessionController.php`
- `app/Support/Auth/UserAccountInput.php`
- `resources/views/auth/login.blade.php`
- `resources/views/components/navbar.blade.php`
- `resources/css/layouts/navbar.css`
- `resources/js/components/profile.js`
- `resources/js/app.js`

### Database protection and verification

The operator reported creating the first operational Super Admin in `Nora_ppc`, signing in using NIK and seeing the profile dropdown with both options after a successful Vite build. Full dropdown behavior and all three roles have not yet been independently verified for BF-05A. No migration or database schema change is intended; the existing 20 active migrations remain the baseline. Do not reset, reseed, or modify operational accounts for testing. The primary database must no longer be assumed empty.

Revised versions of `NativeAuthenticationTest.php`, `ThreeRoleAuthorizationTest.php` and `UserManagementTest.php` were supplied for local application. Verify that these revisions are saved and inspect their diff before testing. Preserve username-based account creation, uniqueness checks and audit assertions. All SQL write tests must use their dedicated test databases and verify the connection and migration baseline before writing. Do not run destructive database commands.

From the project root in PowerShell, after confirming that the existing BF-03, BF-04 and BF-05 test databases are available and isolated, run the following suites separately (the tests themselves verify the database and endpoint before fixture writes):

```powershell
$env:NORA_BF03_SQL_TEST = '1'
php vendor/bin/phpunit tests/Feature/NativeAuthenticationTest.php
Remove-Item Env:NORA_BF03_SQL_TEST

$env:NORA_BF04_SQL_TEST = '1'
php vendor/bin/phpunit tests/Feature/ThreeRoleAuthorizationTest.php
Remove-Item Env:NORA_BF04_SQL_TEST

$env:NORA_BF05_SQL_TEST = '1'
php vendor/bin/phpunit tests/Feature/UserManagementTest.php
Remove-Item Env:NORA_BF05_SQL_TEST
```

Stop and investigate failures or skipped SQL tests before proceeding. Confirm that test configuration, sessions and cache are isolated from operational use. After these suites pass, rerun the complete BF-01 through BF-05A regression suite with all five SQL opt-ins and verify the primary schema and operational account preservation without exposing account secrets. Also run Pint, PHP lint, Vite build, Blade compilation and `git diff --check`. Test the dropdown with mouse and keyboard, small screens, all three roles, password change and logout.

Historical BF-05 result: 112 tests and 2,740 assertions passed before BF-05A. No new PHPUnit pass count is claimed until local results are recorded. Final Admin/Staff permission review remains required before deployment. BF-06 Customer Management remains the next planned stage after BF-05A verification.


### BF-05A Final Verification

- Authentication uses NIK and Password only.
- Username remains the verified audit identity.
- Profile dropdown provides Change Password and
  Logout actions.
- Native Authentication: 13 tests, 401 assertions.
- Three-Role Authorization: 6 tests, 374 assertions.
- User Management: 9 tests, 322 assertions.
- Full regression: 113 tests, 2789 assertions.
- Execution time: 15.214 seconds.
- Peak memory usage: 64 MB.
- No test failures or skipped tests reported.
- No schema or migration changes introduced.

Final Status: BF-05A PASSED.

## BF-06 — Customer Management

**Status:** COMPLETED  
**Completion Date:** 2026-12-07

### 1. Implementation Scope

- Customer Management Service.
- Customer Controller and server-side validation.
- Customer creation and update.
- Customer activation and deactivation.
- Server-side search, status filtering, and pagination.
- Three-role authorization integration.
- Automatic registration and update audit.
- Dashboard and Import Data integration.
- Historical Customer preservation.
- Modal validation recovery.
- Database-level duplicate protection.

### 2. Business Rules

- Super Admin and Admin can manage Customer records.
- Staff cannot access Customer Management endpoints.
- Customer names must be unique.
- Customer names must contain valid UTF-8 text with a maximum length of 150 bytes.
- Customer records cannot be permanently deleted through application endpoints.
- Only active Customers are available for new order imports.
- Active Customers and inactive Customers with Snapshot Version history remain available in Dashboard filters.
- CustomerId remains unchanged when the Customer name is updated.
- Customer deactivation does not remove historical order records.
- Registration audit fields remain unchanged during updates.
- Device audit fields remain NULL until verified device identity is available.

### 3. Implementation Files

**Backend**

- app/Models/Customer.php
- app/Support/Customers/CustomerManagement.php
- app/Http/Controllers/CustomerController.php
- app/Http/Controllers/ImportController.php
- app/Http/Controllers/DashboardController.php
- routes/web.php

**Frontend**

- resources/views/customers/index.blade.php
- resources/views/imports/index.blade.php
- resources/views/dashboard/index.blade.php
- resources/js/pages/customers.js
- resources/js/app.js
- resources/css/pages/customers.css

**Testing**

- tests/Feature/CustomerManagementTest.php

### 4. API and Web Routes

| Method | Endpoint | Route Name |
|---|---|---|
| GET | /customers | customers.index |
| POST | /customers | customers.store |
| PUT | /customers/{customer} | customers.update |
| PATCH | /customers/{customer}/status | customers.status |

All Customer Management routes require authentication, active account verification, current password session verification, audit context, and appropriate authorization.

### 5. Security and Data Integrity

- Server-side authorization.
- CSRF protection.
- SQL Server unique constraint enforcement.
- Laravel unique validation.
- SQL Server duplicate exception handling.
- Named validation error bags.
- Verified route-bound Customer identity.
- Transaction-based write operations.
- Literal SQL LIKE wildcard escaping.
- Protection against forged audit attributes.
- Duplicate form submission prevention.
- No hard-delete endpoint.
- Validation input recovery.

### 6. Isolated Testing Environment

| Parameter | Configuration |
|---|---|
| Database | Nora_ppc_BF06_Test |
| Database Engine | SQL Server 2022 |
| Instance | SQL2022 |
| TCP Port | 14333 |
| Compatibility Level | 160 |
| Collation | Latin1_General_100_CI_AS_SC_UTF8 |
| Recovery Model | SIMPLE |
| Physical Tables | 21 |
| Executed Migrations | 20 |
| Pending Migrations | 0 |
| Test Isolation | Explicit opt-in and transaction rollback |
| Environment Flag | NORA_BF06_SQL_TEST |

Database identity, connection configuration, TLS encryption, migration baseline, and model connections are verified before test writes.

### 7. BF-06 Automated Test Results

| Test Category | Tests | Result |
|---|---:|---|
| Customer Management | 7 | PASSED |
| Authorization and Validation | 10 | PASSED |
| Dashboard and Import Integration | 5 | PASSED |
| Historical Customer | 2 | PASSED |
| Controller Hardening | 3 | PASSED |
| Modal Validation Recovery | 3 | PASSED |
| Database Duplicate Protection | 2 | PASSED |
| Total | 32 | PASSED |

- Assertions: 2,537
- Failures: 0
- Errors: 0
- Execution Time: 3.211 seconds
- Memory Usage: 56 MB

### 8. Full Regression Test Results

Scope: BF-01 through BF-06, including BF-05A.

| Metric | Result |
|---|---:|
| Total Tests | 145 |
| Passed Tests | 145 |
| Total Assertions | 5,326 |
| Failures | 0 |
| Errors | 0 |
| Success Rate | 100% |
| Execution Time | 12.706 seconds |
| Memory Usage | 66 MB |

### 9. Final Database Verification

- Users, Customers, and SnapshotVersions contain zero records across all six isolated BF test databases after regression testing.
- Main database retains three Users and two development Customer records.
- Main database contains zero Snapshots and zero SnapshotVersions.
- Main database retains 20 executed migrations.
- All temporary BF testing environment flags have been removed.
- Laravel database connection restored to Nora_ppc.
- No additional application migrations or external dependencies introduced.

### 10. Known Limitations and Deferred Verification

- Admin and Staff authorization remains provisional until final permission review.
- Database duplicate protection and exception handling are verified, but actual simultaneous-request concurrency testing has not been performed.
- Automated modal recovery tests verify session data and server-rendered HTML, not JavaScript execution in a real browser.
- Create Customer modal recovery has been demonstrated through browser testing. Full Edit Customer browser recovery remains to be explicitly confirmed.
- Edit modal recovery falls back to a page-level error when the target Customer is not available on the current filtered or paginated page.
- Dashboard integration currently provides Customer filtering only.
- Actual Excel import processing, Car Model registration, variance calculation, and Excel export generation remain outside BF-06.
- Production deployment and performance have not yet been verified.
- Development Customer records must be reviewed before operational deployment.

### 11. Completion Statement

BF-06 Customer Management is completed within the implemented Backend Foundation scope. All 32 BF-06 automated tests and all 145 full regression tests passed. Isolated database rollback and main database preservation were verified.

**Next Phase: BF-07 — Automatic Car Model Management.**

---

# BF-07 — Automatic Car Model Management

## 1. Phase Information

- Phase: BF-07
- Module: Automatic Car Model Management
- Completion Date: 2026-12-08
- Status: COMPLETED
- Application: NORA-PPC
- Framework: Laravel 13.44.1
- PHP Version: 8.5.12
- Database: SQL Server 2022
- Database Instance: SQL2022
- Database Version: 16.0.4325.4
- Database Port: 14333

## 2. Objective

Implement automatic Car Model registration and customer-based
Car Model retrieval as the foundation for the future Order
Import Engine, Dashboard, and Excel Report Export modules.

Car Model management does not require a manual master data
management page.

Car Models are designed to be registered automatically during
successful final Excel import transactions.

## 3. Architecture Decisions

- Customer-Based Car Model Identification
- Automatic Car Model Registration
- Composite Unique Identification
- Database-Level Duplicate Prevention
- Customer-Based Transaction Locking
- Atomic Transaction Compatibility
- Original Data Preservation
- Verified Actor Authorization
- Centralized Audit Context
- Read-Only Car Model Endpoint
- Historical Customer Availability
- Shared Frontend Car Model Loader
- Cross-Page Export Integration
- Offline-First Local Assets

## 4. Business Rules

### 4.1 Car Model Registration

- Car Model registration is performed automatically by the service.
- Manual Car Model master management is not provided.
- Registration requires an active and authorized user.
- Registration requires an active Customer.
- Existing Car Models are reused instead of duplicated.
- Car Models belonging to different Customers remain independent.
- Existing Car Model names and registration audit values are preserved.
- Registration supports participation in an outer database transaction.
- Failed outer transactions roll back newly registered Car Models.

Actual Excel import integration remains pending until the
Order Import Engine phase.

### 4.2 Car Model Identification

Logical identity:

CustomerId + CarModelName

The database unique index enforces uniqueness within each
Customer scope.

Case-insensitive matching follows the SQL Server collation.

No fuzzy matching is performed.

### 4.3 Car Model Name Validation

- Input must be a string.
- Input must contain valid UTF-8.
- Empty names are rejected.
- Unicode separator characters at the outer edges are removed.
- Internal spaces are preserved.
- Original character casing is preserved.
- Leading zeros are preserved.
- Valid symbols are preserved.
- Control characters are rejected.
- Maximum normalized name length is 100 bytes.

### 4.4 Historical Customer Availability

| Customer Condition | Import | Dashboard | Export |
|--------------------|--------|-----------|--------|
| Active without history | Yes | Yes | Yes |
| Active with history | Yes | Yes | Yes |
| Inactive without history | No | No | No |
| Inactive with history | No | Yes | Yes |

Historical availability requires at least one related Snapshot
with a SnapshotVersion.

A Snapshot without a SnapshotVersion does not make an inactive
Customer available.

Customer deactivation does not delete existing Car Models
or historical records.

### 4.5 Role Authorization

Current authorized roles:

- SuperAdmin
- Admin
- Staff

Automatic registration requires the ImportOrders permission.

Car Model retrieval requires the ViewDashboard permission.

Inactive users are rejected.

Persisted actor identity and active status are verified before
registration.

Final role permissions remain subject to deployment review.

## 5. Database Implementation

Existing database table:

dbo.CarModels

Columns:

- Id
- CustomerId
- CarModelName
- RegisterDate
- RegisterUser
- RegisterPc
- UpdateDate
- UpdateUser
- UpdatePc

Constraints:

- Primary Key: Id
- Foreign Key: CustomerId references dbo.Customers
- Unique Key: CustomerId + CarModelName

Unique index:

UX_CarModels_CustomerId_CarModelName

No additional database table was required.

No additional migration was required.

Existing database baseline was preserved.

## 6. Backend Implementation

### 6.1 Car Model Name Normalization

File:

app/Support/CarModels/CarModelName.php

Responsibilities:

- Validate input type.
- Validate UTF-8 encoding.
- Reject control characters.
- Normalize outer Unicode separators.
- Enforce maximum byte length.
- Preserve source naming characteristics.

### 6.2 Automatic Registration Service

File:

app/Support/CarModels/CarModelRegistration.php

Responsibilities:

- Validate registration input.
- Normalize all names before writing.
- Verify persisted actor identity.
- Verify active actor status.
- Enforce ImportOrders permission.
- Verify active Customer.
- Lock Customer within the transaction.
- Resolve existing Car Models.
- Register new Car Models when necessary.
- Preserve input order.
- Preserve existing registration audit information.
- Restore the previous audit context.
- Participate in outer database transactions.

### 6.3 Car Model Endpoint

Controller:

CarModelController

Route:

GET /car-models

Route name:

car-models.index

Optional parameter:

customer_id

Response structure:

- data
  - id
  - customer_id
  - customer_name
  - name

The endpoint supports:

- All available Customers.
- Customer-specific filtering.
- Active Customer availability.
- Historical inactive Customer availability.
- Empty result handling.
- Deterministic model ordering.
- Invalid parameter rejection.
- Read-only data retrieval.

## 7. Frontend Integration

Implemented components:

- Dashboard Customer filter.
- Dashboard Model Type filter.
- Dashboard Export modal.
- Import page Export modal.
- Shared Car Model loading component.

Shared JavaScript component:

resources/js/components/car-model-loader.js

Implemented loading behavior:

- Customer-based model retrieval.
- Loading state.
- Ready state.
- Empty state.
- Warning state.
- Error state.
- Request cancellation.
- Stale response protection.
- Request timeout.
- Selected model validation.
- Safe option rendering.

The Import page maintains independent Customer collections:

- customers
- exportCustomers

The Import form only provides active Customers.

The Export modal provides active Customers and inactive
Customers with historical data.

Actual Excel export remains disabled until the reporting
backend is implemented.

## 8. Automated Testing

Test file:

tests/Feature/CarModelManagementTest.php

Isolated database:

Nora_ppc_BF07_Test

Environment flag:

NORA_BF07_SQL_TEST

Test coverage:

| Testing Category | Status |
|------------------|--------|
| Database Safety | PASSED |
| Car Model Name Validation | PASSED |
| Automatic Registration | PASSED |
| Duplicate Prevention | PASSED |
| Customer Isolation | PASSED |
| Audit and Transaction Integrity | PASSED |
| Role Authorization | PASSED |
| Endpoint Integration | PASSED |
| Historical Customer Integration | PASSED |
| Cross-Page Export Integration | PASSED |

Final isolated testing result:

- PHPUnit Version: 12.5.45
- Total Tests: 79
- Total Assertions: 6774
- Passed Tests: 79
- Failures: 0
- Errors: 0
- Execution Time: 3.900 seconds
- Memory Usage: 54 MB

## 9. Isolated Database Verification

Database: Nora_ppc_BF07_Test

| Component | Result |
|-----------|--------|
| Physical Tables | 21 |
| Migration Records | 20 |
| Primary Keys | 21 |
| Foreign Keys | 28 |
| Check Constraints | 30 |
| Indexes | 61 |
| Non-Migration Tables | 20 |
| Empty Non-Migration Tables | 20 |
| Remaining Test Records | 0 |

Transaction rollback and database cleanliness verification:
PASSED.

SQL Server identity counters may increase after rolled-back
transactions. Identity reseeding is not required.

## 10. Regression Compatibility

Updated file:

tests/Feature/CustomerManagementTest.php

Updated test:

test_inactive_customer_with_history_remains_available_on_dashboard

Reason:

The Import page now contains independent Customer selections
for the Import form and Export modal.

The regression test was adjusted to validate each Customer
collection independently while preserving historical record
integrity assertions.

## 11. Full Regression Testing

Testing scope:

BF-01 through BF-07, including BF-05A.

Execution command:

php vendor/bin/phpunit tests/Feature

Final result:

- Total Tests: 224
- Total Assertions: 12110
- Passed Tests: 224
- Failures: 0
- Errors: 0
- Skipped Tests: 0
- Execution Time: 28.060 seconds
- Memory Usage: 66 MB
- PHPUnit Exit Code: 0

All seven SQL test environment flags were removed after
execution.

Full regression testing: PASSED.

## 12. Main Database Verification

Database:

Nora_ppc

| Component | Result |
|-----------|--------|
| Physical Tables | 21 |
| Migration Records | 20 |
| Primary Keys | 21 |
| Foreign Keys | 28 |
| Check Constraints | 30 |
| Indexes | 61 |
| Empty Tables | 18 |
| Non-Empty Tables | 3 |
| Total Records | 25 |
| Users | 3 |
| Customers | 2 |
| CarModels | 0 |
| Snapshots | 0 |
| SnapshotVersions | 0 |
| ImportBatches | 0 |

Non-empty tables:

- dbo.Users: 3 records
- dbo.Customers: 2 records
- dbo.migrations: 20 records

User distribution:

- SuperAdmin: 1 active
- Admin: 1 active
- Staff: 1 active

Customer distribution:

- Active: 2
- Inactive: 0

Main database structure and record counts match the expected
baseline.

No unexpected persisted test records were identified.

Main database verification: PASSED.

Verification covers object counts and record counts, not
record-by-record or schema-definition equivalence.

## 13. Known Limitations and Deferred Tasks

### 13.1 PHPUnit Configuration

The phpunit.xml configuration references a missing tests/Unit
directory.

Full Feature regression testing succeeds by explicitly
targeting tests/Feature.

Configuration cleanup remains pending.

### 13.2 Concurrent Registration

Sequential duplicate prevention and database uniqueness
protection have passed.

Simultaneous multi-process registration testing remains pending.

### 13.3 Frontend Runtime Verification

Manual empty-state frontend testing passed.

Non-empty browser integration, request race conditions,
timeout behavior, and error recovery require additional
runtime verification.

### 13.4 Import Engine Integration

Registration service compatibility with outer transaction
rollback has passed.

Actual Excel import integration is not implemented yet.

Car Model registration must be included in the final
successful import transaction.

Duplicate worksheet handling belongs to the Import Engine.

### 13.5 Export Integration

Customer and Car Model selection sources are integrated.

Actual Excel report generation is not implemented yet.

Stale product selections must be cleared or invalidated
when the Export Customer or Model Type context changes.

Export submission must remain disabled until this behavior
and the reporting backend are verified.

### 13.6 Performance Verification

PHPUnit execution time is recorded for regression reference.

Production workload performance and concurrent import
performance have not been benchmarked in this phase.

## 14. Phase Completion Summary

- Automatic Car Model registration foundation: COMPLETED
- Customer-based model isolation: COMPLETED
- Duplicate prevention: COMPLETED
- Audit integration: COMPLETED
- Transaction compatibility: COMPLETED
- Authorization integration: COMPLETED
- Car Model endpoint: COMPLETED
- Historical Customer availability: COMPLETED
- Frontend selection integration: COMPLETED
- Isolated automated testing: PASSED
- Full regression testing: PASSED
- Main database verification: PASSED

BF-07 Status: COMPLETED

Backend automated testing baseline:

224 tests and 12110 assertions.

Next Phase:

BF-08 — Master CV Management Foundation

---

## BF-08.3 — CV Versioning

The forward migration adds two business tables and targets 23 tables including Laravel's queue and migration tables. Master CV code, mapping Product No, and snapshot Product No use Latin1_General_100_BIN2_UTF8. The shared PHP validator trims Unicode separators at both ends, rejects malformed UTF-8 and Unicode Cc controls, and enforces the 50/100 byte limits. SQL CHECK constraints reject stored values with boundary separators or controls. Workbook identifiers must be plain text until the Import Engine validates authoritative source formats. Case, leading zeros, interior characters, and Unicode representation are preserved.

CV versions are globally sequential and immutable. Writers acquire the transaction-owned exclusive NoraPpc.CvVersions application lock before reading the head version. The version trigger validates the predecessor and acquires a dbo-scoped transaction marker for the new version. The mapping trigger requires that marker and permits only opening a mapping at the publishing version or closing an earlier open mapping at that version. The filtered unique index protects the single open range for each Product No. These transitions prevent overlapping historical intervals. Lookups compare VersionNumber and treat the upper bound as exclusive. A database principal with DDL or dbo access can bypass ordinary DML protections. Keep such privileges out of application runtime accounts at cutover.

An order commit that selects the latest global version must acquire the shared lock before selecting it and hold that lock through commit. Where both CV and snapshot locks are needed, acquire the CV lock first. Revisions retain the source binding by default. Historical imports require version confirmation. The nullable snapshot reference supports periods without CV. A rebinding inserts audited history with the expected previous binding. Its trigger adjusts the effective snapshot binding in the same statement and rejects stale changes. Plain updates cannot change the binding independently. History and CV codes cannot be hard-deleted through normal DML.

Super Admin and Admin manage the Master CV, including CORRECTION and DEACTIVATION with a required reason. Staff has read access. Rebinding has a separate Super Admin permission. CV write routes remain deferred. Counter reconciliation, Excel duplicate handling, no-op import detection, latest-version pinning during order commit, and service-level RBAC require integration coverage when those workflows exist.

Export will retain CARNAME | Prod No | CV | FAMILY | S/R ISSUE | SR No. | Item | ETD columns. One product block may span several snapshot weeks. Merge CV within each Qty/Cum pair using its pinned snapshot binding. CV does not feed quantities or variance. The export engine will pin source references and apply missing-CV confirmation. Multi-Customer export persistence and the choice of historical CV filter semantics remain deferred.

The migration owns two SQL validation functions. It recreates their definitions on a disposable fresh replay because Laravel's table wipe leaves SQL Server functions in place.

Use only Nora_ppc_BF08_Test for BF-08.3 SQL verification. Enable NORA_BF08_SQL_TEST=1 once the dedicated connection and schema have been validated. The test guard checks the effective Laravel, Schema Builder, Query Builder, and model connections and confirms trusted TLS on the SQL2022 endpoint. The down migration refuses to discard CV version history. Before a separate approved main cutover, verify and restore a fresh COPY_ONLY checksum backup into an unused database, repeat the catalog and data preflight, and rehearse the upgrade with the deployment principal. If legacy mappings now exist, stop and approve a provenance-preserving conversion. Roll back only before versioning history exists. Use a forward fix after publication.
## BF-08.4.2 — Main database cutover

Completed on 2026-12-08. The single BF-08.3 forward migration was applied to Nora_ppc on SQL2022 TCP 14333 under the deployment principal. The resulting catalog has 23 tables, 310 columns, 34 foreign keys, 66 indexes, 38 CHECK constraints, five triggers, and 21 migration records. DBCC CHECKDB and DBCC CHECKCONSTRAINTS reported zero issues. The three Users and two Customers, including credential hashes and audit fields, matched the restored baseline after browser smoke testing. CV versions, mappings, and binding history remain empty.

The BF-08.4 COPY_ONLY backup Nora_ppc_BF084_18933de21f2721d3.bak was reverified with CHECKSUM before cutover. The existing backup was retained. The first launcher stopped before any database changes because its input was truncated. The approved retry used a syntax-checked file and completed.

The live port 8000 PHP listener runs as the local non-admin Windows account NoraPpcRuntime from the release directory NoraPpc-Runtime-BF0842 under the deployment operator's LocalAppData. Code is read-only to runtime and storage is writable. SQL Verified TLS uses TrustServerCertificate=no and the approved public SQL2022 certificate in LocalMachine Root. The database role grants per-object access for current workflows and denies DDL through absence of grants. Master CV write permissions remain deferred. Windows service startup is not configured. Deploy future source revisions into a new approved release and run the listener under the same restricted identity.

Live browser smoke testing covered login, logout, Dashboard, Import Order, Master Customer, Master CV, Kelola Pengguna, and Car Model. A separate read-only Laravel HTTP-kernel check rendered Kelola Pengguna with a process-local in-memory session. The live Gate matrix and guest redirects passed, and the application logged zero error-level entries during the cutover smoke test.

## BF-08.5 to BF-08.7 — Master CV service and workbook preview

`CvWorkbookReader` reads XLSX and XLS using an explicit worksheet, header row, Product No column, and CV column. It validates the selected headers and keeps identifiers as text. Validation findings report the worksheet, row, and column. Completely empty rows are skipped. Conflicting duplicates block publication.

`MasterCvManagement` uses the same preview and commit flow for workbook imports and manual creation, update, correction, deactivation, and reactivation. Keep the validated change set and its confirmation together on the server when wiring an upload workflow. The service recomputes the effect under the CV transaction lock and returns a new preview if the confirmed plan changed. Publication writes only changed ranges, registers missing CV codes, and retains mappings omitted from the workbook. New-mapping totals include reactivations. Historical queries use the global version number and an exclusive upper bound.

BF-09 must define the Activity Log action names and payload before integrating CV publication and snapshot rebinding. Use the existing audited version or binding history ID as the reference. Capture the verified actor, operation, change reason, counts, and file provenance where applicable. Write the event in the same transaction and retain detailed mapping history in its existing tables. CV write routes and main runtime write permissions remain deferred.

## BF-08.8 to BF-08.10 — Master CV workflow

The Blade list, version history, and product history use the CV tables when `MASTER_CV_READ_ENABLED=true`. Manual changes, upload, layout selection, draft, and commit additionally require `MASTER_CV_WRITE_ENABLED=true` and their existing management or import permission. Both flags default to false. Leave them disabled on Nora_ppc until activation is approved. Rebinding remains outside the HTTP workflow.

The workbook probe samples the first 30 rows and 64 columns to suggest a unique layout. Operators can supply exact coordinates when no unique match exists. The selected data is parsed once and the private draft retains the parsed batch for confirmation. Drafts are owner-scoped, valid for 30 minutes, synchronized on the local filesystem, and pruned on later uploads. The commit receipt is reusable by the owner within that lifetime without publishing twice. The UI displays up to 50 preview rows and 50 entries of each issue type. The configured upload ceiling is 8 MiB subject to PHP limits, with 24 MiB of expanded XLSX entries and 25,000 data rows below the selected header.

The minimum additional grants for the active CV workflow are SELECT and INSERT on MasterCvs, CvVersions, and CvMappings, plus UPDATE on only CvMappings.ToVersionId, UpdateDate, UpdateUser, and UpdatePc. Read-only activation needs SELECT on those three tables. Existing Users access remains required. Runtime requires local write access to private staging and receives no CV DELETE, DDL, MasterCvs UPDATE, or snapshot binding write grant for this workflow. ActivityLogs remains a BF-09 integration.

CV coverage per Customer, missing CV, and change impact require imported order snapshots. The Master CV page reports their deferred state until the Import Order Engine supplies those inputs.

## BF-08.11 to BF-08.13 - Final Testing and Activation

Date: 2026-12-08

- Full regression: PASS.
- Tests: 285.
- Assertions: 12443.
- Execution time: 35.531 seconds.
- Peak test memory: 132 MB.
- PHPUnit exit code: 0.
- Temporary PHPUnit memory limit: 256 MB.
- Database record counts matched the expected baseline.
- DBCC integrity checks reported no visible errors.
- Minimum Master CV SQL permissions granted.
- Master CV read and write features enabled.
- Runtime release: NoraPpc-Runtime-BF0813.
- Master CV and Version History accessible.
- Previous release BF0842 retained for rollback.
- HTTP performance testing for 20,000 mappings deferred.
- Final live Admin and Staff authorization verification pending confirmation.
- Activity Logging integration deferred to BF-09.

## BF-08.14 dan BF-08.15 — Konversi identifier dan validasi Master CV

Reader sebelumnya mewajibkan sel Text dan memakai mode data-only yang membuang format angka. Karena itu, Product No bertipe Number ditolak dan pola zero-padding serta format tanggal tidak bisa dibedakan.

Product No dan CV kini menerima Text dan bilangan bulat yang aman di XLS serta XLSX. Sel Number memakai format General atau pola nol seperti `00000`, dengan nilai absolut maksimum 999.999.999.999.999. Konversi menghasilkan string desimal tanpa notasi ilmiah. Sel Text mempertahankan nol di depan, kapitalisasi, Unicode, dan spasi internal. Normalisasi bersama tetap membuang pemisah Unicode di tepi, menolak karakter kontrol, dan membatasi Product No hingga 100 byte serta CV hingga 50 byte.

Rumus, tanggal atau waktu, pecahan, boolean, sel error, format angka ambigu, dan angka yang berisiko kehilangan presisi ditolak. Reader XLSX juga memeriksa tanggal ISO dan angka mentah yang dapat dibulatkan menjadi bilangan bulat saat dibaca. Nol di depan atau digit yang sudah hilang dari file sumber tidak bisa dipulihkan. Tanggal serial yang sudah disimpan sebagai Number General tanpa metadata tanggal tidak bisa dibedakan dari identifier numerik.

Pesan validasi Master CV menggunakan Bahasa Indonesia dan menjelaskan cara memperbaiki temuan. Kode masalah serta lokasi worksheet, baris, dan kolom tetap tersedia. Product No dan CV hasil konversi mengikuti aturan duplikat yang sama dengan Text. Duplikat dengan CV sama menghasilkan WARNING yang perlu dikonfirmasi. CV yang berbeda untuk Product No yang sama menghasilkan ERROR dan memblokir penyimpanan. Alur pratinjau, konfirmasi, CV Versioning, dan transaksi atomik menggunakan mekanisme yang sudah ada.

File yang diperbarui meliputi `app/Support/Cv/{CvIdentifier,CvWorkbookReader,CvXlsxReader,CvWorkbookLayout,CvChangeSet,MasterCvManagement}.php`, `app/Http/Controllers/MasterCvController.php`, `resources/views/master-cv/draft.blade.php`, dan tes `CvWorkbookReaderTest`, `CvVersioningTest`, serta `MasterCvWorkflowTest`.

**Hasil 2026-12-08 — PASS.** PHPUnit menjalankan empat suite terkait (reader, versioning, management, dan workflow) dengan 53 tes dan 561 assertion dalam 34,820 detik. Tes integrasi memakai `Nora_ppc_BF08_Test` melalui TLS terverifikasi. Percobaan awal dari sandbox gagal di koneksi ODBC. Percobaan ulang dengan akses lokal berhasil dengan guard database uji yang sama. Pint juga lulus.

Pekerjaan dilakukan di direktori development. Runtime aktif `NoraPpc-Runtime-BF0813` dan skema database tetap seperti saat aktivasi BF-08.13. BF-08.16 menunggu review.

## BF-08.14A — Hasil formula Excel pada Master CV

Product No dan CV dapat memakai hasil formula terakhir yang tersimpan dalam XLS dan XLSX. Reader membaca nilai dan tipe cache dari workbook lokal, tanpa menjalankan formula atau membuka referensi eksternal. Hanya identifier yang telah dikonversi dan dinormalisasi yang masuk ke pratinjau serta publikasi. Teks mempertahankan nol di depan, Unicode, kapitalisasi, dan spasi internal. Cache numerik mengikuti aturan bilangan bulat aman dan zero-padding BF-08.14.

Cache kosong, belum tersimpan, error, atau ambigu menghasilkan ERROR berbahasa Indonesia dengan panduan perbaikan. Pratinjau memberi satu WARNING jika menggunakan hasil formula tersimpan karena nilainya mungkin belum diperbarui. Operator mengonfirmasi peringatan melalui alur yang sudah ada. Pencegahan duplikat, versioning, dan transaksi publikasi tetap menggunakan mekanisme yang sama.

Kesegaran cache bergantung pada file sumber. Untuk XLS, jika aplikasi pembuat file menulis angka 0 sebagai cache numerik biasa, angka tersebut tidak bisa dibedakan dari hasil formula 0 yang sah.

Perubahan mencakup `CvIdentifier.php`, `CvWorkbookReader.php`, `CvXlsReader.php`, `CvXlsxReader.php`, `CvWorkbookReaderTest.php`, `CvVersioningTest.php`, dan `MasterCvWorkflowTest.php`. Fixture XLS dan XLSX menyimpan cache yang disengaja berbeda dari hasil perhitungan rumus untuk membuktikan bahwa reader menggunakan nilai tersimpan.

**Hasil 2026-12-08 — PASS.** Pengujian terarah reader, versioning, management, dan workflow lulus dengan 55 tes dan 620 assertion dalam 26,582 detik. Tes integrasi memakai `Nora_ppc_BF08_Test` melalui TLS terverifikasi. Setelah penyesuaian urutan peringatan, 10 tes reader dan 1 tes konfirmasi workflow kembali lulus dengan total 178 assertion. Pint lulus. Perubahan hanya di development.

## BF-08.16 dan BF-08.17 — Koreksi Product No dan antarmuka Master CV

Koreksi Product No mewajibkan alasan, CV, dan nomor pengganti. Pratinjau menampilkan Product No lama dan baru. Publikasi memeriksa ulang ID mapping sumber serta konflik mapping aktif di bawah lock versi, lalu menutup mapping lama dan membuka mapping pengganti dalam satu versi CORRECTION dan satu transaksi. Versi mencatat satu mapping baru dan satu mapping ditutup. Riwayat versi lama dan Product No pada snapshot Order tetap dapat ditelusuri melalui data aslinya.

Daftar Master CV menampilkan ringkasan, pencarian, filter, paginasi, dan menu aksi di luar area potong tabel. Modal menyesuaikan isian dengan jenis tindakan. Import Excel menampilkan nama dan ukuran file serta indikator pembacaan. Pratinjau memisahkan peringatan dan kesalahan, menunjukkan batas tampilan, dan mewajibkan konfirmasi sebelum publikasi. Monitoring CV disembunyikan selama integrasi Import Order tertunda.

Riwayat versi membedakan Tambah Manual, Ubah CV, dan Aktifkan Kembali berdasarkan counter dan riwayat mapping. Detail versi menampilkan metadata dan transisi yang bisa ditelusuri dari rentang mapping. Untuk produk tidak berubah, database menyimpan jumlah saja. Detail tidak mengarang daftar produk yang tidak berubah.

Perubahan mencakup `CvOperation`, `CvChangeSet`, `MasterCvManagement`, `MasterCvController`, `CvVersion`, rute Master CV, halaman Blade Master CV, `master-cv.css`, `master-cv.js`, serta tes `MasterCvManagementTest` dan `MasterCvWorkflowTest`. Tidak ada migration atau dependensi baru.

**Hasil 2026-12-08 — PASS.** PHPUnit lulus dengan 56 tes dan 675 assertion dalam 22,670 detik pada `Nora_ppc_BF08_Test` melalui TLS terverifikasi. Pint dan build Vite lulus. Chrome headless memverifikasi modal, dropdown pada viewport 390 px, filter, koreksi Product No, import dengan hasil formula tersimpan, ganti file, konfirmasi peringatan, detail versi, dan riwayat produk.

Preview development tersedia di `http://127.0.0.1:8001/master-cv` dan menggunakan database `Nora_ppc_BF0817_Preview` untuk akun dan data demo. Aplikasi port 8000 tetap memakai release aktif BF0813. BF-08.18 menunggu review.

## BF-08.16A — Pratinjau Import Excel dalam modal

Unggah dan Tinjau mengirim file melalui Fetch dan menampilkan status pembacaan. Setelah validasi, modal unggah ditutup dan modal lebar menampilkan pilihan worksheet, baris judul, dan kolom jika struktur ambigu, atau langsung menampilkan Tinjau Data Import. Konten modal dapat digulir dengan tombol tetap terlihat. Pratinjau menampilkan maksimal 50 baris serta 50 temuan per jenis dan menyembunyikan nomor versi.

Perubahan valid dapat disimpan dari modal yang sama. Peringatan, termasuk hasil formula tersimpan, harus dikonfirmasi sebelum simpan. Konflik dan kesalahan mencegah simpan dan menawarkan Ganti File. Impor tanpa perubahan hanya menampilkan Tutup. Setelah commit, modal ditutup, hasil ditampilkan, dan ringkasan serta daftar diperbarui melalui Fetch dengan filter dan halaman saat ini. Halaman tinjauan terpisah hanya digunakan untuk perubahan manual.

Controller mempertahankan endpoint staging, pemilihan struktur, pratinjau dan commit. Respons JSON mengirim bagian Blade terbatas, dengan HTTP 409 dan pratinjau terbaru jika konfirmasi sudah tidak berlaku. Staging tetap memverifikasi pemilik dan masa berlaku. Commit menggunakan data staging tanpa membuka ulang Excel. CSRF, authorization, idempotensi, CV Versioning, dan transaksi atomik tetap berlaku.

Perubahan mencakup `MasterCvController`, Blade daftar, modal dan tinjauan Master CV, `master-cv.js`, `master-cv.css`, dan `MasterCvWorkflowTest`. **Hasil 2026-12-08 — PASS.** Empat suite Master CV lulus dengan 56 tes dan 727 assertion dalam 41,912 detik pada `Nora_ppc_BF08_Test` melalui TLS terverifikasi. Pint dan build Vite lulus. Chrome menguji satu modal terbuka, layout ambigu, loading, pencegahan submit ganda, konfirmasi formula, penolakan POST tanpa token dari klien non-browser, konflik, tanpa perubahan, ganti file, penyegaran tabel tanpa navigasi, dan scroll dengan footer tetap terlihat pada viewport 390 px.

Preview yang diperbarui tersedia di `http://127.0.0.1:8001/master-cv` dengan database demo `Nora_ppc_BF0817_Preview`. Tidak ada perubahan skema, dependensi, atau deployment ke port 8000.

### Final review BF-08.16A

Ringkasan Produk Aktif, Kode CV Terdaftar, dan Versi Terbaru dihapus beserta tiga kueri agregasinya. Tampilan Riwayat Product No., Riwayat Versi, dan Detail Versi beserta route, controller, kueri, dan aturan CSS khususnya dihapus. File yang dihapus adalah `history.blade.php`, `versions.blade.php`, dan `version-details.blade.php` di `resources/views/master-cv`.

Mapping aktif menyediakan Edit Data dan Nonaktifkan di menu titik tiga. Mapping nonaktif menyediakan Aktifkan Kembali. Staff tetap hanya dapat membaca daftar. Ikon pensil, form Alasan, form Product No pengganti yang terpisah, dan validasi input terkait dihapus. Edit Data mengubah Product No. dan CV dalam satu form. Perubahan nomor menutup mapping lama dan membuka mapping baru secara atomik. Edit dan penonaktifan memverifikasi ulang ID mapping aktif. Pratinjau Excel tetap berupa modal.

Versioning, relasi historis, lookup versi, dan audit internal dipertahankan untuk integritas data dan snapshot. Skema mewajibkan `ChangeReason` untuk CORRECTION dan DEACTIVATION, sehingga server mengisi keterangan tindakan standar untuk perubahan melalui UI. Alasan historis tetap tersimpan. Endpoint staging, konfirmasi, dan commit tetap dipakai oleh alur manual dan impor.

**Hasil final review — PASS.** Empat suite Master CV lulus dengan 56 tes dan 735 assertion pada `Nora_ppc_BF08_Test`. Chrome memverifikasi ketujuh poin pada port 8001, termasuk tiga URL riwayat yang mengembalikan HTTP 404, edit kedua identifier, penonaktifan, aktivasi ulang, dan pratinjau import dalam modal. Pint dan build Vite lulus. Port 8000 tetap memakai runtime aktif.

## BF-08.16B — Status mapping, penghapusan logis, dan alur modal

Daftar hanya menampilkan mapping terbuka dan mapping terkini yang secara eksplisit ditutup oleh versi DEACTIVATION. Koreksi Product No menutup rentang lama pada versi CORRECTION sehingga nomor lama hilang dari semua filter. Hapus Data tersedia untuk mapping aktif dan nonaktif. Penghapusan aktif menutup rentang dan mencatat event pada versi yang sama, sedangkan penghapusan nonaktif hanya menambahkan event pada versi baru. Data historis dan binding snapshot tetap memakai rentang asli. Impor ulang identifier yang pernah dikoreksi atau dihapus membuka rentang aktif baru. Aktivasi ulang langsung hanya tersedia untuk mapping yang terakhir dinonaktifkan dan masih tercantum pada daftar.

Migration `2026_12_08_133253_add_cv_mapping_deletions` menambah satu tabel append-only dengan FK ke mapping dan versi serta kolom audit pendaftaran. Event terstruktur membedakan penghapusan dari CORRECTION dan DEACTIVATION tanpa memeriksa teks `ChangeReason`. Trigger memverifikasi transaksi publikasi, versi terkini, dan mapping yang memenuhi syarat. Rollback migration ditolak jika sudah ada event penghapusan. Migration diterapkan hanya pada `Nora_ppc_BF08_Test` dan `Nora_ppc_BF0817_Preview`. Rilis mendatang memerlukan migration dan grant SELECT/INSERT pada tabel baru sebelum fitur diaktifkan di runtime utama.

Seluruh aksi memakai satu alur Fetch dan modal konfirmasi di halaman Master CV. Edit menampilkan nilai sebelum dan sesudah. Nonaktifkan dan Hapus Data menampilkan Product No. yang terdampak. Setelah commit, daftar diambil ulang dengan pencarian, status, dan halaman yang sama. Blade halaman `master-cv/draft.blade.php`, redirect publikasi, flash untuk membuka ulang draft, serta handler dan CSS form navigasi lama dihapus. Endpoint draft kini mengirim data modal melalui JSON serta tetap memeriksa pemilik, kedaluwarsa, token konfirmasi, dan perubahan yang terjadi setelah pratinjau.

Perubahan mencakup enum operasi CV, model dan query mapping, change set, layanan publikasi, controller, migration, Blade/CSS/JS Master CV, serta tes workflow, management, dan versioning.

**Hasil 2026-12-08 — PASS.** Empat suite Master CV lulus dengan 57 tes dan 847 assertion dalam 19,012 detik pada SQL Server uji terisolasi melalui TLS. Cakupan meliputi filter, penutupan akibat koreksi, snapshot lama, soft delete aktif dan nonaktif, audit, rollback setelah kegagalan pencatatan event, idempotensi, konfirmasi ulang, dan impor ulang. Pint dan build Vite lulus. Chrome memverifikasi seluruh alur pada [preview port 8001](http://127.0.0.1:8001/master-cv), termasuk batal hapus dan simpan impor dengan peringatan formula, tanpa navigasi ke halaman draft. Port 8000 tetap memakai runtime aktif.

## BF-08.16C — Ringkasan pratinjau Import Excel

Modal Tinjau Data Import menampilkan nama file, ringkasan dan hasil validasi, serta detail peringatan dan kesalahan hingga 50 temuan per jenis. Tabel per produk dan file `resources/views/master-cv/preview-details.blade.php` dihapus bersama CSS status baris dan caption. Modal dibatasi hingga 620 px di desktop dan menyesuaikan lebar layar. Tampilan Sebelum dan Sesudah tetap tersedia pada konfirmasi Edit Data.

Ringkasan draft impor dan respons modal tidak membawa baris pratinjau per produk. Data Excel yang sudah divalidasi tetap tersimpan di input staging. Layanan menghitung ringkasan dan mempertahankan ID mapping dalam token konfirmasi, lalu membentuk perubahan yang perlu ditulis saat commit. Kueri pencocokan CV tetap dipakai untuk menghitung perubahan dan menguji token. Lookup mapping nonaktif untuk tindakan manual hanya mengambil ID karena relasi CV dan versi tidak dibutuhkan untuk pemeriksaan tersebut. Konfirmasi Edit Data menyimpan satu CV sebelumnya untuk tampilan Sebelum dan Sesudah.

**Hasil 2026-12-08 — PASS.** Empat suite Master CV lulus dengan 57 tes dan 862 assertion dalam 20,340 detik pada `Nora_ppc_BF08_Test`. Tes HTTP memverifikasi ringkasan tanpa tabel dan publikasi seluruh 2.000 baris staging. Pint dan build Vite lulus. Chrome memverifikasi data baru, CV berubah, tanpa perubahan, peringatan formula, kesalahan, modal pada layar 390 px, serta konfirmasi Edit Data. Preview [port 8001](http://127.0.0.1:8001/master-cv) sudah diperbarui. Skema database dan runtime port 8000 tidak diubah.

## BF-08.16D — Paginasi Master CV

Laravel menghitung total sesuai pencarian dan filter status, lalu mengambil maksimal 10 mapping untuk halaman yang ditampilkan. View paginasi Master CV memakai jendela nomor halaman bawaan Laravel dan gaya tombol Master Customer serta Kelola Pengguna. Ringkasan menampilkan rentang dan total data. Tautan halaman mempertahankan pencarian dan status. Pengajuan filter atau pencarian dari form mulai dari halaman pertama.

Penyegaran daftar setelah publikasi memakai URL saat ini. Jika halaman tidak lagi tersedia setelah penghapusan, server mengembalikan halaman terakhir yang tersedia dengan filter yang sama. Fetch memperbarui URL tanpa navigasi. URL lama yang dimuat langsung dialihkan ke halaman yang tersedia.

**Hasil 2026-12-08 — PASS.** Sembilan tes workflow dan 463 assertion lulus pada `Nora_ppc_BF08_Test`. Pint dan build Vite lulus. Chrome memverifikasi nomor halaman, Sebelumnya/Berikutnya, pencarian, filter, serta penyegaran setelah impor, edit, hapus, dan tambah pada data demo terisolasi. Preview [port 8001](http://127.0.0.1:8001/master-cv) sudah diperbarui. Tidak ada perubahan skema atau deployment ke port 8000.

## BF-08.18–BF-08.20 — Finalisasi Master CV

**Status 2026-12-09: READY FOR DEPLOYMENT untuk kandidat rilis. Cutover produksi masih HOLD.** Preflight read-only menunjukkan port 8000 masih berjalan dari checkout development sebagai `LENOVO`. Direktori `NoraPpc-Runtime-BF0813` tersedia di disk, tetapi pemeriksaan kepemilikan skrip akan menolak cutover dari kondisi listener saat ini. Persetujuan eksplisit tetap diperlukan untuk migration, grant, dan perubahan listener produksi ke `NoraPpcRuntime`.

### Benchmark HTTP final

XLSX sintetis diuji melalui endpoint HTTP dengan login, CSRF, dan SQL Server terisolasi `Nora_ppc_BF0820_Http`. Listener memakai `memory_limit=128M`. Peak MiB menunjukkan alokasi PHP. Full berubah mengubah 10% isi workbook. Partial mengunggah dan mengubah 10% set aktif. Tanpa perubahan hanya menampilkan ringkasan dan tombol Tutup.

| Set | Skenario | Unggah + tinjau (ms / peak MiB / kueri) | Commit (ms / peak MiB / kueri) | Staging preview (byte) |
| ---: | --- | ---: | ---: | ---: |
| 2.000 | Full baru | 198,20 / 16 / 5 | 507,54 / 10 / 19 | 138.738 |
| 2.000 | Full berubah | 223,15 / 16 / 5 | 280,07 / 8 / 11 | 138.548 |
| 2.000 | Partial 200 | 56,60 / 14 / 4 | 72,25 / 6 / 10 | 13.942 |
| 2.000 | Tanpa perubahan | 146,37 / 12 / 5 | — | 138.140 |
| 20.000 | Full baru | 1.074,89 / 48 / 23 | 2.461,28 / 24 / 118 | 1.400.744 |
| 20.000 | Full berubah | 1.220,26 / 48 / 23 | 2.079,93 / 32 / 39 | 1.398.755 |
| 20.000 | Partial 2.000 | 228,58 / 34 / 5 | 2.004,50 / 16 / 21 | 134.748 |
| 20.000 | Tanpa perubahan | 1.141,38 / 48 / 23 | — | 1.394.746 |

Respons pratinjau berukuran 1.785–2.019 byte. Workbook sementara dilepas setelah parsing dan receipt commit tersisa 503–514 byte. Draft tanpa perubahan mengikuti masa berlaku 30 menit dan dipangkas pada unggahan selanjutnya. Daftar halaman kedua mengembalikan 10 mapping dengan empat kueri termasuk autentikasi dalam 77,37 ms. Pencocokan memakai batch 1.000 identifier. Publikasi membatasi batch sesuai batas parameter SQL Server. Daftar eager-load CV per halaman. Tidak ditemukan N+1 pada alur yang diukur. Hasil berlaku untuk workbook XLSX sintetis dua kolom hingga sekitar 317 KB.

### Keamanan, cleanup, dan regresi

Chrome memverifikasi Super Admin dan Admin dapat melakukan aksi tulis, Staff read-only dan menerima 403 pada POST langsung, draft pengguna lain mengembalikan 404, dan POST tanpa token dari klien tanpa metadata same-origin mengembalikan 419. Suite SQL dan HTTP mencakup expiry, konflik duplikat, stale preview, rollback, idempotensi, snapshot historis, koreksi Product No, soft delete, dan contention dua sesi SQL Server. Endpoint GET draft tetap tersedia untuk pemilik sebagai pembacaan ulang pratinjau atau receipt. Relasi historis dan lock publikasi tetap dipakai.

Cleanup final menghapus kueri versi terkini saat pratinjau yang hanya mengisi metadata yang sudah tidak digunakan. Commit tetap mengambil versi terkini di dalam lock eksklusif. PHPUnit menemukan seluruh file tes tanpa bergantung pada folder Unit yang belum ada. Flag Master CV ditetapkan eksplisit untuk tes dan diaktifkan oleh suite workflow sesuai kebutuhan. Assertion katalog diperbarui untuk 22 migration.

Regresi penuh pada `Nora_ppc_BF08_Test` lulus dengan **293 tes dan 12.827 assertion tanpa skip** dalam 40,661 detik. PHPUnit memakai limit **256 MiB** dengan peak alokasi **138 MiB**. Limit aplikasi tetap **128 MiB** dengan peak HTTP **48 MiB**. Pint, build Vite, dan sintaks PowerShell lulus.

### Deployment lokal

`Deploy-NoraPpc.ps1` menyediakan Stage, Smoke, Cutover, dan Rollback. Stage menyalin vendor dan build Vite lengkap ke release baru, memvalidasi aset serta menyalin `.env` runtime identik. Mode produksi meminta kredensial Windows interaktif di memori dan memeriksa identitas proses, Windows Authentication, TLS, dan izin SQL. Hanya storage yang writable bagi runtime. Cutover memerlukan persetujuan eksplisit, smoke di port berbeda, backup COPY_ONLY dengan CHECKSUM, dan verifikasi ulang PID sebelum pergantian. Rollback mengembalikan release dengan storage yang sama. Skrip tidak menjalankan migration atau grant.

Rehearsal Stage, Smoke, backup checksum, Cutover, dan Rollback lulus di port 8019/8020 dengan dua direktori release dan SQL terisolasi. Rehearsal memakai identitas operator dalam mode `-Isolated`. Peluncuran Windows aktual sebagai `NoraPpcRuntime` belum diverifikasi. Auto-review menolak percobaan grant persisten pada clone, sehingga izin baru belum dapat diuji dengan principal terbatas. Diperlukan persetujuan untuk grant pada clone dan akses interaktif ke akun runtime. Rincian migration, izin, dan recovery ada di DATABASE.md.

Fingerprint Users dan Customers cocok sebelum dan sesudah. Jumlah migration, Users, Customers, CvMappings, CvVersions, dan MasterCvs pada `Nora_ppc` tetap 21, 3, 2, 14, 9, dan 8. Tabel baru belum ada. Port 8000 tetap pada PID dan identitas yang sama. BF-09 belum dimulai.

### Final deployment gate

Windows menolak launcher lama dengan error 87 (The parameter is incorrect). Perintah PowerShell terenkode berisi 14.085 karakter, melampaui batas 1.024 karakter pada Windows CreateProcessWithLogonW. Launcher kini menggunakan runas /profile, prompt password native, dan satu file worker lokal sementara dengan perintah pendek. Worker menentukan direktori kerja secara eksplisit. File sementara dibersihkan setelah startup.

Restricted smoke lulus pada port 8019 dengan release rehearsal yang sudah ada. Skrip memverifikasi pemilik proses PHP sebagai LAPTOP-OFNANSTD\NoraPpcRuntime, koneksi clone SQL melalui Windows Authentication dan TLS, serta HTTP 200 untuk /up, /login, dan aset Vite lokal. Candidate produksi NoraPpc-Runtime-BF0820 berhasil dibuat dengan .env identik dengan BF0813.

Target lama port 8000 adalah proses PHP development PID 43084 milik LENOVO. Jalur cutover satu kali memvalidasi PID, identitas, executable, router dan bind yang disetujui. Skrip menguji fallback BF0813 sebelum menghentikan listener lama, mempertahankan storage runtime, dan menyiapkan rollback kode tanpa menulis ulang data historis.

Migration dan grant produksi selesai setelah restricted smoke lulus dan backup pra-migration terverifikasi. Diagnostik worker mengonfirmasi Set-Location PowerShell ditolak pada jalur BF0813 di profil LENOVO sebelum PHP atau logging lama dapat berjalan. Worker kini menjalankan perpindahan direktori dan PHP melalui CMD native, mempertahankan ACL yang ada, serta mencatat exception startup. BF0813 dan BF0820 lulus smoke HTTP pada port 8019 sebelum backup cutover dan pergantian listener. Port 8000 kini memakai BF0820, PID 34528, dengan pemilik LAPTOP-OFNANSTD\NoraPpcRuntime. GET /up, /login, CSS dan JavaScript lokal memberi HTTP 200. Master CV tanpa sesi memberi HTTP 302 ke /login. Sebanyak 21 artefak cakupan Master CV cocok dengan development.

Gate aplikasi pada tiga akun existing memberi izin lihat, kelola dan import kepada Super Admin dan Admin. Staff hanya mendapat izin lihat. Pemeriksaan Gate dilakukan dengan membaca akun existing. Tidak ada transaksi contoh pada database utama. Login HTTP publik dan pengalihan tamu diverifikasi di produksi. Pemeriksaan browser terautentikasi ketiga role menggunakan hasil rehearsal yang sudah lulus.

Audit setelah cutover menemukan probe SQL lama dapat memberi exit code 0 setelah exception dari Laravel. Launcher sekarang menangani key konfigurasi opsional dan representasi integer PDO, serta mewajibkan marker sukses SQL sebelum memulai PHP. Probe SQL ketat serta smoke HTTP ulang lulus untuk BF0813 dan BF0820 sebagai NoraPpcRuntime di port 8019. Port 8000 tetap aktif dan port smoke dilepas.


**BF-08 COMPLETED.** BF0820 aktif di port 8000. BF0813 terverifikasi sebagai fallback terhadap skema saat ini tanpa event penghapusan. Setelah event penghapusan dipublikasikan, ikuti batasan rollback pada DATABASE.md.

## Global Project & Environment Cleanup

Checkpoint BF-08: 4d30874. Audit mencakup route HTTP dan console, model/factory/migration, Blade, CSS, JavaScript, konfigurasi, dependency terkunci, dan deployment. Route demo Artisan inspire serta registrasi file route console dihapus. Standar hidden tetap berada di reset global dan empat aturan halaman yang menduplikasi perilaku tersebut dihapus. README kini mengarah ke dokumen proyek dan endpoint lokal. Aset aplikasi, relasi model, permission, validasi, dan archive migration yang dirujuk tetap dipertahankan.

Storage development dibersihkan dari lima screenshot uji, 15 salinan migration staging yang cocok dengan Git setelah normalisasi line ending, dan 32 file draft serta lock kedaluwarsa melalui prune aplikasi. Lima salinan staging yang berbeda dari versi Git dipindahkan ke arsip lokal di luar workspace dengan manifest SHA-256. SQLite lama berisi data dan dipertahankan.

Audit dependency tidak menemukan penghapusan yang terverifikasi aman. Laravel menggunakan concurrently di Windows, multiplex di platform lain, dan Pail di alur dev. Vite dan plugin Laravel dipakai saat build. Formatter, runner, integrasi tools development, PhpSpreadsheet, dan dependency runtime tetap dicatat dalam lock file.

Deploy-NoraPpc.ps1 membatasi mode terisolasi pada Nora_ppc_Test, menghapus transisi sekali pakai dari listener development, dan memeriksa fallback sebelum cutover. Release yang belum mampu membaca event penghapusan ditolak jika event sudah ada. Port preview 8001 ditutup. Kandidat NoraPpc-Runtime-BF0820-Cleanup telah di-stage dengan 150 hash artefak cocok. Cutover lulus. Kandidat aktif dengan PID 32388 sebagai LAPTOP-OFNANSTD\NoraPpcRuntime. Port 8000 menjadi satu-satunya listener HTTP proyek. GET /up, /login, dan aset Vite memberi 200, serta akses tamu ke Master CV memberi 302 ke /login. Probe SQL proses aktif mengonfirmasi Windows Authentication, TLS dengan validasi sertifikat, serta izin runtime terbatas.

Targeted workflow dan authorization lulus 15 tes dengan 752 assertion. Targeted provisioning lulus satu tes dengan 55 assertion. Full regression lulus 293 tes dengan 12.827 assertion tanpa skip dalam 35,241 detik pada Nora_ppc_Test dengan limit PHPUnit 256 MiB. Pint, build Vite, validasi Composer, dan sintaks PowerShell lulus.

BF0820 tanpa suffix tetap menjadi fallback yang kompatibel dengan event penghapusan. Storage runtime bersama tetap berada di bawah direktori BF0813. BF0842 dan RestrictedGate-3d68dd10 dihapus setelah pemeriksaan referensi, proses, service, scheduled task, dan storage. Verifikasi akhir mengonfirmasi port 8000 tetap aktif sebagai NoraPpcRuntime, /up dan /login memberi HTTP 200, dan konfigurasi aktif tidak merujuk database yang telah dihapus. Backup dan hasil finalisasi database dicatat di DATABASE.md.

**GLOBAL PROJECT & ENVIRONMENT CLEANUP COMPLETED.**
