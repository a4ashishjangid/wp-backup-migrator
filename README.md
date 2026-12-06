# WP Backup & Migrator

**Stable Version:** `0.0.1`  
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
- **PHP Extensions:** `mysqli`, `json`, `zip` (`ZipArchive`)
- **Permissions:** Writable `wp-content/uploads/` (or custom `WBM_STORAGE_DIR`)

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

## Architecture

```mermaid
flowchart LR
    subgraph Entrypoints["Entrypoints"]
        UI["React Admin UI (admin/src)"]
        CLI["WP-CLI (wp wbm)"]
        CRON["WP-Cron (ScheduleManager)"]
    end

    UI -->|"wp-backup-migrator/v1"| REST["RestController"]
    REST --> JOBS["JobManager & JobWorker (JobLock)"]
    CLI --> JOBS
    CRON --> JOBS

    subgraph Backup["Time-Sliced Backup Pipeline"]
        SCAN["Scanner (FileScanner / ExclusionEngine)"]
        DB["Database (SchemaExporter / DataExporter)"]
        ARCH["ArchiveEngine (.wbma / .zip)"]
        INST["InstallerBuilder (wbm_installer_*.php)"]
        SCAN --> ARCH
        DB --> ARCH
        ARCH --> INST
    end

    subgraph Restore["Restore & Migration"]
        RESTORE["RestoreEngine (Preflight / FileRestorer / SqlImporter)"]
        MON["Live Monitor (restore-monitor.php)"]
        MIG["SearchReplaceEngine (SerializationReplacer)"]
        RESTORE --> MIG
        MON -.->|"polls & cron wakeup"| RESTORE
    end

    JOBS --> Backup
    JOBS --> Restore
    JOBS <--> STORE["Storage (wbm_jobs, wbm_packages, wbm_logs & wbm-backups/)"]
```

---

## Technical Details

- **REST API Namespace:** `wp-backup-migrator/v1` (requires `manage_options` capability and `X-WP-Nonce`)
- **Custom Database Tables:** `{prefix}wbm_jobs`, `{prefix}wbm_packages`, `{prefix}wbm_logs` (created on activation and verified on `admin_init`)
- **WordPress Options:** `wbm_settings`, `wbm_retention_policy`, `wbm_schedules`, `wbm_schema_version`
- **Uninstall Behavior:** Safe by default—backups and tables are preserved unless `delete_data_on_uninstall` is explicitly enabled.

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

### 0.0.1
- Time-sliced background backup orchestration (`JobWorker`, `BackgroundRunner`, `JobManager`) with `JobLock` concurrency protection.
- Native append-only chunked `.wbma` archive format (`WbmArchiveWriter`, `WbmArchiveReader`) with 1 MiB chunking, CRC32b chunk validation, bounded rolling SHA-256 verification, and checkpoint recovery alongside `.zip` archive support.
- Streaming database schema/data exporter with keyset pagination and binary hex serialization.
- Clean export exclusion for internal `wbm_*` tables and options so migrated sites start without stale plugin state.
- Same-site restore engine with time-sliced `file_sync`, staging cleanup, live restore monitor (`restore-monitor.php`), and duplicate-key (`REPLACE INTO`) resilience in `SqlImporter`.
- Standalone single-file migration installer (`wbm_installer_*.php`) with `.wbma`/`.zip` support, URL auto-detection, and automatic post-migration root cleanup + `wp-admin` orphan file cleanup panel.
- Serialization-safe Search & Replace engine for URLs and filesystem paths.
- Automated WP-Cron scheduling (with live local & server time clocks) and policy-based retention engine.
- Branded HTML email notifications (`Notifier`) for scheduled backup starts, backup failures, and test emails.
- React admin interface (`@wordpress/scripts`), diagnostics, secret redaction, instructions page, and full WP-CLI command suite (`wp wbm`).

---

## Author

**Aashish Kumar Jangid**

- **GitHub:** [https://github.com/a4ashishjangid](https://github.com/a4ashishjangid)
- **LinkedIn:** [https://linkedin.com/in/aashish-kumar-jangid-289b22115](https://linkedin.com/in/aashish-kumar-jangid-289b22115)
