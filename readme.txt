=== WP Backup & Migrator ===
Contributors: wpbackupteam
Donate link: https://wordpress.org/plugins/wp-backup-migrator/
Tags: backup, restore, migration, migrator, database backup, wp-cli
Requires at least: 5.9
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 0.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An independent, reliable WordPress backup, restore, and site migration plugin with time-sliced background execution, standalone installer, WP-CLI, and email alerts.

== Description ==

WP Backup & Migrator is a standalone backup, restore, and site migration plugin built from the ground up for WordPress. Every long-running operation—file scanning, streaming database export, ZIP archiving, validation, and restoration—runs in bounded time slices to prevent PHP timeouts and memory exhaustion on shared or constrained hosting.

### Key Capabilities

* **Time-Sliced Background Execution (`JobWorker`):** Configurable worker slice budget (`5–30` seconds, default `15s`) and optional server throttle delay (`0–500ms`) keep execution safe across shared hosts and reverse proxies.
* **Flexible Backup Modes:** Create **Full (Database + Files)**, **Database Only**, or **Files Only** backups with selectable **Deflate** (compressed) or **Store** (fast, uncompressed) archive modes.
* **Streaming Database Export & Keyset Pagination:** Pure-PHP schema and row exporter (`500` rows/chunk) using keyset pagination (`WHERE pk > lastPk`) with binary hex serialization (`0x...`), `BIGINT`/string precision preservation, and `FOREIGN_KEY_CHECKS=0` safety.
* **Clean Export Isolation (Zero Stale Plugin State):** Automatically excludes internal plugin tables (`{prefix}wbm_jobs`, `{prefix}wbm_packages`, `{prefix}wbm_logs`), `wbm_*` options/transients, and `wp-content/uploads/wbm-backups` / `wbm_backup_*.zip` / `wbm_installer_*.php` from exported archives so restored sites start cleanly without ghost jobs or old logs.
* **Same-Site Restore:** Multi-stage in-WordPress restore pipeline (`RestorePreflight`, `FileRestorer`, `SqlImporter`) that protects active plugin persistence tables during import and validates archive manifests before applying changes.
* **Standalone Migration Installer:** Generates a self-contained single-file PHP installer (`wbm_installer_*.php`) alongside each archive to deploy into an empty destination or fresh database without requiring WordPress pre-installed, plus automatic post-migration root cleanup on first admin login.
* **Serialization-Safe Search & Replace:** Recursively updates URLs and filesystem paths across plain text, JSON, and nested PHP serialized structures while recalculating byte lengths accurately.
* **Automated Scheduling with Live Clocks:** Daily, weekly, and monthly WP-Cron schedules with per-schedule retention overrides and a live **Current Time** (local browser) + **Server Time** (WordPress site timezone) display when configuring execution times.
* **Retention Engine:** Policy-based cleanup by maximum backup count (`max_count`) and maximum age in days (`max_age_days`), dry-run preview, active-job protection, and minimum-backup safety.
* **Branded HTML Email Notifications:** Sends formatted HTML alerts via `wp_mail()` when a **Scheduled Auto Backup Starts** or a **Backup Fails**, with support for multiple comma-separated recipients and a built-in **Send Test Email** button.
* **Protected Storage & Secret Redaction:** Stores backups in `wp-content/uploads/wbm-backups/` (or custom `WBM_STORAGE_DIR` / `storage_path`) guarded by `.htaccess`, `index.php`, and `web.config`. Passwords, salts, tokens, and credentials are stripped from logs and diagnostic exports; optional `.htpasswd` loopback HTTP Basic Auth credentials are encrypted at rest (`AES-256-CBC`).
* **Diagnostics, File Logs & Instructions:** Built-in system readiness checks, downloadable diagnostic reports, filterable database + file logs, and an in-plugin **Instructions** page for admins and developers.

== Installation ==

1. Upload the `wp-backup-migrator` folder to `/wp-content/plugins/`, or install via the WordPress **Plugins → Add New** screen.
2. Activate **WP Backup & Migrator** from the **Plugins** menu.
3. Open **WP Backup & Migrator** in the WordPress admin sidebar to view the Dashboard, configure Settings, or run your first backup.

### Minimum Requirements

* **WordPress:** 5.9 or higher
* **PHP:** 7.4 or higher
* **PHP Extensions:** `mysqli`, `json`, and `zip` (`ZipArchive`)
* **Permissions:** Writable `wp-content/uploads/` (or custom `WBM_STORAGE_DIR`)

== Admin Screens ==

* **Dashboard:** Active job progress monitor, quick backup launch, recent packages, and post-migration cleanup status.
* **Create Backup / Scanner / Database / Archive:** Interactive pre-backup scan, table selection, exclusion controls, and step-by-step or one-click backup creation.
* **Backups:** Manage completed packages, validate integrity, download `.zip` archives or standalone `wbm_installer_*.php` scripts, and delete packages.
* **Migration:** Serialization-safe Search & Replace preview/execution and migration verification.
* **Scheduling & Retention:** Create/edit daily, weekly, or monthly schedules (with live local & server clocks) and configure global/per-schedule retention policies.
* **Logs & Diagnostics:** Inspect database activity logs (`debug`, `info`, `warning`, `error`), view/download raw log files, and export redacted diagnostic reports.
* **Settings:** Worker slice budget, server throttle, compression mode, log severity, HTTP Basic Auth credentials for loopback WP-Cron, and Email Notifications.
* **Instructions:** Built-in admin/developer reference covering plugin details, REST endpoints, and WP-CLI usage.

== Email Notifications ==

Configure email alerts under **WP Backup & Migrator → Settings → Email Notifications**:

* **Notification Email Address(es):** Single address or comma-separated list (e.g. `ops@example.com, admin@example.com`).
* **Triggers:**
  * *Send email when a scheduled auto backup starts*
  * *Send email when a backup fails*
* **Send Test Email:** Verifies `wp_mail()` delivery immediately from the Settings screen.

== WP-CLI Commands ==

All headless commands live under the `wp wbm` namespace:

* `wp wbm system-status` — Display PHP, WordPress, extension, and storage readiness status.
* `wp wbm diagnostics` — Run full diagnostic checks and output a redacted report.
* `wp wbm backup list` — List completed backup packages.
* `wp wbm backup create` — Create a new backup job (`full`, `database`, or `files`).
* `wp wbm backup get <id>` — Inspect details for a specific backup package or job.
* `wp wbm backup delete <id>` — Delete a backup package and its archive file.
* `wp wbm restore <package_id>` — Restore a backup package (supports `--root_path` for filesystem extraction target).
* `wp wbm schedule list` — List all configured automated backup schedules.
* `wp wbm schedule run <schedule_id>` — Trigger a configured schedule immediately.
* `wp wbm retention status` — Show current retention policy and eligible cleanup candidates.
* `wp wbm retention cleanup` — Execute retention cleanup according to the active policy.

== Technical Details ==

* **REST API Namespace:** `wp-backup-migrator/v1` (requires `manage_options` capability and valid `X-WP-Nonce`).
* **Custom Database Tables:** `{prefix}wbm_jobs`, `{prefix}wbm_packages`, `{prefix}wbm_logs` (created on activation and automatically verified on `admin_init`).
* **WordPress Options:** `wbm_settings`, `wbm_retention_policy`, `wbm_schedules`, `wbm_schema_version`.
* **Uninstall Behavior:** Safe by default—all backups and tables are preserved on uninstall unless `delete_data_on_uninstall` is explicitly enabled.

== Frequently Asked Questions ==

= Does restoring overwrite my existing database? =
Yes. Restoring a database or full backup replaces the active site tables. Always keep a verified backup before starting a restore.

= Why didn't a restored site inherit jobs or logs from the source site? =
By design, WP Backup & Migrator excludes its internal tables (`wbm_jobs`, `wbm_packages`, `wbm_logs`) and `wbm_*` options when exporting `database.sql`, so a restored or migrated site starts cleanly with no stale running jobs or old logs from the previous setup.

= Does `--root_path` in WP-CLI redirect database restore? =
No. `--root_path` only redirects the destination directory for filesystem extraction. Database tables are always restored into the active WordPress database configured in `wp-config.php`.

= What timezone do automated backup schedules use? =
Schedules are evaluated against your WordPress **Settings → General → Timezone** (`wp_timezone()`). Both your local browser **Current Time** and WordPress **Server Time** are shown live in the Scheduling screen.

== Changelog ==

= 0.0.2 =
* Added native append-only chunked `.wbma` archive format (`WbmArchiveWriter`, `WbmArchiveReader`) with 1 MiB chunking, CRC32b chunk validation, bounded rolling SHA-256 verification, and crash-safe checkpoint recovery for multi-GB backups while preserving legacy `.zip` restore compatibility.
* Updated standalone installer (`wbm_installer_*.php`) for `.wbma` validation, URL auto-detection, and time-sliced file extraction.
* Time-sliced post-extraction `file_sync` and staging cleanup (`cleanupStagingSlice`) with live progress counters (`files_processed`, `bytes_processed`) and duplicate-key (`REPLACE INTO`) resilience in `SqlImporter`.
* Added `wp-admin` orphan/migration file detection notice and in-plugin cleanup panel (`GET /system/orphans`, `POST /system/orphans/cleanup`).

= 0.0.1 =
* Time-sliced background backup orchestration (`JobWorker`, `BackgroundRunner`, `JobManager`) with `JobLock` concurrency protection.
* Streaming database schema/data exporter with keyset pagination and binary hex serialization.
* Clean export exclusion for internal `wbm_*` tables and options so migrated sites start without stale plugin state.
* Same-site restore engine and standalone single-file migration installer (`wbm_installer_*.php`) with automatic post-migration root cleanup.
* Serialization-safe Search & Replace engine for URLs and filesystem paths.
* Automated WP-Cron scheduling (with live local & server time clocks) and policy-based retention engine.
* Branded HTML email notifications (`Notifier`) for scheduled backup starts, backup failures, and test emails.
* React admin interface (`@wordpress/scripts`), diagnostics, secret redaction, instructions page, and full WP-CLI command suite (`wp wbm`).

== Author ==

**Aashish Kumar Jangid**

* GitHub: https://github.com/a4ashishjangid
* LinkedIn: https://linkedin.com/in/aashish-kumar-jangid-289b22115
