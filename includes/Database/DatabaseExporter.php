<?php

namespace WBM\Database;

defined('ABSPATH') || exit;

/**
 * Main Database Export Coordinator.
 *
 * Orchestrates schema generation, streaming row data chunks, bounded execution budgets (15–20s),
 * keyset pagination resumption across requests, protected storage, and authenticated streaming downloads.
 */
class DatabaseExporter
{
    /**
     * Schema exporter component.
     *
     * @var SchemaExporter
     */
    private $schemaExporter;

    /**
     * Data exporter component.
     *
     * @var DataExporter
     */
    private $dataExporter;

    /**
     * Constructor.
     *
     * @param SchemaExporter|null $schemaExporter
     * @param DataExporter|null   $dataExporter
     */
    public function __construct(SchemaExporter $schemaExporter = null, $dataExporter = null)
    {
        $this->schemaExporter = $schemaExporter ?: new SchemaExporter();
        $this->dataExporter = $dataExporter ?: new DataExporter();
    }

    /**
     * Get or initialize protected export directory with multi-layered web server defense.
     *
     * Protects against Apache (.htaccess), Nginx (direct download via PHP stream only),
     * and IIS (web.config).
     *
     * @return string Normalized path without trailing slash.
     */
    public static function getExportDirectory()
    {
        // 1. Support optional user-configured storage path outside web root per ADR-010
        if (defined('WBM_STORAGE_DIR') && WBM_STORAGE_DIR && !is_link(WBM_STORAGE_DIR) && is_dir(WBM_STORAGE_DIR) && is_writable(WBM_STORAGE_DIR)) {
            $baseDir = rtrim(WBM_STORAGE_DIR, '/\\') . '/temp';
        } else {
            $uploadDir = wp_upload_dir();
            $baseDir = !empty($uploadDir['basedir'])
                ? $uploadDir['basedir'] . '/wbm-backups/temp'
                : sys_get_temp_dir() . '/wbm-backups/temp';
        }

        $dir = str_replace('\\', '/', $baseDir);

        if (!file_exists($dir)) {
            @mkdir($dir, 0755, true);
        }

        // 1. Apache protection
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Deny from all\n<Files \"*\">\nOrder Deny,Allow\nDeny from all\n</Files>\n");
        }

        // 2. Direct execution guard
        $indexPhp = $dir . '/index.php';
        if (!file_exists($indexPhp)) {
            @file_put_contents($indexPhp, "<?php http_response_code(403); exit;\n");
        }

        // 3. IIS / Windows Server protection
        $webConfig = $dir . '/web.config';
        if (!file_exists($webConfig)) {
            $webConfigContent = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration>\n"
                . "  <system.webServer>\n"
                . "    <authorization>\n"
                . "      <deny users=\"*\" />\n"
                . "    </authorization>\n"
                . "  </system.webServer>\n"
                . "</configuration>\n";
            @file_put_contents($webConfig, $webConfigContent);
        }

        return $dir;
    }

    /**
     * Execute a bounded database export slice.
     *
     * @param array $state         Export state reference (from ExportState).
     * @param float $budgetSeconds Best-effort slice budget (15–20s, default 15.0).
     * @return array Updated export state.
     */
    public function executeSlice(array &$state, $budgetSeconds = 15.0)
    {
        $startTime = microtime(true);
        $budget = max(3.0, min(30.0, (float) $budgetSeconds));

        if ($state['status'] === 'initialized') {
            $state['status'] = 'exporting';
        }

        if ($state['status'] === 'completed' || $state['status'] === 'partial' || $state['status'] === 'failed') {
            return $state;
        }

        $outputFile = $state['output_file'];
        $handle = @fopen($outputFile, 'a');

        if (!$handle) {
            $state['status'] = 'failed';
            $state['partial_reason'] = 'unable_to_open_export_file';
            return $state;
        }

        try {
            global $wpdb;
            $dbName = isset($wpdb->dbname) ? $wpdb->dbname : 'wordpress';

            // Phase 1: Schema Export
            if ($state['phase'] === 'schema') {
                $this->schemaExporter->exportHeader($handle, $dbName);

                foreach ($state['selected_tables'] as $table) {
                    $this->schemaExporter->exportTableSchema($handle, $table);
                }

                $this->schemaExporter->exportSchemaEndMarker($handle);

                $state['phase'] = 'data';
                $state['current_table_index'] = 0;
                $state['current_row_offset'] = 0;
                $state['last_pk'] = null;
            }

            // Phase 2: Data Export
            $totalTables = count($state['selected_tables']);

            while ($state['current_table_index'] < $totalTables) {
                // Check time budget before starting next query chunk.
                $elapsed = microtime(true) - $startTime;
                if ($elapsed >= $budget) {
                    // Time slice expired: persist cursor and yield cleanly.
                    $state['elapsed_seconds'] += $elapsed;
                    return $state;
                }

                $currentTable = $state['selected_tables'][$state['current_table_index']];

                $chunkResult = $this->dataExporter->exportTableChunk(
                    $handle,
                    $currentTable,
                    $state['current_row_offset'],
                    500,
                    isset($state['last_pk']) ? $state['last_pk'] : null
                );

                if (!empty($chunkResult['pagination_warning'])) {
                    if (!isset($state['warnings']) || !is_array($state['warnings'])) {
                        $state['warnings'] = [];
                    }
                    if (!in_array($chunkResult['pagination_warning'], $state['warnings'], true)) {
                        $state['warnings'][] = $chunkResult['pagination_warning'];
                    }
                }

                if (isset($chunkResult['success']) && $chunkResult['success'] === false) {
                    $state['status'] = 'failed';
                    $state['error'] = $chunkResult['error'] ?? 'Database export chunk failed.';
                    return $state;
                }

                $rowsWritten = $chunkResult['rows_exported'];
                $hasMore = $chunkResult['has_more'];
                $state['last_pk'] = $chunkResult['last_pk'];

                $state['total_rows_exported'] += $rowsWritten;
                $state['current_row_offset'] += $rowsWritten;

                if (!$hasMore) {
                    // Table finished. Move to next table cursor.
                    $state['completed_tables']++;
                    $state['current_table_index']++;
                    $state['current_row_offset'] = 0;
                    $state['last_pk'] = null;
                }
            }

            // Phase 3: Completed All Tables
            $this->dataExporter->exportFooter($handle);
            $state['phase'] = 'completed';
            $state['status'] = 'completed';
            $state['elapsed_seconds'] += (microtime(true) - $startTime);

        } finally {
            if ($handle) {
                @fflush($handle);
                @fclose($handle);
            }

            if (file_exists($outputFile)) {
                $state['file_size_bytes'] = (int) @filesize($outputFile);
            }
        }

        return $state;
    }
}
