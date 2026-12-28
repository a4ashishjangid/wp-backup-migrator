<?php

namespace WBM\API;

use WBM\Core\Requirements;
use WBM\Scanner\ExclusionEngine;
use WBM\Scanner\FileScanner;
use WBM\Scanner\ScanLock;
use WBM\Scanner\ScannerState;
use WBM\Database\TableManager;
use WBM\Database\DatabaseLock;
use WBM\Database\ExportState;
use WBM\Database\DatabaseExporter;
use WBM\Archive\ArchiveEngine;
use WBM\Archive\ArchiveLock;
use WBM\Archive\ArchiveState;
use WBM\Archive\ArchiveValidator;
use WBM\Jobs\JobLock;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\BackgroundRunner;
use WBM\Scanner\PreBackupScanner;
use WBM\Storage\PackageManager;
use WBM\Storage\Schema;
use WBM\Core\Logger;
use WBM\Core\Settings;
use WBM\Migration\SerializationReplacer;
use WBM\Migration\SearchReplaceEngine;
use WBM\Migration\MigrationVerifier;
use WBM\Scheduling\ScheduleManager;
use WBM\Scheduling\RetentionEngine;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined('ABSPATH') || exit;

/**
 * REST API Controller for WP Backup & Migrator endpoints.
 *
 * Implements Batch 1 system diagnostics, Batch 2 file scanner orchestration,
 * and Batch 3 database discovery and streaming export.
 */
class RestController
{
    /**
     * REST API route namespace.
     *
     * @var string
     */
    protected $namespace = 'wp-backup-migrator/v1';

    /**
     * Register REST API routes.
     *
     * @return void
     */
    public function registerRoutes()
    {
        // Batch 1: System Status
        register_rest_route(
            $this->namespace,
            '/system-status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getSystemStatus'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 2: Start Scan
        register_rest_route(
            $this->namespace,
            '/scan/start',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'startScan'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'custom_dir_exclusions'  => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'custom_file_exclusions' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'custom_patterns'        => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'use_default_exclusions' => [
                        'type'        => 'boolean',
                        'required'    => false,
                        'default'     => true,
                    ],
                    'budget_seconds'         => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 10.0,
                    ],
                ],
            ]
        );

        // Batch 2: Execute Scan Slice
        register_rest_route(
            $this->namespace,
            '/scan/slice',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeSlice'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token'          => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'budget_seconds' => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 10.0,
                    ],
                ],
            ]
        );

        // Batch 2: Get Scan Status
        register_rest_route(
            $this->namespace,
            '/scan/status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getScanStatus'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Batch 3: Discover Database Tables
        register_rest_route(
            $this->namespace,
            '/database/tables',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getDatabaseTables'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 3: Start Database Export
        register_rest_route(
            $this->namespace,
            '/database/export/start',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'startDatabaseExport'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'tables'         => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'budget_seconds' => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 15.0,
                    ],
                ],
            ]
        );

        // Batch 3: Execute Database Export Slice
        register_rest_route(
            $this->namespace,
            '/database/export/slice',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeDatabaseExportSlice'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token'          => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'budget_seconds' => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 15.0,
                    ],
                ],
            ]
        );

        // Batch 3: Get Database Export Status
        register_rest_route(
            $this->namespace,
            '/database/export/status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getDatabaseExportStatus'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Batch 3: Download Completed Database Export
        register_rest_route(
            $this->namespace,
            '/database/export/download',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'downloadDatabaseExport'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Batch 4: Start Archive Build
        register_rest_route(
            $this->namespace,
            '/archive/start',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'startArchiveBuild'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'include_files'          => [
                        'type'        => 'boolean',
                        'required'    => false,
                        'default'     => true,
                    ],
                    'include_database'       => [
                        'type'        => 'boolean',
                        'required'    => false,
                        'default'     => true,
                    ],
                    'compression'            => [
                        'type'        => 'string',
                        'enum'        => ['deflate', 'store'],
                        'required'    => false,
                        'default'     => 'deflate',
                    ],
                    'tables'                 => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'custom_exclusions'      => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'required'    => false,
                        'default'     => [],
                    ],
                    'use_default_exclusions' => [
                        'type'        => 'boolean',
                        'required'    => false,
                        'default'     => true,
                    ],
                    'budget_seconds'         => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 15.0,
                    ],
                ],
            ]
        );

        // Batch 4: Execute Archive Slice
        register_rest_route(
            $this->namespace,
            '/archive/slice',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeArchiveSlice'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token'          => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'budget_seconds' => [
                        'type'        => 'number',
                        'required'    => false,
                        'default'     => 15.0,
                    ],
                ],
            ]
        );

        // Batch 4: Get Archive Status
        register_rest_route(
            $this->namespace,
            '/archive/status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getArchiveStatus'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Batch 4: Validate Completed Archive Package
        register_rest_route(
            $this->namespace,
            '/archive/validate',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'validateArchivePackage'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // Batch 4: Download Completed Archive Package
        register_rest_route(
            $this->namespace,
            '/archive/download',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'downloadArchivePackage'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'token' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // =====================================================================
        // Batch 5: Backup Orchestration, Jobs, Packages, Dashboard & Settings
        // =====================================================================

        // Pre-Backup Scan & Environment Readiness
        register_rest_route(
            $this->namespace,
            '/backup/scan',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'runPreBackupScan'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Create Backup Job
        register_rest_route(
            $this->namespace,
            '/jobs/create',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'createBackupJob'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // List Backup Jobs
        register_rest_route(
            $this->namespace,
            '/jobs',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'listBackupJobs'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Get Backup Job Details
        register_rest_route(
            $this->namespace,
            '/jobs/(?P<id>[a-f0-9]{32})',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getBackupJob'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Execute Backup Job Slice (interactive browser polling tick)
        register_rest_route(
            $this->namespace,
            '/jobs/(?P<id>[a-f0-9]{32})/tick',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeBackupJobTick'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Request Safe Job Cancellation
        register_rest_route(
            $this->namespace,
            '/jobs/(?P<id>[a-f0-9]{32})/cancel',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'cancelBackupJob'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // List Completed Backup Packages
        register_rest_route(
            $this->namespace,
            '/packages',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'listBackupPackages'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Bulk Delete Backup Packages
        register_rest_route(
            $this->namespace,
            '/packages/bulk-delete',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'bulkDeletePackages'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Get Completed Backup Package Details
        register_rest_route(
            $this->namespace,
            '/packages/(?P<id>[a-f0-9]{32})',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getBackupPackage'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Download Completed Backup Package
        register_rest_route(
            $this->namespace,
            '/packages/(?P<id>[a-f0-9]{32})/download',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'downloadBackupPackage'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Download Standalone Migration Installer
        register_rest_route(
            $this->namespace,
            '/packages/(?P<id>[a-f0-9]{32})/installer',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'downloadInstaller'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Delete Completed Backup Package
        register_rest_route(
            $this->namespace,
            '/packages/(?P<id>[a-f0-9]{32})',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'deleteBackupPackage'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Get Dashboard Summary Data
        register_rest_route(
            $this->namespace,
            '/dashboard',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getDashboardSummary'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Get Plugin Settings
        register_rest_route(
            $this->namespace,
            '/settings',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getSettings'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Update Plugin Settings
        register_rest_route(
            $this->namespace,
            '/settings',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'updateSettings'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Send Test Notification Email
        register_rest_route(
            $this->namespace,
            '/settings/test-email',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'sendTestEmail'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Get Activity Logs
        register_rest_route(
            $this->namespace,
            '/logs',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getLogs'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/logs/files',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'listFileLogs'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/logs/files/bulk-delete',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'bulkDeleteFileLogs'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/logs/files/(?P<type>backup|restore|installer)/(?P<id>[a-zA-Z0-9_.-]+)',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'viewFileLog'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [$this, 'deleteFileLog'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/logs/files/(?P<type>backup|restore|installer)/(?P<id>[a-zA-Z0-9_.-]+)/download',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'downloadFileLog'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 6: Preflight Restore Check
        register_rest_route(
            $this->namespace,
            '/restore/preflight',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'restorePreflight'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'package_id' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'mode'       => [
                        'type'              => 'string',
                        'enum'              => ['full', 'files', 'database'],
                        'required'          => false,
                        'default'           => 'full',
                    ],
                ],
            ]
        );

        // Batch 6: Start Restore Job
        register_rest_route(
            $this->namespace,
            '/restore/start',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'startRestoreJob'],
                'permission_callback' => [$this, 'checkPermissions'],
                'args'                => [
                    'package_id' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'mode'       => [
                        'type'              => 'string',
                        'enum'              => ['full', 'files', 'database'],
                        'required'          => false,
                        'default'           => 'full',
                    ],
                    'confirmed'  => [
                        'type'              => 'boolean',
                        'required'          => true,
                    ],
                ],
            ]
        );

        // Batch 8: Get Migration Configuration Defaults & Suggestions
        register_rest_route(
            $this->namespace,
            '/migration/config',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getMigrationConfig'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 8: Validate Migration Search & Replace Configuration
        register_rest_route(
            $this->namespace,
            '/migration/validate',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'validateMigrationConfig'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 8: Search & Replace Dry-Run Preview
        register_rest_route(
            $this->namespace,
            '/migration/preview',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'previewMigrationReplace'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 8: Execute Sliced Search & Replace
        register_rest_route(
            $this->namespace,
            '/migration/replace',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeMigrationReplace'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 8: Migration Verification Checks
        register_rest_route(
            $this->namespace,
            '/migration/verify',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'verifyMigration'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 9: Schedules
        register_rest_route(
            $this->namespace,
            '/schedules',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'listSchedules'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'createSchedule'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/schedules/bulk-delete',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'bulkDeleteSchedules'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/schedules/(?P<id>[a-zA-Z0-9_-]+)',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'getSchedule'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [$this, 'updateSchedule'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [$this, 'deleteSchedule'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/schedules/(?P<id>[a-zA-Z0-9_-]+)/toggle',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'toggleSchedule'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 9: Retention Policy
        register_rest_route(
            $this->namespace,
            '/retention/config',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'getRetentionConfig'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'updateRetentionConfig'],
                    'permission_callback' => [$this, 'checkPermissions'],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/retention/preview',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'previewRetentionCleanup'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/retention/cleanup',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'executeRetentionCleanup'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/retention/status',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getRetentionStatus'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 11: Run Diagnostics
        register_rest_route(
            $this->namespace,
            '/diagnostics',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getDiagnosticsReport'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/system/orphans',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getOrphanFiles'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/system/orphans/cleanup',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'cleanupOrphanFiles'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );

        // Batch 11: Export Diagnostic JSON Report
        register_rest_route(
            $this->namespace,
            '/diagnostics/export',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'exportDiagnosticsReport'],
                'permission_callback' => [$this, 'checkPermissions'],
            ]
        );
    }

    /**
     * Capability check for REST endpoints.
     *
     * @param WP_REST_Request $request Current request.
     * @return true|WP_Error
     */
    public function checkPermissions($request)
    {
        if (!current_user_can('manage_options')) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to access WP Backup & Migrator endpoints.', 'wp-backup-migrator'),
                ['status' => rest_authorization_required_code()]
            );
        }

        return true;
    }

    /**
     * Handle GET /system-status endpoint.
     *
     * @param WP_REST_Request $request Current request.
     * @return WP_REST_Response
     */
    public function getSystemStatus($request)
    {
        $diagnostics = Requirements::getDiagnostics();

        return rest_ensure_response($diagnostics);
    }

    /**
     * Handle GET /diagnostics endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getDiagnosticsReport($request)
    {
        $report = \WBM\Diagnostics\DiagnosticEngine::runDiagnostics();

        return rest_ensure_response($report);
    }

    /**
     * Handle GET /diagnostics/export endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function exportDiagnosticsReport($request)
    {
        $report = \WBM\Diagnostics\DiagnosticEngine::exportReport();

        return rest_ensure_response($report);
    }

    /**
     * Handle POST /scan/start endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function startScan($request)
    {
        $params = $request->get_params();

        $customDirs = isset($params['custom_dir_exclusions']) && is_array($params['custom_dir_exclusions'])
            ? $params['custom_dir_exclusions']
            : [];
        $customFiles = isset($params['custom_file_exclusions']) && is_array($params['custom_file_exclusions'])
            ? $params['custom_file_exclusions']
            : [];
        $customPatterns = isset($params['custom_patterns']) && is_array($params['custom_patterns'])
            ? $params['custom_patterns']
            : [];
        $useDefaults = isset($params['use_default_exclusions']) ? (bool) $params['use_default_exclusions'] : true;
        $budgetSeconds = isset($params['budget_seconds']) ? (float) $params['budget_seconds'] : 10.0;
        $budgetSeconds = max(2.0, min(15.0, $budgetSeconds));

        foreach (array_merge($customDirs, $customFiles) as $path) {
            if (!ExclusionEngine::isValidPathPattern($path)) {
                return new WP_Error(
                    'invalid_exclusion_path',
                    __('Exclusion paths must not contain relative traversal characters (../).', 'wp-backup-migrator'),
                    ['status' => 400]
                );
            }
        }

        foreach ($customPatterns as $pattern) {
            if (!ExclusionEngine::isValidWildcard($pattern)) {
                return new WP_Error(
                    'invalid_exclusion_pattern',
                    __('Wildcard patterns must not contain directory slashes or traversal sequences.', 'wp-backup-migrator'),
                    ['status' => 400]
                );
            }
        }

        $token = ScannerState::generateToken();
        $userId = get_current_user_id();

        $exclusionConfig = [
            'custom_dirs'     => $customDirs,
            'custom_files'    => $customFiles,
            'custom_patterns' => $customPatterns,
            'use_defaults'    => $useDefaults,
        ];

        $state = ScannerState::createInitialState($token, $userId, $exclusionConfig);

        $lock = new ScanLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'scan_slice_active',
                __('Another scanner process is active for this session.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $engine = new ExclusionEngine($customDirs, $customFiles, $customPatterns, $useDefaults);
            $scanner = new FileScanner($engine);

            $scanner->executeSlice($state, $budgetSeconds);

            $saveResult = ScannerState::save($token, $state);
            $state = $saveResult['state'];
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatScanResponse($state));
    }

    /**
     * Handle POST /scan/slice endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function executeSlice($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid scan token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $budgetSeconds = (float) $request->get_param('budget_seconds');
        if ($budgetSeconds <= 0) {
            $budgetSeconds = 10.0;
        }
        $budgetSeconds = max(2.0, min(15.0, $budgetSeconds));

        $lock = new ScanLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'scan_slice_active',
                __('Another scanner process is currently executing a slice for this session.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $userId = get_current_user_id();
            $state = ScannerState::get($token, $userId);

            if ($state === null) {
                return new WP_Error(
                    'scan_not_found',
                    __('Scan session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                    ['status' => 410]
                );
            }

            if ($state['status'] === 'completed' || $state['status'] === 'partial') {
                return rest_ensure_response($this->formatScanResponse($state));
            }

            $exclusionConfig = isset($state['exclusions']) ? $state['exclusions'] : [];
            $engine = new ExclusionEngine(
                isset($exclusionConfig['custom_dirs']) ? $exclusionConfig['custom_dirs'] : [],
                isset($exclusionConfig['custom_files']) ? $exclusionConfig['custom_files'] : [],
                isset($exclusionConfig['custom_patterns']) ? $exclusionConfig['custom_patterns'] : [],
                isset($exclusionConfig['use_defaults']) ? (bool) $exclusionConfig['use_defaults'] : true
            );

            $scanner = new FileScanner($engine);
            $scanner->executeSlice($state, $budgetSeconds);

            $saveResult = ScannerState::save($token, $state);
            $state = $saveResult['state'];
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatScanResponse($state));
    }

    /**
     * Handle GET /scan/status endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getScanStatus($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid scan token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ScannerState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'scan_not_found',
                __('Scan session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 410]
            );
        }

        return rest_ensure_response($this->formatScanResponse($state));
    }

    /**
     * Format scan state for client REST response.
     *
     * @param array $state
     * @return array
     */
    private function formatScanResponse(array $state)
    {
        return [
            'token'           => $state['token'],
            'status'          => $state['status'],
            'is_partial'      => (bool) $state['is_partial'],
            'partial_reason'  => $state['partial_reason'],
            'persisted'       => isset($state['persisted']) ? (bool) $state['persisted'] : true,
            'elapsed_seconds' => round((float) $state['elapsed_seconds'], 2),
            'queue_remaining' => is_array($state['queue']) ? count($state['queue']) : 0,
            'accounting'      => $state['accounting'],
            'warnings'        => $state['warnings'],
        ];
    }

    // =========================================================================
    // Batch 3: Database Export Endpoints
    // =========================================================================

    /**
     * Handle GET /database/tables endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getDatabaseTables($request)
    {
        $tables = TableManager::discoverTables();

        $totalSize = 0.0;
        $totalRows = 0;
        $coreCount = 0;
        $customCount = 0;

        foreach ($tables as $t) {
            $totalSize += $t['total_size_bytes'];
            $totalRows += $t['rows_estimated'];
            if ($t['is_core']) {
                $coreCount++;
            } elseif (!$t['is_view']) {
                $customCount++;
            }
        }

        return rest_ensure_response([
            'tables'  => $tables,
            'summary' => [
                'total_tables'         => count($tables),
                'core_tables_count'    => $coreCount,
                'custom_tables_count'  => $customCount,
                'total_size_bytes'     => $totalSize,
                'total_rows_estimated' => $totalRows,
            ],
        ]);
    }

    /**
     * Handle POST /database/export/start endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function startDatabaseExport($request)
    {
        $params = $request->get_params();
        $requestedTables = isset($params['tables']) && is_array($params['tables']) ? $params['tables'] : [];
        $budgetSeconds = isset($params['budget_seconds']) ? (float) $params['budget_seconds'] : 15.0;
        $budgetSeconds = max(3.0, min(30.0, $budgetSeconds));

        // If no tables explicitly requested, default to all discovered base tables.
        if (empty($requestedTables)) {
            $discovered = TableManager::discoverTables();
            foreach ($discovered as $t) {
                if (!$t['is_view']) {
                    $requestedTables[] = $t['name'];
                }
            }
        }

        // Validate table list against discovered base tables.
        $validTables = TableManager::validateTables($requestedTables);

        if (empty($validTables)) {
            return new WP_Error(
                'no_valid_tables',
                __('No valid database tables selected for export.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        // Calculate estimated total rows for selected tables.
        $discovered = TableManager::discoverTables();
        $rowsEstimated = 0;
        foreach ($discovered as $t) {
            if (in_array($t['name'], $validTables, true)) {
                $rowsEstimated += $t['rows_estimated'];
            }
        }

        $token = ExportState::generateToken();
        $userId = get_current_user_id();

        $exportDir = DatabaseExporter::getExportDirectory();
        $outputFile = $exportDir . '/' . $token . '.sql';

        $state = ExportState::createInitialState($token, $userId, $validTables, $outputFile, $rowsEstimated);

        $lock = new DatabaseLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'database_export_active',
                __('Another database export process is currently active for this token.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $exporter = new DatabaseExporter();
            $exporter->executeSlice($state, $budgetSeconds);

            ExportState::save($token, $state);
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatExportResponse($state));
    }

    /**
     * Handle POST /database/export/slice endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function executeDatabaseExportSlice($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid database export token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $budgetSeconds = (float) $request->get_param('budget_seconds');
        if ($budgetSeconds <= 0) {
            $budgetSeconds = 15.0;
        }
        $budgetSeconds = max(3.0, min(30.0, $budgetSeconds));

        $lock = new DatabaseLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'database_export_active',
                __('Another process is currently executing a slice for this database export.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $userId = get_current_user_id();
            $state = ExportState::get($token, $userId);

            if ($state === null) {
                return new WP_Error(
                    'export_not_found',
                    __('Database export session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                    ['status' => 410]
                );
            }

            if ($state['status'] === 'completed' || $state['status'] === 'failed') {
                return rest_ensure_response($this->formatExportResponse($state));
            }

            $exporter = new DatabaseExporter();
            $exporter->executeSlice($state, $budgetSeconds);

            ExportState::save($token, $state);
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatExportResponse($state));
    }

    /**
     * Handle GET /database/export/status endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getDatabaseExportStatus($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid database export token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ExportState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'export_not_found',
                __('Database export session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 410]
            );
        }

        return rest_ensure_response($this->formatExportResponse($state));
    }

    /**
     * Handle GET /database/export/download endpoint.
     *
     * Authenticated streaming download of exported SQL backup file.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|void
     */
    public function downloadDatabaseExport($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid database export token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ExportState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'export_not_found',
                __('Database export session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 404]
            );
        }

        if ($state['status'] !== 'completed') {
            return new WP_Error(
                'export_not_ready',
                __('Database export has not completed yet.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $filePath = isset($state['output_file']) ? $state['output_file'] : '';
        $rawExportDir = realpath(DatabaseExporter::getExportDirectory());
        $exportDir = $rawExportDir ? rtrim($rawExportDir, '/\\') . DIRECTORY_SEPARATOR : '';
        $realFile = realpath($filePath);

        if (!$realFile || !$exportDir || strpos($realFile, $exportDir) !== 0 || !is_file($realFile) || !is_readable($realFile)) {
            return new WP_Error(
                'file_not_found',
                __('Export SQL file not found or unreadable on server.', 'wp-backup-migrator'),
                ['status' => 404]
            );
        }

        $dbName = defined('DB_NAME') ? sanitize_file_name(DB_NAME) : 'db';
        $downloadFilename = 'wbm_export_' . $dbName . '_' . gmdate('Y-m-d_His') . '.sql';
        $fileSize = (int) filesize($realFile);

        // In test mode or when headers have already been sent, return REST response to prevent terminating test runner.
        if ((defined('WBM_TESTING') && WBM_TESTING) || headers_sent()) {
            return rest_ensure_response([
                'success'   => true,
                'file_size' => $fileSize,
                'filename'  => $downloadFilename,
            ]);
        }

        // Clean any active output buffers before binary streaming
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Description: File Transfer');
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . $fileSize);

        readfile($realFile);
        exit;
    }

    /**
     * Format database export state for client REST response.
     *
     * Strips internal filesystem absolute paths to prevent sensitive path leakage.
     *
     * @param array $state
     * @return array
     */
    private function formatExportResponse(array $state)
    {
        $currentTable = null;
        if (isset($state['selected_tables'][$state['current_table_index']])) {
            $currentTable = $state['selected_tables'][$state['current_table_index']];
        }

        return [
            'token'                => $state['token'],
            'status'               => $state['status'],
            'phase'                => $state['phase'],
            'is_partial'           => (bool) $state['is_partial'],
            'partial_reason'       => $state['partial_reason'],
            'current_table'        => $currentTable,
            'current_table_index'  => (int) $state['current_table_index'],
            'total_tables'         => (int) $state['total_tables'],
            'completed_tables'     => (int) $state['completed_tables'],
            'total_rows_estimated' => (int) $state['total_rows_estimated'],
            'total_rows_exported'  => (int) $state['total_rows_exported'],
            'file_size_bytes'      => (int) $state['file_size_bytes'],
            'elapsed_seconds'      => round((float) $state['elapsed_seconds'], 2),
        ];
    }

    /**
     * Handle POST /archive/start endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function startArchiveBuild($request)
    {
        $params = $request->get_params();
        $includeFiles = isset($params['include_files']) ? (bool) $params['include_files'] : true;
        $includeDatabase = isset($params['include_database']) ? (bool) $params['include_database'] : true;
        $compression = isset($params['compression']) && $params['compression'] === 'store' ? 'store' : 'deflate';
        $budgetSeconds = isset($params['budget_seconds']) ? (float) $params['budget_seconds'] : 15.0;
        $budgetSeconds = max(3.0, min(30.0, $budgetSeconds));

        if (!$includeFiles && !$includeDatabase) {
            return new WP_Error(
                'no_content_selected',
                __('At least one of filesystem content or database content must be selected.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $tables = [];
        if ($includeDatabase) {
            $requestedTables = isset($params['tables']) && is_array($params['tables']) ? $params['tables'] : [];
            if (empty($requestedTables)) {
                $discovered = TableManager::discoverTables();
                foreach ($discovered as $t) {
                    if (!$t['is_view']) {
                        $tables[] = $t['name'];
                    }
                }
            } else {
                $tables = TableManager::validateTables($requestedTables);
            }

            if (empty($tables)) {
                return new WP_Error(
                    'no_valid_tables',
                    __('No valid database tables selected for backup archive.', 'wp-backup-migrator'),
                    ['status' => 400]
                );
            }
        }

        $customExclusions = [];
        if (isset($params['custom_exclusions']) && is_array($params['custom_exclusions'])) {
            foreach ($params['custom_exclusions'] as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $item = trim($item);
                if (strpos($item, '*') !== false) {
                    if (ExclusionEngine::isValidWildcard($item)) {
                        $customExclusions[] = $item;
                    }
                } else {
                    if (ExclusionEngine::isValidPathPattern($item)) {
                        $customExclusions[] = $item;
                    }
                }
            }
        }
        $useDefaultExclusions = isset($params['use_default_exclusions']) ? (bool) $params['use_default_exclusions'] : true;

        $token = ArchiveState::generateToken();
        $userId = get_current_user_id();

        $options = [
            'include_files'          => $includeFiles,
            'include_database'       => $includeDatabase,
            'compression'            => $compression,
            'tables'                 => $tables,
            'custom_exclusions'      => $customExclusions,
            'use_default_exclusions' => $useDefaultExclusions,
        ];

        $state = ArchiveState::createInitialState($token, $userId, $options);

        $lock = new ArchiveLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'archive_build_active',
                __('Another archive operation is currently active for this token.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $engine = new ArchiveEngine();
            $engine->executeSlice($state, $budgetSeconds);

            ArchiveState::save($token, $state);
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatArchiveResponse($state));
    }

    /**
     * Handle POST /archive/slice endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function executeArchiveSlice($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid archive token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $budgetSeconds = (float) $request->get_param('budget_seconds');
        if ($budgetSeconds <= 0) {
            $budgetSeconds = 15.0;
        }
        $budgetSeconds = max(3.0, min(30.0, $budgetSeconds));

        $lock = new ArchiveLock($token);
        if (!$lock->acquire(0)) {
            return new WP_Error(
                'archive_build_active',
                __('Another process is currently executing a slice for this archive.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        try {
            $userId = get_current_user_id();
            $state = ArchiveState::get($token, $userId);

            if ($state === null) {
                return new WP_Error(
                    'archive_not_found',
                    __('Archive session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                    ['status' => 410]
                );
            }

            if ($state['status'] === 'completed' || $state['status'] === 'failed') {
                return rest_ensure_response($this->formatArchiveResponse($state));
            }

            $engine = new ArchiveEngine();
            $engine->executeSlice($state, $budgetSeconds);

            ArchiveState::save($token, $state);
        } finally {
            $lock->release();
        }

        return rest_ensure_response($this->formatArchiveResponse($state));
    }

    /**
     * Handle GET /archive/status endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getArchiveStatus($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid archive token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ArchiveState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'archive_not_found',
                __('Archive session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 410]
            );
        }

        return rest_ensure_response($this->formatArchiveResponse($state));
    }

    /**
     * Handle POST /archive/validate endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function validateArchivePackage($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid archive token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ArchiveState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'archive_not_found',
                __('Archive session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 410]
            );
        }

        $archiveFile = isset($state['archive_file']) ? $state['archive_file'] : '';
        $rawPackageDir = realpath(ArchiveEngine::getPackageDirectory());
        $packageDir = $rawPackageDir ? rtrim($rawPackageDir, '/\\') . DIRECTORY_SEPARATOR : '';
        $realFile = realpath($archiveFile);

        if (!$realFile || !$packageDir || strpos($realFile, $packageDir) !== 0 || !is_file($realFile)) {
            return new WP_Error(
                'file_not_found',
                __('Archive package file not found on server.', 'wp-backup-migrator'),
                ['status' => 404]
            );
        }

        $validation = ArchiveValidator::validate($realFile, $state);
        $state['validation_result'] = $validation;
        ArchiveState::save($token, $state);

        return rest_ensure_response([
            'token'             => $token,
            'is_valid'          => $validation['valid'],
            'errors'            => $validation['errors'],
            'stats'             => $validation['stats'],
            'manifest_overview' => $state['manifest'],
        ]);
    }

    /**
     * Handle GET /archive/download endpoint.
     *
     * Authenticated streaming download of completed backup ZIP package.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|void
     */
    public function downloadArchivePackage($request)
    {
        $token = (string) $request->get_param('token');
        if (strlen($token) !== 32 || !ctype_xdigit($token)) {
            return new WP_Error(
                'invalid_token',
                __('Invalid archive token provided.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $userId = get_current_user_id();
        $state = ArchiveState::get($token, $userId);

        if ($state === null) {
            return new WP_Error(
                'archive_not_found',
                __('Archive session not found, expired, or access is unauthorized.', 'wp-backup-migrator'),
                ['status' => 404]
            );
        }

        if ($state['status'] !== 'completed') {
            return new WP_Error(
                'archive_not_ready',
                __('Backup archive packaging has not completed yet.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $filePath = isset($state['archive_file']) ? $state['archive_file'] : '';
        $rawPackageDir = realpath(ArchiveEngine::getPackageDirectory());
        $packageDir = $rawPackageDir ? rtrim($rawPackageDir, '/\\') . DIRECTORY_SEPARATOR : '';
        $realFile = realpath($filePath);

        if (!$realFile || !$packageDir || strpos($realFile, $packageDir) !== 0 || !is_file($realFile) || !is_readable($realFile)) {
            return new WP_Error(
                'file_not_found',
                __('Archive package file not found or unreadable on server.', 'wp-backup-migrator'),
                ['status' => 404]
            );
        }

        $siteName = sanitize_file_name(get_bloginfo('name') ?: 'site');
        $ext = preg_match('/\.wbma$/i', $realFile) ? 'wbma' : 'zip';
        $downloadFilename = 'wbm_backup_' . $siteName . '_' . gmdate('Y-m-d_His') . '.' . $ext;
        $contentType = ($ext === 'wbma') ? 'application/octet-stream' : 'application/zip';
        $fileSize = (int) filesize($realFile);

        // In test mode or when headers have already been sent, return REST response
        if ((defined('WBM_TESTING') && WBM_TESTING) || headers_sent()) {
            return rest_ensure_response([
                'success'             => true,
                'file_size'           => $fileSize,
                'filename'            => $downloadFilename,
                'package_fingerprint' => isset($state['package_fingerprint']) ? $state['package_fingerprint'] : '',
                'package_hash'        => isset($state['package_hash']) ? $state['package_hash'] : '',
            ]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ini_set')) {
            @ini_set('zlib.output_compression', 'Off');
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }

        $start = 0;
        $end = $fileSize > 0 ? ($fileSize - 1) : 0;
        $isRange = false;

        $rangeHeader = isset($_SERVER['HTTP_RANGE']) ? (string) $_SERVER['HTTP_RANGE'] : '';
        if ($fileSize > 0 && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($rangeHeader), $m)) {
            $reqStart = $m[1] !== '' ? (int) $m[1] : null;
            $reqEnd = $m[2] !== '' ? (int) $m[2] : null;

            if ($reqStart === null && $reqEnd !== null) {
                $start = max(0, $fileSize - $reqEnd);
                $end = $fileSize - 1;
            } elseif ($reqStart !== null) {
                $start = $reqStart;
                $end = ($reqEnd !== null) ? min($reqEnd, $fileSize - 1) : ($fileSize - 1);
            }

            if ($start > $end || $start >= $fileSize) {
                status_header(416);
                header('Content-Range: bytes */' . $fileSize);
                exit;
            }
            $isRange = true;
        }

        $length = $fileSize > 0 ? ($end - $start + 1) : 0;

        if ($isRange) {
            status_header(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        } else {
            status_header(200);
        }

        header('Content-Description: File Transfer');
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Accept-Ranges: bytes');
        header('X-Accel-Buffering: no');
        header('Expires: 0');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: public');
        header('Content-Length: ' . $length);

        $fp = @fopen($realFile, 'rb');
        if (!$fp) {
            exit;
        }

        if ($start > 0) {
            @fseek($fp, $start);
        }

        $bytesRemaining = $length;
        $chunkSize = 1048576; // 1 MiB
        while ($bytesRemaining > 0 && !feof($fp) && !connection_aborted()) {
            $toRead = ($bytesRemaining > $chunkSize) ? $chunkSize : $bytesRemaining;
            $buffer = fread($fp, $toRead);
            if ($buffer === false || $buffer === '') {
                break;
            }
            echo $buffer;
            $bytesRemaining -= strlen($buffer);
            if (function_exists('flush')) {
                @flush();
            }
        }
        @fclose($fp);
        exit;
    }

    /**
     * Format archive state for client REST response.
     *
     * Strips internal filesystem absolute paths to prevent sensitive path leakage.
     *
     * @param array $state
     * @return array
     */
    private function formatArchiveResponse(array $state)
    {
        return [
            'token'             => $state['token'],
            'status'            => $state['status'],
            'phase'             => $state['phase'],
            'is_partial'        => (bool) $state['is_partial'],
            'partial_reason'    => $state['partial_reason'],
            'include_files'     => (bool) $state['include_files'],
            'include_database'  => (bool) $state['include_database'],
            'compression'       => $state['compression'],
            'processed_files'   => (int) $state['processed_files'],
            'processed_bytes'   => (float) $state['processed_bytes'],
            'skipped_count'     => (int) $state['skipped_count'],
            'package_fingerprint'=> $state['package_fingerprint'] ?? null,
            'package_hash'       => $state['package_hash'],
            'package_size'      => (int) $state['package_size'],
            'manifest'          => $state['manifest'],
            'validation_result' => $state['validation_result'],
            'warnings'          => array_slice($state['warnings'], 0, 10),
            'elapsed_seconds'   => round((float) $state['elapsed_seconds'], 2),
        ];
    }

    // =========================================================================
    // Batch 5: Backup Orchestration, Jobs, Packages, Dashboard & Settings
    // =========================================================================

    /**
     * Handle POST /backup/scan endpoint.
     *
     * Runs pre-backup environment inspection, capacity checks, and file/database sizing.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function runPreBackupScan($request)
    {
        $params = $request->get_params();
        $userId = get_current_user_id();
        $results = PreBackupScanner::runScan($params, $userId);
        return rest_ensure_response($results);
    }

    /**
     * Handle POST /jobs/create endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function createBackupJob($request)
    {
        $params = $request->get_params();

        // 1. Race-Safe Atomic Creation Lock
        $creationLock = new JobLock('backup_creation_atomic');
        if (!$creationLock->acquire(5)) {
            return new WP_Error(
                'concurrent_creation',
                __('Another backup creation request is in progress. Please wait a moment.', 'wp-backup-migrator'),
                ['status' => 409]
            );
        }

        // 2. Active Job Conflict Check (HTTP 409 Conflict)
        $activeJobs = JobManager::getActiveJobs();
        if (!empty($activeJobs)) {
            $creationLock->release();
            $active = $activeJobs[0];
            return new WP_Error(
                'active_job_conflict',
                sprintf(
                    __('Another backup or restore job (%s) is already %s. Please wait for it to complete or monitor it before starting a new backup.', 'wp-backup-migrator'),
                    $active['job_id'],
                    $active['status']
                ),
                [
                    'status'              => 409,
                    'active_job_id'       => $active['job_id'],
                    'active_job_status'   => $active['status'],
                    'active_job_stage'    => $active['stage'] ?? '',
                    'active_job_progress' => $active['progress_percent'] ?? 0,
                ]
            );
        }

        // 3. Revalidate Critical System Requirements
        if (!Requirements::checkRequirements()) {
            $creationLock->release();
            return new WP_Error(
                'critical_requirements_failed',
                __('System foundation requirements are not met. Cannot initiate safe backup.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $storageDir = Schema::ensureStorageDirectory();
        if (!is_dir($storageDir) || !is_writable($storageDir)) {
            $creationLock->release();
            return new WP_Error(
                'storage_unwritable',
                __('Backup storage directory is not writable. Check server permissions.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $name = isset($params['name']) ? sanitize_text_field($params['name']) : '';
        $type = isset($params['type']) ? sanitize_key($params['type']) : 'full';
        if (!in_array($type, ['full', 'files', 'database'], true)) {
            $type = 'full';
        }

        // Validate table selections if database is included
        $tables = [];
        if ($type === 'full' || $type === 'database') {
            $requestedTables = isset($params['tables']) && is_array($params['tables']) ? $params['tables'] : [];
            if (empty($requestedTables)) {
                $discovered = TableManager::discoverTables();
                foreach ($discovered as $t) {
                    if (!$t['is_view']) {
                        $tables[] = $t['name'];
                    }
                }
            } else {
                $tables = TableManager::validateTables($requestedTables);
            }

            if (empty($tables)) {
                $creationLock->release();
                return new WP_Error(
                    'no_valid_tables',
                    __('No valid database tables selected for backup.', 'wp-backup-migrator'),
                    ['status' => 400]
                );
            }
        }

        // Validate custom exclusions if files are included
        $customExclusions = [];
        if ($type === 'full' || $type === 'files') {
            if (isset($params['custom_exclusions']) && is_array($params['custom_exclusions'])) {
                foreach ($params['custom_exclusions'] as $item) {
                    if (!is_string($item)) {
                        continue;
                    }
                    $item = trim($item);
                    if (strpos($item, '*') !== false) {
                        if (ExclusionEngine::isValidWildcard($item)) {
                            $customExclusions[] = $item;
                        }
                    } else {
                        if (ExclusionEngine::isValidPathPattern($item)) {
                            $customExclusions[] = $item;
                        }
                    }
                }
            }
        }

        $useDefaultExclusions = isset($params['use_default_exclusions']) ? (bool) $params['use_default_exclusions'] : true;
        $compression = (isset($params['compression']) && $params['compression'] === 'store') ? 'store' : 'deflate';

        $options = [
            'tables'                 => $tables,
            'custom_exclusions'      => $customExclusions,
            'use_default_exclusions' => $useDefaultExclusions,
            'compression'            => $compression,
        ];

        $userId = get_current_user_id();
        $jobId = JobManager::createJob($name, $type, $options, $userId);

        // 4. Always Dispatch Server-Side Background Worker Pipeline
        BackgroundRunner::dispatch($jobId);

        $creationLock->release();

        $job = JobManager::getJob($jobId);
        return rest_ensure_response($job);
    }

    /**
     * Handle GET /jobs endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function listBackupJobs($request)
    {
        $activeOnly = filter_var($request->get_param('active'), FILTER_VALIDATE_BOOLEAN);
        if ($activeOnly) {
            $jobs = JobManager::getActiveJobs();
            return rest_ensure_response([
                'jobs'  => $jobs,
                'total' => count($jobs),
            ]);
        }

        $limit = (int) $request->get_param('limit') ?: 50;
        $offset = (int) $request->get_param('offset') ?: 0;
        $status = $request->get_param('status') ? sanitize_key($request->get_param('status')) : null;

        $jobs = JobManager::listJobs($limit, $offset, $status);
        return rest_ensure_response([
            'jobs'  => $jobs,
            'total' => count($jobs),
        ]);
    }

    /**
     * Handle GET /jobs/{id} endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getBackupJob($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_job_id', __('Invalid job identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $job = JobManager::getJob($id);
        if (!$job) {
            return new WP_Error('job_not_found', __('Backup job not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        // If job is in cancel_requested state and worker is not actively executing, finalize it
        if ($job['status'] === 'cancel_requested') {
            $worker = new JobWorker();
            $worker->executeSlice($id);
            $job = JobManager::getJob($id);
        }

        return rest_ensure_response($job);
    }

    /**
     * Handle POST /jobs/{id}/tick endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function executeBackupJobTick($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_job_id', __('Invalid job identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $budgetSeconds = (float) $request->get_param('budget_seconds');
        if ($budgetSeconds <= 0) {
            $budgetSeconds = 15.0;
        }

        $worker = new JobWorker();
        $result = $worker->executeSlice($id, $budgetSeconds);

        if (isset($result['error'])) {
            if ($result['error'] === 'locked') {
                return new WP_Error('job_locked', __('Another process is actively executing a slice for this job.', 'wp-backup-migrator'), ['status' => 409]);
            }
            if ($result['error'] === 'job_not_found') {
                return new WP_Error('job_not_found', __('Backup job not found.', 'wp-backup-migrator'), ['status' => 404]);
            }
        }

        return rest_ensure_response($result);
    }

    /**
     * Handle POST /jobs/{id}/cancel endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function cancelBackupJob($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_job_id', __('Invalid job identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $cancelled = JobManager::cancelJob($id);
        if (!$cancelled) {
            $job = JobManager::getJob($id);
            if (!$job) {
                return new WP_Error('job_not_found', __('Backup job not found.', 'wp-backup-migrator'), ['status' => 404]);
            }
            return new WP_Error('cannot_cancel', __('Job cannot be cancelled in its current state.', 'wp-backup-migrator'), ['status' => 400]);
        }

        // Finalize cooperative cancellation immediately if no worker holds the lock
        $job = JobManager::getJob($id);
        if ($job && $job['status'] === 'cancel_requested') {
            $worker = new JobWorker();
            $worker->executeSlice($id);
            $job = JobManager::getJob($id);
        }

        return rest_ensure_response($job);
    }

    /**
     * Handle GET /packages endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function listBackupPackages($request)
    {
        $limit = (int) $request->get_param('limit') ?: 50;
        $offset = (int) $request->get_param('offset') ?: 0;

        $packages = PackageManager::listPackages($limit, $offset);
        return rest_ensure_response([
            'packages' => $packages,
            'total'    => count($packages),
        ]);
    }

    /**
     * Handle GET /packages/{id} endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getBackupPackage($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_package_id', __('Invalid package identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $pkg = PackageManager::getPackage($id);
        if (!$pkg) {
            return new WP_Error('package_not_found', __('Backup package not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        return rest_ensure_response($pkg);
    }

    /**
     * Handle GET /packages/{id}/download endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|void
     */
    public function downloadBackupPackage($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_package_id', __('Invalid package identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $package = PackageManager::getRawPackage($id);
        if (!$package) {
            return new WP_Error('package_not_found', __('Backup package not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $rawPackageDir = realpath(PackageManager::getPackageDirectory());
        $packageDir = $rawPackageDir ? rtrim($rawPackageDir, '/\\') . DIRECTORY_SEPARATOR : '';
        $realFile = realpath($package['file_path']);

        if (!$realFile || !$packageDir || strpos($realFile, $packageDir) !== 0 || !is_file($realFile) || !is_readable($realFile)) {
            return new WP_Error('file_not_found', __('Backup package file not found or unreadable on server.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $downloadFilename = sanitize_file_name($package['file_name']);
        $contentType = preg_match('/\.wbma$/i', $downloadFilename) ? 'application/octet-stream' : 'application/zip';
        $fileSize = (int) filesize($realFile);

        if ((defined('WBM_TESTING') && WBM_TESTING) || headers_sent()) {
            return rest_ensure_response([
                'success'             => true,
                'file_size'           => $fileSize,
                'filename'            => $downloadFilename,
                'package_fingerprint' => $package['checksum'],
            ]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ini_set')) {
            @ini_set('zlib.output_compression', 'Off');
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }

        $start = 0;
        $end = $fileSize > 0 ? ($fileSize - 1) : 0;
        $isRange = false;

        $rangeHeader = isset($_SERVER['HTTP_RANGE']) ? (string) $_SERVER['HTTP_RANGE'] : '';
        if ($fileSize > 0 && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($rangeHeader), $m)) {
            $reqStart = $m[1] !== '' ? (int) $m[1] : null;
            $reqEnd = $m[2] !== '' ? (int) $m[2] : null;

            if ($reqStart === null && $reqEnd !== null) {
                $start = max(0, $fileSize - $reqEnd);
                $end = $fileSize - 1;
            } elseif ($reqStart !== null) {
                $start = $reqStart;
                $end = ($reqEnd !== null) ? min($reqEnd, $fileSize - 1) : ($fileSize - 1);
            }

            if ($start > $end || $start >= $fileSize) {
                status_header(416);
                header('Content-Range: bytes */' . $fileSize);
                exit;
            }
            $isRange = true;
        }

        $length = $fileSize > 0 ? ($end - $start + 1) : 0;

        if ($isRange) {
            status_header(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        } else {
            status_header(200);
        }

        header('Content-Description: File Transfer');
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Accept-Ranges: bytes');
        header('X-Accel-Buffering: no');
        header('Expires: 0');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: public');
        header('Content-Length: ' . $length);

        $fp = @fopen($realFile, 'rb');
        if (!$fp) {
            exit;
        }

        if ($start > 0) {
            @fseek($fp, $start);
        }

        $bytesRemaining = $length;
        $chunkSize = 1048576; // 1 MiB
        while ($bytesRemaining > 0 && !feof($fp) && !connection_aborted()) {
            $toRead = ($bytesRemaining > $chunkSize) ? $chunkSize : $bytesRemaining;
            $buffer = fread($fp, $toRead);
            if ($buffer === false || $buffer === '') {
                break;
            }
            echo $buffer;
            $bytesRemaining -= strlen($buffer);
            if (function_exists('flush')) {
                @flush();
            }
        }
        @fclose($fp);
        exit;
    }

    /**
     * Handle GET /packages/{id}/installer endpoint.
     * Generates and downloads the standalone migration installer script for the package.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|void
     */
    public function downloadInstaller($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_package_id', __('Invalid package identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $package = PackageManager::getRawPackage($id);
        if (!$package) {
            return new WP_Error('package_not_found', __('Backup package not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        if (!class_exists(\WBM\Installer\InstallerBuilder::class)) {
            require_once WBM_PLUGIN_DIR . 'includes/Installer/InstallerBuilder.php';
        }

        try {
            $installer = \WBM\Installer\InstallerBuilder::generateInstaller([
                'package_id'   => $package['package_id'],
                'package_name' => $package['file_name'],
            ]);
        } catch (\Throwable $e) {
            return new WP_Error('installer_generation_failed', $e->getMessage(), ['status' => 500]);
        }

        $fileName = $installer['file_name'];
        $content = $installer['content'];

        header('Content-Description: File Transfer');
        header('Content-Type: application/x-php; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . strlen($content));

        echo $content;
        exit;
    }

    /**
     * Handle DELETE /packages/{id} endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function deleteBackupPackage($request)
    {
        $id = (string) $request->get_param('id');
        if (strlen($id) !== 32 || !ctype_xdigit($id)) {
            return new WP_Error('invalid_package_id', __('Invalid package identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $res = PackageManager::deletePackage($id);
        if (!$res['success']) {
            if ($res['error'] === 'package_not_found') {
                return new WP_Error('package_not_found', __('Backup package not found.', 'wp-backup-migrator'), ['status' => 404]);
            }
            if ($res['error'] === 'job_active') {
                return new WP_Error('job_active', __('Cannot delete package while its associated job is actively running.', 'wp-backup-migrator'), ['status' => 409]);
            }
            if ($res['error'] === 'path_outside_directory') {
                return new WP_Error('invalid_path', __('Security violation: package file path is outside designated backup storage directory.', 'wp-backup-migrator'), ['status' => 403]);
            }
            return new WP_Error('delete_failed', __('Failed to delete package.', 'wp-backup-migrator'), ['status' => 500]);
        }

        return rest_ensure_response([
            'success'    => true,
            'package_id' => $id,
            'message'    => __('Backup package deleted successfully.', 'wp-backup-migrator'),
        ]);
    }

    /**
     * Handle GET /dashboard endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getDashboardSummary($request)
    {
        // Finalize any lingering cancel_requested jobs so they do not show false-positive active states
        $activeRaw = JobManager::getActiveJobs();
        foreach ($activeRaw as $aj) {
            if (isset($aj['status']) && $aj['status'] === 'cancel_requested') {
                $worker = new JobWorker();
                $worker->executeSlice($aj['job_id']);
            }
        }

        $diagnostics = Requirements::getDiagnostics();
        $recentPackages = PackageManager::listPackages(5, 0);
        $activeJobs = JobManager::getActiveJobs();
        $storage = PackageManager::getStorageUsage();
        $lastBackup = JobManager::getLastSuccessfulBackup();

        return rest_ensure_response([
            'system_readiness' => [
                'status'     => $diagnostics['status'],
                'can_backup' => $diagnostics['can_backup'],
            ],
            'recent_backups'   => $recentPackages,
            'active_jobs'      => $activeJobs,
            'storage_usage'    => $storage,
            'last_backup'      => $lastBackup,
        ]);
    }

    /**
     * Handle GET /settings endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getSettings($request)
    {
        return rest_ensure_response(Settings::getPublicAll());
    }

    /**
     * Handle POST /settings endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function updateSettings($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        Settings::update($params);
        return rest_ensure_response(Settings::getPublicAll());
    }

    /**
     * Handle POST /settings/test-email endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function sendTestEmail($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        $email = isset($params['email']) ? (string) $params['email'] : null;
        $result = \WBM\Core\Notifier::sendTestEmail($email);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'message' => __('Test email sent successfully.', 'wp-backup-migrator'),
        ]);
    }

    /**
     * Handle GET /logs endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getLogs($request)
    {
        $jobId = $request->get_param('job_id') ? sanitize_text_field($request->get_param('job_id')) : null;
        $limit = (int) $request->get_param('limit') ?: 50;
        $offset = (int) $request->get_param('offset') ?: 0;

        $logs = Logger::getLogs($jobId, $limit, $offset);
        $totalCount = Logger::countLogs($jobId);
        return rest_ensure_response([
            'logs'        => $logs,
            'total'       => count($logs),
            'total_count' => $totalCount,
        ]);
    }

    /**
     * Handle GET /logs/files endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function listFileLogs($request)
    {
        $type = $request->get_param('type') ? sanitize_key($request->get_param('type')) : null;
        if ($type !== null && !in_array($type, Logger::ALLOWED_TYPES, true)) {
            return new WP_Error('invalid_log_type', __('Invalid log type filter.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $files = Logger::listFileLogs($type);
        return rest_ensure_response([
            'files' => $files,
            'total' => count($files),
        ]);
    }

    /**
     * Handle GET /logs/files/{type}/{id} endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function viewFileLog($request)
    {
        $type = sanitize_key((string) $request->get_param('type'));
        $rawId = (string) $request->get_param('id');

        if (!in_array($type, Logger::ALLOWED_TYPES, true)) {
            return new WP_Error('invalid_log_type', __('Invalid log type.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $cleanId = Logger::sanitizeLogId($rawId);
        if ($cleanId === null) {
            return new WP_Error('invalid_log_id', __('Invalid log identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $maxLines = (int) $request->get_param('lines') ?: 1000;
        $data = Logger::readLogFile($type, $cleanId, 262144, $maxLines);
        if ($data === null) {
            return new WP_Error('log_not_found', __('Log file not found or unreadable.', 'wp-backup-migrator'), ['status' => 404]);
        }

        return rest_ensure_response($data);
    }

    /**
     * Handle GET /logs/files/{type}/{id}/download endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|void
     */
    public function downloadFileLog($request)
    {
        $type = sanitize_key((string) $request->get_param('type'));
        $rawId = (string) $request->get_param('id');

        if (!in_array($type, Logger::ALLOWED_TYPES, true)) {
            return new WP_Error('invalid_log_type', __('Invalid log type.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $cleanId = Logger::sanitizeLogId($rawId);
        if ($cleanId === null) {
            return new WP_Error('invalid_log_id', __('Invalid log identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $filePath = Logger::resolveLogFilePath($type, $cleanId, true);
        if ($filePath === null || !is_readable($filePath)) {
            return new WP_Error('log_not_found', __('Log file not found or unreadable.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $downloadFilename = sanitize_file_name(basename($filePath));
        $fileSize = (int) @filesize($filePath);

        if ((defined('WBM_TESTING') && WBM_TESTING) || headers_sent()) {
            return rest_ensure_response([
                'success'   => true,
                'filename'  => $downloadFilename,
                'file_size' => $fileSize,
                'type'      => $type,
                'id'        => $cleanId,
            ]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Description: File Transfer');
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . $fileSize);

        readfile($filePath);
        exit;
    }

    /**
     * Handle POST /packages/bulk-delete endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function bulkDeletePackages($request)
    {
        $ids = $request->get_param('package_ids');
        if (!is_array($ids) || empty($ids)) {
            return new WP_Error('invalid_request', __('No package IDs provided.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $ids = array_slice($ids, 0, 50);
        $deleted = [];
        $failed = [];

        foreach ($ids as $rawId) {
            $id = (string) $rawId;
            if (strlen($id) !== 32 || !ctype_xdigit($id)) {
                $failed[] = ['id' => $id, 'error' => 'invalid_package_id'];
                continue;
            }
            $res = PackageManager::deletePackage($id);
            if ($res['success']) {
                $deleted[] = $id;
            } else {
                $failed[] = ['id' => $id, 'error' => $res['error'] ?: 'delete_failed'];
            }
        }

        return rest_ensure_response([
            'success'       => true,
            'deleted'       => $deleted,
            'failed'        => $failed,
            'deleted_count' => count($deleted),
            'failed_count'  => count($failed),
        ]);
    }

    /**
     * Handle POST /schedules/bulk-delete endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function bulkDeleteSchedules($request)
    {
        $ids = $request->get_param('schedule_ids');
        if (!is_array($ids) || empty($ids)) {
            return new WP_Error('invalid_request', __('No schedule IDs provided.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $ids = array_slice($ids, 0, 50);
        $deleted = [];
        $failed = [];

        foreach ($ids as $rawId) {
            $id = sanitize_text_field((string) $rawId);
            if ($id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
                $failed[] = ['id' => $id, 'error' => 'invalid_schedule_id'];
                continue;
            }
            $res = ScheduleManager::deleteSchedule($id);
            if (!is_wp_error($res) && $res) {
                $deleted[] = $id;
            } else {
                $failed[] = ['id' => $id, 'error' => is_wp_error($res) ? $res->get_error_message() : 'delete_failed'];
            }
        }

        return rest_ensure_response([
            'success'       => true,
            'deleted'       => $deleted,
            'failed'        => $failed,
            'deleted_count' => count($deleted),
            'failed_count'  => count($failed),
        ]);
    }

    /**
     * Handle DELETE /logs/files/{type}/{id} endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function deleteFileLog($request)
    {
        $type = sanitize_key((string) $request->get_param('type'));
        $rawId = (string) $request->get_param('id');

        if (!in_array($type, Logger::ALLOWED_TYPES, true)) {
            return new WP_Error('invalid_log_type', __('Invalid log type.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $cleanId = Logger::sanitizeLogId($rawId);
        if ($cleanId === null) {
            return new WP_Error('invalid_log_id', __('Invalid log identifier format.', 'wp-backup-migrator'), ['status' => 400]);
        }

        if ($type !== 'installer') {
            $activeJobs = \WBM\Jobs\JobManager::getActiveJobs();
            foreach ($activeJobs as $aj) {
                if (!empty($aj['job_id']) && $aj['job_id'] === $cleanId) {
                    return new WP_Error('log_active_job', __('Cannot delete log file for an active job.', 'wp-backup-migrator'), ['status' => 409]);
                }
            }
        }

        if (!Logger::logFileExists($type, $cleanId)) {
            return new WP_Error('log_not_found', __('Log file not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $ok = Logger::deleteLogFile($cleanId, $type);
        if (!$ok) {
            return new WP_Error('log_delete_failed', __('Failed to delete log file.', 'wp-backup-migrator'), ['status' => 500]);
        }

        return rest_ensure_response(['success' => true, 'type' => $type, 'id' => $cleanId]);
    }

    /**
     * Handle POST /logs/files/bulk-delete endpoint.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function bulkDeleteFileLogs($request)
    {
        $items = $request->get_param('items');
        if (!is_array($items) || empty($items)) {
            return new WP_Error('invalid_request', __('No log items provided.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $items = array_slice($items, 0, 50);
        $activeIds = [];
        foreach (\WBM\Jobs\JobManager::getActiveJobs() as $aj) {
            if (!empty($aj['job_id'])) {
                $activeIds[$aj['job_id']] = true;
            }
        }

        $deleted = [];
        $failed = [];

        foreach ($items as $item) {
            $type = isset($item['type']) ? sanitize_key((string) $item['type']) : '';
            $cleanId = isset($item['id']) ? Logger::sanitizeLogId((string) $item['id']) : null;
            if (!in_array($type, Logger::ALLOWED_TYPES, true) || $cleanId === null) {
                $failed[] = ['type' => $type, 'id' => (string) ($item['id'] ?? ''), 'error' => 'invalid_identifier'];
                continue;
            }
            if ($type !== 'installer' && isset($activeIds[$cleanId])) {
                $failed[] = ['type' => $type, 'id' => $cleanId, 'error' => 'log_active_job'];
                continue;
            }
            if (Logger::deleteLogFile($cleanId, $type)) {
                $deleted[] = ['type' => $type, 'id' => $cleanId];
            } else {
                $failed[] = ['type' => $type, 'id' => $cleanId, 'error' => 'delete_failed'];
            }
        }

        return rest_ensure_response([
            'success'       => true,
            'deleted'       => $deleted,
            'failed'        => $failed,
            'deleted_count' => count($deleted),
            'failed_count'  => count($failed),
        ]);
    }

    /**
     * Handle POST /restore/preflight endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function restorePreflight($request)
    {
        $packageId = sanitize_text_field($request->get_param('package_id'));
        $mode = $request->get_param('mode') ?: 'full';

        $preflight = \WBM\Restore\RestorePreflight::validatePackage($packageId, $mode);
        if (!$preflight['valid']) {
            return new \WP_REST_Response($preflight, 400);
        }

        return rest_ensure_response($preflight);
    }

    /**
     * Handle POST /restore/start endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function startRestoreJob($request)
    {
        $packageId = sanitize_text_field($request->get_param('package_id'));
        $mode = $request->get_param('mode') ?: 'full';
        $confirmed = (bool) $request->get_param('confirmed');

        if (!$confirmed) {
            return new \WP_REST_Response([
                'success' => false,
                'error'   => __('Explicit administrator confirmation is required for destructive restore.', 'wp-backup-migrator'),
            ], 400);
        }

        // Prevent concurrent restores
        $activeJobs = \WBM\Jobs\JobManager::getActiveJobs();
        foreach ($activeJobs as $activeJob) {
            if ($activeJob['type'] === 'restore') {
                return new \WP_REST_Response([
                    'success' => false,
                    'error'   => __('Another restore job is currently active. Only one restore operation may run at a time.', 'wp-backup-migrator'),
                ], 409);
            }
        }

        // Lightweight existence check so POST /restore/start returns immediately;
        // full integrity preflight runs in RestoreEngine's background preflight stage.
        $rawPackage = \WBM\Storage\PackageManager::getRawPackage($packageId);
        if (!$rawPackage || empty($rawPackage['file_path']) || !file_exists($rawPackage['file_path'])) {
            return new \WP_REST_Response([
                'success' => false,
                'errors'  => [__('Backup package archive file not found on disk.', 'wp-backup-migrator')],
            ], 400);
        }

        $package = \WBM\Storage\PackageManager::getPackage($packageId);
        $packageName = $package['name'] ?? 'Backup';
        $jobName = sprintf(__('Restore: %s (%s)', 'wp-backup-migrator'), $packageName, strtoupper($mode));

        $options = [
            'package_id' => $packageId,
            'mode'       => $mode,
        ];

        $jobId = \WBM\Jobs\JobManager::createJob($jobName, 'restore', $options, get_current_user_id());
        \WBM\Jobs\BackgroundRunner::dispatch($jobId);

        $monitorToken = bin2hex(random_bytes(16));
        $storageDir = \WBM\Storage\Schema::ensureStorageDirectory();
        $locksDir = $storageDir . '/.locks';
        if (!is_dir($locksDir)) {
            @wp_mkdir_p($locksDir);
        }
        $logFile = class_exists('WBM\\Core\\Logger') ? (string) \WBM\Core\Logger::resolveLogFilePath('restore', $jobId, false) : '';
        $monitorMeta = [
            'job_id'     => $jobId,
            'token_hash' => hash('sha256', $monitorToken),
            'jobs_table' => \WBM\Storage\Schema::getTableName(\WBM\Storage\Schema::TABLE_JOBS),
            'log_file'   => $logFile,
            'site_url'   => site_url(),
            'login_url'  => wp_login_url(admin_url('admin.php?page=wp-backup-migrator&view=backups')),
            'admin_url'  => admin_url('admin.php?page=wp-backup-migrator&view=backups'),
            'created_at' => time(),
        ];
        @file_put_contents($locksDir . '/restore_monitor_' . $jobId . '.json', wp_json_encode($monitorMeta), LOCK_EX);

        $job = \WBM\Jobs\JobManager::getJob($jobId);
        if (is_array($job)) {
            $monitorSrc = WBM_PLUGIN_DIR . 'includes/Restore/restore-monitor.php';
            $monitorFile = 'wbm_restore_monitor_' . substr($jobId, 0, 8) . '.php';
            $monitorDest = rtrim(ABSPATH, '/\\') . DIRECTORY_SEPARATOR . $monitorFile;
            if (file_exists($monitorSrc) && is_writable(rtrim(ABSPATH, '/\\')) && @copy($monitorSrc, $monitorDest)) {
                $job['monitor_url'] = home_url('/' . $monitorFile)
                    . '?job_id=' . rawurlencode($jobId)
                    . '&token=' . rawurlencode($monitorToken);
            } else {
                $job['monitor_url'] = plugins_url('includes/Restore/restore-monitor.php', WBM_PLUGIN_FILE)
                    . '?job_id=' . rawurlencode($jobId)
                    . '&token=' . rawurlencode($monitorToken);
            }
        }
        return new \WP_REST_Response($job, 201);
    }

    /**
     * Handle GET /system/orphans endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function getOrphanFiles($request)
    {
        if (!class_exists('WBM\\Admin\\AdminMenu')) {
            return new \WP_REST_Response(['items' => [], 'count' => 0, 'total_bytes' => 0], 200);
        }
        return new \WP_REST_Response(\WBM\Admin\AdminMenu::detectOrphanMigrationFiles(), 200);
    }

    /**
     * Handle POST /system/orphans/cleanup endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function cleanupOrphanFiles($request)
    {
        if (!class_exists('WBM\\Admin\\AdminMenu')) {
            return new \WP_REST_Response(['success' => false, 'error' => 'Cleanup handler unavailable.'], 500);
        }
        $keys = $request->get_param('keys');
        $keys = is_array($keys) ? array_map('sanitize_text_field', $keys) : [];
        $result = \WBM\Admin\AdminMenu::cleanupOrphanMigrationFiles($keys);

        if (class_exists('WBM\\Core\\Logger')) {
            \WBM\Core\Logger::info(
                sprintf('Orphan/migration file cleanup removed %d item(s) (%s freed).', count($result['deleted']), size_format((int) $result['freed_bytes'])),
                null,
                'cleanup'
            );
        }

        return new \WP_REST_Response(array_merge(['success' => true], $result), 200);
    }

    // =========================================================================
    // Batch 8: Migration & Search-and-Replace Handlers
    // =========================================================================

    /**
     * Get detected migration configuration defaults and suggestions.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getMigrationConfig($request)
    {
        global $wpdb;

        $packageId = sanitize_text_field((string) ($request->get_param('package_id') ?? ''));
        $sourceUrl = '';
        $sourcePath = '';

        if (!empty($packageId)) {
            $pkg = PackageManager::getPackage($packageId);
            if (!empty($pkg['manifest']['source_site'])) {
                $sourceSite = $pkg['manifest']['source_site'];
                $sourceUrl = $sourceSite['url'] ?? ($sourceSite['home_url'] ?? '');
                $sourcePath = $sourceSite['root_path'] ?? '';
            }
        }

        $uploadInfo = wp_upload_dir();

        return new WP_REST_Response([
            'current_site_url'    => get_option('siteurl'),
            'current_home_url'    => get_option('home'),
            'current_root_path'   => wp_normalize_path(ABSPATH),
            'current_upload_path' => wp_normalize_path($uploadInfo['basedir']),
            'table_prefix'        => $wpdb->prefix,
            'source_site_url'     => $sourceUrl,
            'source_root_path'    => $sourcePath,
        ], 200);
    }

    /**
     * Validate migration search & replace configuration.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function validateMigrationConfig($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();

        $sourceUrl = trim((string) ($params['source_url'] ?? ''));
        $destUrl   = trim((string) ($params['destination_url'] ?? ''));
        $sourcePath = trim((string) ($params['source_path'] ?? ''));
        $destPath   = trim((string) ($params['destination_path'] ?? ''));
        $customPairs = (array) ($params['custom_pairs'] ?? []);

        $errors = [];
        $rawPairs = [];

        // Validate URLs
        if ($sourceUrl !== '' || $destUrl !== '') {
            if ($sourceUrl === '') {
                $errors[] = __('Source site URL is required when destination URL is specified.', 'wp-backup-migrator');
            } elseif (!preg_match('#^https?://#i', $sourceUrl)) {
                $errors[] = __('Source site URL must begin with http:// or https://.', 'wp-backup-migrator');
            }

            if ($destUrl === '') {
                $errors[] = __('Destination site URL is required when source URL is specified.', 'wp-backup-migrator');
            } elseif (!preg_match('#^https?://#i', $destUrl)) {
                $errors[] = __('Destination site URL must begin with http:// or https://.', 'wp-backup-migrator');
            }

            if ($sourceUrl !== '' && $destUrl !== '') {
                if (rtrim($sourceUrl, '/') === rtrim($destUrl, '/')) {
                    $errors[] = __('Source and destination site URLs are identical. Replacement would have no effect.', 'wp-backup-migrator');
                } else {
                    $rawPairs[$sourceUrl] = $destUrl;
                }
            }
        }

        // Validate Paths
        if ($sourcePath !== '' || $destPath !== '') {
            if ($sourcePath === '') {
                $errors[] = __('Source filesystem path is required when destination path is specified.', 'wp-backup-migrator');
            }
            if ($destPath === '') {
                $errors[] = __('Destination filesystem path is required when source path is specified.', 'wp-backup-migrator');
            }

            if (strpos($sourcePath, "\0") !== false || strpos($destPath, "\0") !== false) {
                $errors[] = __('Null bytes detected in filesystem path replacement inputs.', 'wp-backup-migrator');
            }

            if (strpos($sourcePath, '..') !== false || strpos($destPath, '..') !== false) {
                $errors[] = __('Directory traversal (..) detected in filesystem path replacement inputs.', 'wp-backup-migrator');
            }

            if ($sourcePath !== '' && $destPath !== '') {
                $normSource = wp_normalize_path($sourcePath);
                $normDest = wp_normalize_path($destPath);
                if (rtrim($normSource, '/') === rtrim($normDest, '/')) {
                    $errors[] = __('Source and destination filesystem paths are identical.', 'wp-backup-migrator');
                } else {
                    $rawPairs[$sourcePath] = $destPath;
                }
            }
        }

        // Custom pairs
        foreach ($customPairs as $idx => $pair) {
            $from = trim((string) ($pair['from'] ?? ''));
            $to   = trim((string) ($pair['to'] ?? ''));
            if ($from === '') continue;
            if ($from === $to) {
                $errors[] = sprintf(__('Custom pair #%d has identical from and to values.', 'wp-backup-migrator'), $idx + 1);
            } else {
                $rawPairs[$from] = $to;
            }
        }

        if (empty($rawPairs) && empty($errors)) {
            $errors[] = __('Please specify at least one valid URL, filesystem path, or custom replacement pair.', 'wp-backup-migrator');
        }

        $normalized = SerializationReplacer::normalizePairs($rawPairs);

        if (!empty($errors)) {
            return new WP_REST_Response([
                'valid'  => false,
                'errors' => $errors,
                'pairs'  => $normalized,
            ], 400);
        }

        return new WP_REST_Response([
            'valid'  => true,
            'errors' => [],
            'pairs'  => $normalized,
        ], 200);
    }

    /**
     * Preview search & replace impact.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function previewMigrationReplace($request)
    {
        $validationResponse = $this->validateMigrationConfig($request);
        $valData = $validationResponse->get_data();

        if (empty($valData['valid'])) {
            return $validationResponse;
        }

        $pairs = $valData['pairs'] ?? [];
        global $wpdb;

        $engine = new SearchReplaceEngine();
        $preview = $engine->preview($pairs, ['prefix' => $wpdb->prefix]);

        return new WP_REST_Response($preview, 200);
    }

    /**
     * Execute a slice of search & replace.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function executeMigrationReplace($request)
    {
        $validationResponse = $this->validateMigrationConfig($request);
        $valData = $validationResponse->get_data();

        if (empty($valData['valid'])) {
            return $validationResponse;
        }

        $params = $request->get_json_params() ?: $request->get_params();
        $pairs = $valData['pairs'] ?? [];
        $state = (array) ($params['state'] ?? []);
        $budget = (float) ($params['budget_seconds'] ?? 4.5);

        $engine = new SearchReplaceEngine();
        $result = $engine->runSlice($pairs, $state, $budget);

        return new WP_REST_Response($result, 200);
    }

    /**
     * Run migration verification checks.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function verifyMigration($request)
    {
        $destUrl    = sanitize_text_field((string) ($request->get_param('destination_url') ?? site_url()));
        $sourceUrl  = sanitize_text_field((string) ($request->get_param('source_url') ?? ''));
        $sourcePath = sanitize_text_field((string) ($request->get_param('source_path') ?? ''));

        global $wpdb;
        $verifier = new MigrationVerifier(null, ABSPATH);

        $report = $verifier->verify([
            'destination_url' => $destUrl,
            'source_url'      => $sourceUrl,
            'source_path'     => $sourcePath,
            'table_prefix'    => $wpdb->prefix,
        ]);

        return new WP_REST_Response($report, 200);
    }

    /**
     * List all backup schedules.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function listSchedules($request)
    {
        $schedules = ScheduleManager::getSchedules();
        return new WP_REST_Response($schedules, 200);
    }

    /**
     * Get a single backup schedule by ID.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function getSchedule($request)
    {
        $id = $request->get_param('id');
        $schedule = ScheduleManager::getSchedule($id);
        if (!$schedule) {
            return new WP_Error('schedule_not_found', __('Schedule not found.', 'wp-backup-migrator'), ['status' => 404]);
        }
        return new WP_REST_Response($schedule, 200);
    }

    /**
     * Create a new backup schedule.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function createSchedule($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        $result = ScheduleManager::createSchedule($params);
        if (is_wp_error($result)) {
            return $result;
        }
        return new WP_REST_Response($result, 201);
    }

    /**
     * Update an existing backup schedule.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function updateSchedule($request)
    {
        $id = $request->get_param('id');
        $params = $request->get_json_params() ?: $request->get_params();
        $result = ScheduleManager::updateSchedule($id, $params);
        if (is_wp_error($result)) {
            return $result;
        }
        return new WP_REST_Response($result, 200);
    }

    /**
     * Delete a backup schedule.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function deleteSchedule($request)
    {
        $id = $request->get_param('id');
        $success = ScheduleManager::deleteSchedule($id);
        if (!$success) {
            return new WP_Error('schedule_not_found', __('Schedule not found or could not be deleted.', 'wp-backup-migrator'), ['status' => 404]);
        }
        return new WP_REST_Response(['success' => true, 'id' => $id], 200);
    }

    /**
     * Toggle a backup schedule enabled state.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function toggleSchedule($request)
    {
        $id = $request->get_param('id');
        $result = ScheduleManager::toggleSchedule($id);
        if (is_wp_error($result)) {
            return $result;
        }
        return new WP_REST_Response($result, 200);
    }

    /**
     * Get retention policy configuration.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getRetentionConfig($request)
    {
        $policy = RetentionEngine::getPolicy();
        return new WP_REST_Response($policy, 200);
    }

    /**
     * Update retention policy configuration.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function updateRetentionConfig($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        $result = RetentionEngine::updatePolicy($params);
        if (is_wp_error($result)) {
            return $result;
        }
        return new WP_REST_Response($result, 200);
    }

    /**
     * Dry-run preview of retention policy cleanup.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function previewRetentionCleanup($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        $customPolicy = isset($params['policy']) && is_array($params['policy']) ? $params['policy'] : null;
        $scheduleId = isset($params['schedule_id']) ? sanitize_text_field($params['schedule_id']) : null;
        $preview = RetentionEngine::previewRetentionCleanup($customPolicy, $scheduleId);
        return new WP_REST_Response($preview, 200);
    }

    /**
     * Execute retention cleanup.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function executeRetentionCleanup($request)
    {
        $params = $request->get_json_params() ?: $request->get_params();
        $customPolicy = isset($params['policy']) && is_array($params['policy']) ? $params['policy'] : null;
        $scheduleId = isset($params['schedule_id']) ? sanitize_text_field($params['schedule_id']) : null;
        $limit = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 20;
        $result = RetentionEngine::runRetentionCleanup($scheduleId, $customPolicy, $limit);
        return new WP_REST_Response($result, 200);
    }

    /**
     * Get retention status summary.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function getRetentionStatus($request)
    {
        $policy = RetentionEngine::getPolicy();
        $preview = RetentionEngine::previewRetentionCleanup();
        $response = [
            'policy'             => $policy,
            'total_packages'     => $preview['total_evaluated'],
            'packages_to_delete' => count($preview['to_delete']),
            'packages_to_keep'   => count($preview['to_keep']),
            'bytes_to_free'      => $preview['bytes_freed'],
            'formatted_bytes'    => size_format($preview['bytes_freed']),
        ];
        return new WP_REST_Response($response, 200);
    }
}
