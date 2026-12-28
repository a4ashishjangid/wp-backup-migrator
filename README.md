# WP Backup & Migrator

**Stable Version:** `0.0.3`  
**Author:** Aashish Kumar Jangid  
**Requires WordPress:** `5.9+`  
**Requires PHP:** `7.4+`  
**License:** GPLv2 or later

An independent, reliable WordPress backup, restore, and site migration plugin with time-sliced background execution, standalone installer, WP-CLI, and branded HTML email alerts.

---

## Key Capabilities

- **Time-Sliced Background Execution (`JobWorker`):** Configurable worker slice budget (`5–30s`, default `15s`) and optional server throttle delay (`0–500ms`) prevent PHP timeouts and memory exhaustion on shared or constrained hosting.
- **Flexible Backup Modes:** Create **Full (Database + Files)**, **Database Only**, or **Files Only** backups with selectable **Deflate** (compressed) or **Store** (fast, uncompressed) archive modes.
- **Streaming Database Export & Keyset Pagination:** Pure-PHP schema and row exporter (`500` rows/chunk) using keyset pagination (`WHERE pk > lastPk`), binary hex serialization (`0x...`), `BIGINT`/string precision preservation, and `FOREIGN_KEY_CHECKS=0` safety.
- **Clean Export Isolation:** Automatically excludes internal plugin tables (`{prefix}wbm_jobs`, `{prefix}wbm_packages`, `{prefix}wbm_logs`), `wbm_*` options/transients, and `wp-content/uploads/wbm-backups` / `wbm_backup_*.zip` / `wbm_installer_*.php` from exported archives so restored sites start cleanly without stale jobs or logs.
- **Same-Site Restore:** Multi-stage in-WordPress restore pipeline (`RestorePreflight`, `FileRestorer`, `SqlImporter`) that protects active plugin persistence tables during import and validates archive manifests before applying changes.
- **Standalone Migration Installer:** Generates a self-contained single-file PHP installer (`wbm_installer_*.php`) alongside each archive to deploy into an empty destination or fresh database without requiring WordPress pre-installed, plus automatic post-migration root cleanup on first admin login.
- **Serialization-Safe Search & Replace:** Recursively updates URLs and filesystem paths across plain text, JSON, and nested PHP serialized structures while recalculating byte lengths accurately.
- **Automated Scheduling with Live Clocks:** Daily, weekly, and monthly WP-Cron schedules with per-schedule retention overrides and live **Current Time** (browser local) + **Server Time** (WordPress site timezone) clocks in the Scheduling UI.
- **Retention Engine:** Policy-based cleanup by maximum backup count (`max_count`) and maximum age in days (`max_age_days`), dry-run preview, active-job protection, and minimum-backup safety.
- **Branded HTML Email Notifications:** Sends formatted HTML alerts via `wp_mail()` when a **Scheduled Auto Backup Starts** or a **Backup Fails**, with support for comma-separated recipients and a built-in **Send Test Email** button.
- **Protected Storage & Secret Redaction:** Stores backups in `wp-content/uploads/wbm-backups/` (or custom `WBM_STORAGE_DIR` / `storage_path`) guarded by `.htaccess`, `index.php`, and `web.config`. Strips passwords, salts, tokens, and credentials from logs and diagnostic exports; encrypts optional `.htpasswd` loopback HTTP Basic Auth credentials (`AES-256-CBC`).
- **Diagnostics, Logs & Instructions:** Built-in system readiness checks, downloadable diagnostic reports, database + file logs, and an in-plugin **Instructions** page.

---

## Screenshots

| Dashboard | New Backup |
|---|---|
| ![Dashboard](docs/screenshots/01-dashboard.png) | ![New Backup](docs/screenshots/02-new-backup.png) |

| Backups | Scheduling & Live Clocks |
|---|---|
| ![Backups](docs/screenshots/03-backups.png) | ![Scheduling](docs/screenshots/04-scheduling.png) |

| Migration (Search & Replace) | Settings & Email Notifications |
|---|---|
| ![Migration](docs/screenshots/05-migration.png) | ![Settings](docs/screenshots/06-settings.png) |

| Diagnostics | Instructions |
|---|---|
| ![Diagnostics](docs/screenshots/07-diagnostics.png) | ![Instructions](docs/screenshots/08-instructions.png) |

---

## Installation & Requirements

1. Place `wp-backup-migrator` in `/wp-content/plugins/`.
2. Activate **WP Backup & Migrator** in WordPress **Plugins**.
3. Open **WP Backup & Migrator** from the WordPress admin sidebar.

### Requirements

- **WordPress:** `5.9` or higher (tested up to `6.6`)
- **PHP:** `7.4` or higher
- **Database:** MySQL `5.7+` or MariaDB `10.3+` (cross-engine collation compatibility checks; tables without a primary or non-null unique key emit an explicit pagination/exact-once warning during export and search-replace)
- **PHP Extensions:** `mysqli`, `json`, `zip` (`ZipArchive`)
- **Permissions:** Writable `wp-content/uploads/` (or custom `WBM_STORAGE_DIR`)

### Automatic Updates (GitHub Releases)

WP Backup & Migrator integrates with the native WordPress **Plugins / Updates** screen via `WBM\Core\GitHubUpdater`:
- Checks published non-draft, non-prerelease GitHub Releases in `a4ashishjangid/wp-backup-migrator`.
- Requires an attached production asset named `wp-backup-migrator-{version}.zip` containing the `wp-backup-migrator/` root directory and `wp-backup-migrator/wp-backup-migrator.php`.
- Validates HTTPS download and redirect hosts (`api.github.com`, `github.com`, `release-assets.githubusercontent.com`, `objects.githubusercontent.com`) and inspects ZIP structure and resource bounds before WordPress unpacks the update.

---

## Admin Screens

- **Dashboard:** Active job progress monitor, quick backup launch, recent packages, and post-migration cleanup status.
- **Create Backup / Scanner / Database / Archive:** Pre-backup scan, table selection, exclusion controls, and step-by-step or one-click backup creation.
- **Backups:** Manage completed packages, validate integrity, download `.zip` archives or standalone `wbm_installer_*.php` scripts, and delete packages.
- **Migration:** Serialization-safe Search & Replace preview/execution and migration verification.
- **Scheduling & Retention:** Create/edit daily, weekly, or monthly schedules (with live local & server clocks) and configure global/per-schedule retention policies.
- **Logs & Diagnostics:** Inspect database activity logs (`debug`, `info`, `warning`, `error`), view/download raw log files, and export redacted diagnostic reports.
- **Settings:** Worker slice budget, server throttle, compression mode, log severity, HTTP Basic Auth credentials for loopback WP-Cron, and Email Notifications.
- **Instructions:** Built-in admin/developer reference covering plugin details, REST endpoints, and WP-CLI usage.

---

## Email Notifications

Configure email alerts under **WP Backup & Migrator → Settings → Email Notifications**:

- **Notification Email Address(es):** Single address or comma-separated list (e.g. `ops@example.com, admin@example.com`).
- **Triggers:**
  - *Send email when a scheduled auto backup starts*
  - *Send email when a backup fails*
- **Send Test Email:** Verifies `wp_mail()` delivery immediately from the Settings screen.

---

## WP-CLI Commands

All headless commands are registered under `wp wbm`:

| Command | Description |
|---|---|
| `wp wbm system-status` | Display PHP, WordPress, extension, and storage readiness status |
| `wp wbm diagnostics` | Run full diagnostic checks and output a redacted report |
| `wp wbm backup list` | List completed backup packages |
| `wp wbm backup create` | Create a new backup job (`full`, `database`, or `files`) |
| `wp wbm backup get <id>` | Inspect details for a specific backup package or job |
| `wp wbm backup delete <id>` | Delete a backup package and its archive file |
| `wp wbm restore <package_id>` | Restore a backup package (`--root_path` sets filesystem target only) |
| `wp wbm schedule list` | List all configured automated backup schedules |
| `wp wbm schedule run <schedule_id>` | Trigger a configured schedule immediately |
| `wp wbm retention status` | Show current retention policy and eligible cleanup candidates |
| `wp wbm retention cleanup` | Execute retention cleanup according to the active policy |

---

## Technical Details

- **REST API Namespace:** `wp-backup-migrator/v1` (requires `manage_options` capability and `X-WP-Nonce`)
- **Custom Database Tables:** `{prefix}wbm_jobs`, `{prefix}wbm_packages`, `{prefix}wbm_logs` (created on activation and verified on `admin_init`)
- **WordPress Options:** `wbm_settings`, `wbm_retention_policy`, `wbm_schedules`, `wbm_schema_version`
- **Uninstall Behavior:** Safe by default—backups and tables are preserved unless `delete_data_on_uninstall` is explicitly enabled.

---

## Migration Compatibility & Reliability

### Docker to standard WordPress hosting

WordPress sites running in Docker commonly define their database settings in `wp-config.php` through environment variables, for example `define( 'DB_NAME', getenv_docker('WORDPRESS_DB_NAME', 'wordpress') );` (also `WORDPRESS_DB_USER`, `WORDPRESS_DB_PASSWORD`, `WORDPRESS_DB_HOST`, and an environment-driven `$table_prefix`). Appending new database constants to such a file is not enough, because PHP keeps the first definition and ignores later ones, so the migrated site could keep pointing at the old Docker database.

The standalone installer now handles this safely:

- **In-place update:** `wp-config.php` is read as text and analysed with PHP's tokenizer (it is never executed, `include`d, or `eval`'d). Existing `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`, `DB_CHARSET`, `DB_COLLATE`, and `$table_prefix` definitions are replaced with the destination values, whether they were plain values or environment-based expressions such as `getenv_docker()` or `getenv()`, including multi-line formatting. Only standard `define( 'NAME', ... );` statements and `$table_prefix = ...;` assignments are recognised. Passwords containing `$`, quotes, or backslashes are written safely.
- **Other settings are left unchanged:** Only the database settings and `$table_prefix` are rewritten. Other statements, including custom constants, comments outside the replaced statements, and reverse-proxy/HTTPS blocks, are not modified (verified with sample configurations that include a reverse-proxy HTTPS block); a comment placed inside a replaced statement is replaced with it. Other settings that read environment variables (for example site URLs or debug flags) are not touched and continue to depend on the destination environment. Existing authentication keys and salts are kept as they are; only missing ones are added.
- **Fail-closed:** if a database setting is defined inside a condition, function, or other scope; if a required database setting or `$table_prefix` cannot be found in a supported form; or if a later duplicate definition is not a plain value, the installer stops with a clear message instead of guessing. Plain duplicate definitions that follow the effective one are left untouched (PHP ignores them) and are noted in the installer log.
- **Verification:** the written `wp-config.php` is checked for the destination values (reporting setting names only, never passwords), and the final verification step connects to the destination database with the configured credentials. A configuration or connection problem prevents the migration from being reported as successful.

**Benefit:** a Docker-based WordPress backup can be migrated to conventional, non-Docker hosting without carrying over stale Docker database configuration.

### MariaDB and MySQL compatibility

The standalone installer inspects the destination server's available charsets and collations, and the in-WordPress restore importer also inspects the server family, version, and storage engines, in order to adapt table definitions before importing:

- **Collation mapping:** when the destination lacks the collation named in the backup, a known, approximate equivalent is used and a warning is recorded. Only these cases are implemented, in both the standalone installer and the in-WordPress importer: `utf8mb4_0900_ai_ci` and `utf8mb4_uca1400_ai_ci` to `utf8mb4_unicode_ci`; `utf8mb3_uca1400_ai_ci` and `utf8_uca1400_ai_ci` to the `unicode_ci` collation of the same character set; `utf8mb3_general_ci`, `utf8mb3_unicode_ci`, and `utf8mb3_bin` to their `utf8_*` names; and the `utf8mb3` charset name to `utf8` when the destination only knows the older name. A replacement is used only if it exists on the destination. These are approximations: sorting and comparison behaviour of the replacement collation can differ slightly from the original. Any other missing collation is not converted automatically.
- **Fail-closed behaviour:** a missing collation with no known mapping stops the import with an actionable message. The in-WordPress restore also stops when the backup uses a storage engine the destination does not provide; the standalone installer does not perform a storage-engine check. In the standalone installer you can instead choose an explicit **Target Charset** and **Target Collation**; selections the destination does not support, or that do not belong together, are rejected.
- **Charset conversions:** in the standalone installer, selecting a narrower target charset (for example `utf8mb4` to `utf8` or `latin1`), or any override when the source charset cannot be determined, shows a data-loss warning that must be confirmed. The installer enables strict SQL mode during the database import so that data the target charset cannot represent causes an error instead of being silently altered. This was verified at the database level (emoji into `latin1`), not through a complete installer migration.

**Verification status**

- **Real database tests:** run against the destination server of the test site, which was MariaDB 10.6.5 in the documented verification run: importing a backup that uses `utf8mb4_uca1400_ai_ci` (mapped), live adaptation and validation of explicit charset/collation selections in the installer, server family and version detection, and emoji handling into `utf8mb4` and `latin1`.
- **Simulated capability tests:** MySQL-style and MariaDB-style capability sets were used to check the `utf8mb4_0900_ai_ci` mapping, that unsupported collations (for example `utf8mb4_0900_as_cs`) and unsupported storage engines fail closed, and the MySQL-to-MariaDB classification. MySQL-to-MariaDB migration has therefore not been verified on real servers.
- **Not verified:** a completed run against a real MySQL 8 destination, MariaDB-to-MySQL migration on real servers, and other MySQL or MariaDB versions. Other combinations are expected to behave similarly but this is an expectation, not a tested guarantee. Compatibility between MariaDB and MySQL is not unconditional; unsupported combinations are reported rather than converted.

### Installer progress during file deployment

Migration has two distinct file stages: **extracting** the archive into a staging area, and **deploying** the extracted files into the destination site. On large sites the second stage can involve many thousands of files and previously ran as one long request, so the installer appeared to hang after extraction reached 100%.

File deployment now runs in bounded time slices (about five seconds each):

- The installer shows the current phase and real progress, for example "Deploying files into the site directory (4,213 of 17,581 files, 23%, 41s elapsed)", plus a live "Working..." indicator with elapsed time for steps whose percentage cannot be measured.
- Progress is stored in the installer's existing signed deployment state. If a request is interrupted or repeated, deployment continues from the saved position without re-extracting the archive, and it refuses to continue (rather than report success) if the saved file list is missing or changed.
- Search & replace and migration verification run after file deployment completes, in the same order as before.

Very large single files can still take longer than one slice.

---

## Development

```bash
cd admin
npm install
npm run build
```

Run automated test suites via WP-CLI:

```bash
wp eval-file tests/test-batch-3.php --path="/path/to/wordpress"
```

---

## Changelog

### 0.0.3
- Fixed Backups page active job visibility by adding `GET /jobs?active=1` (`JobManager::getActiveJobs()`) with `cache: 'no-store'` and automatic polling for newly started background jobs.
- Disabled **New Backup** and **Create First Backup** buttons across Header, Dashboard, Backups, New Backup, and Instructions with clear status messaging whenever a backup job is queued or running.

### 0.0.2
- Added native append-only chunked `.wbma` archive format (`WbmArchiveWriter`, `WbmArchiveReader`) with 1 MiB chunking, CRC32b chunk validation, bounded rolling SHA-256 verification, and crash-safe checkpoint recovery for multi-GB backups while preserving legacy `.zip` restore compatibility.
- Updated standalone installer (`wbm_installer_*.php`) for `.wbma` validation, URL auto-detection, and time-sliced file extraction.
- Time-sliced post-extraction `file_sync` and staging cleanup (`cleanupStagingSlice`) with live progress counters (`files_processed`, `bytes_processed`) and duplicate-key (`REPLACE INTO`) resilience in `SqlImporter`.
- Added `wp-admin` orphan/migration file detection notice and in-plugin cleanup panel (`GET /system/orphans`, `POST /system/orphans/cleanup`).
- Added WordPress-native GitHub Releases automatic updater (`GitHubUpdater`) with strict `wp-backup-migrator-{version}.zip` asset matching, HTTPS host/redirect allowlisting, and ZIP structure/resource validation.
- Hardened standalone installer state/CSRF security, per-file atomic promotion, database packet/pagination/collation safety, worker lease fencing, and serialization-safe search-replace.
- Fixed migration of Docker-based WordPress sites whose `wp-config.php` reads database settings from environment variables (for example `getenv_docker()` / `getenv()`): the standalone installer now updates the existing database definitions and `$table_prefix` in place, verifies the written values and the destination database connection, and stops with a clear message for conditional or ambiguous configurations. See *Migration Compatibility & Reliability*.
- Improved MariaDB/MySQL migration compatibility: a defined set of collations that the destination lacks (`utf8mb4_0900_ai_ci`, `utf8mb4_uca1400_ai_ci`, `utf8mb3_uca1400_ai_ci`, `utf8_uca1400_ai_ci`, `utf8mb3_general_ci`, `utf8mb3_unicode_ci`, and `utf8mb3_bin`, plus the `utf8mb3` charset name to `utf8` where the destination supports it) is mapped to a close equivalent with a warning. Collations without a known mapping, unsupported target selections, and (in the in-WordPress restore) unsupported storage engines fail with a clear message, and narrower charset conversions require confirmation. Not every collation is converted automatically.
- Standalone installer progress: after the archive is extracted, deploying the extracted files into the destination site now runs in resumable time slices with real file counts, percentage, and elapsed time, instead of appearing frozen at 100% extraction.

### 0.0.1
- Time-sliced background backup orchestration (`JobWorker`, `BackgroundRunner`, `JobManager`) with `JobLock` concurrency protection.
- Streaming database schema/data exporter with keyset pagination and binary hex serialization.
- Clean export exclusion for internal `wbm_*` tables and options so migrated sites start without stale plugin state.
- Same-site restore engine and standalone single-file migration installer (`wbm_installer_*.php`) with automatic post-migration root cleanup.
- Serialization-safe Search & Replace engine for URLs and filesystem paths.
- Automated WP-Cron scheduling (with live local & server time clocks) and policy-based retention engine.
- Branded HTML email notifications (`Notifier`) for scheduled backup starts, backup failures, and test emails.
- React admin interface (`@wordpress/scripts`), diagnostics, secret redaction, instructions page, and full WP-CLI command suite (`wp wbm`).

---

## Author

**Aashish Kumar Jangid**

- **GitHub:** [https://github.com/a4ashishjangid](https://github.com/a4ashishjangid)
- **LinkedIn:** [https://linkedin.com/in/aashish-kumar-jangid-289b22115](https://linkedin.com/in/aashish-kumar-jangid-289b22115)
