<?php

namespace WBM\Archive;

defined('ABSPATH') || exit;

/**
 * Archive packaging state management via WordPress Transients.
 *
 * Enforces 128-bit tokens, user ownership validation, 300-second TTL,
 * phased execution cursors (init, database, files, manifest, validating, completed),
 * bounded warnings, and honest state reporting.
 */
class ArchiveState
{
    /**
     * Transient key prefix.
     *
     * @var string
     */
    const TRANSIENT_PREFIX = 'wbm_arc_pkg_';

    /**
     * Default TTL in seconds.
     *
     * @var int
     */
    const TTL = 300;

    /**
     * Maximum warnings sample limit.
     *
     * @var int
     */
    const MAX_WARNINGS = 50;

    /**
     * Generate 128-bit cryptographically secure random token.
     *
     * @return string 32-character hexadecimal token.
     */
    public static function generateToken()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Create initial archive state array.
     *
     * @param string $token
     * @param int    $userId
     * @param array  $options
     * @return array
     */
    public static function createInitialState($token, $userId, array $options = [])
    {
        $includeFiles = isset($options['include_files']) ? (bool) $options['include_files'] : true;
        $includeDatabase = isset($options['include_database']) ? (bool) $options['include_database'] : true;
        $compression = isset($options['compression']) && $options['compression'] === 'store' ? 'store' : 'deflate';

        return [
            'token'                  => (string) $token,
            'user_id'                => (int) $userId,
            'status'                 => 'initialized', // initialized, in_progress, completed, partial, failed
            'phase'                  => 'init',        // init, database, files, manifest, validating, completed
            'is_partial'             => false,
            'partial_reason'         => null,
            'include_files'          => $includeFiles,
            'include_database'       => $includeDatabase,
            'compression'            => $compression,
            'selected_tables'        => isset($options['tables']) && is_array($options['tables']) ? array_values($options['tables']) : [],
            'custom_exclusions'      => isset($options['custom_exclusions']) && is_array($options['custom_exclusions']) ? array_values($options['custom_exclusions']) : [],
            'use_default_exclusions' => isset($options['use_default_exclusions']) ? (bool) $options['use_default_exclusions'] : true,
            'archive_format'         => isset($options['archive_format']) && $options['archive_format'] === 'zip' ? 'zip' : 'wbma',
            'archive_file'           => isset($options['archive_file']) ? (string) $options['archive_file'] : '',
            'part_file'              => isset($options['part_file']) ? (string) $options['part_file'] : '',
            'scan_index_file'        => '',
            'idx_offset'             => 0,
            'scan_dir_cursor'        => null,
            'sql_file'               => isset($options['sql_file']) ? (string) $options['sql_file'] : '',
            'db_state'               => null,
            'db_offset'              => 0,
            'db_chunks'              => 0,
            'db_header_written'      => false,
            'archive_offset'         => 0,
            'last_frame_offset'      => 0,
            'last_frame_type'        => 0,
            'last_frame_crc32b'      => '',
            'restart_count'          => 0,
            'in_file_stream'         => false,
            'current_rel_path'       => '',
            'current_full_path'      => '',
            'current_file_size'      => 0,
            'current_expected_chunks'=> 0,
            'current_file_offset'    => 0,
            'current_chunk_index'    => 0,
            'current_file_chunks'    => 0,
            'current_file_bytes'     => 0,
            'current_rolling_sha256' => '',
            'dir_count'              => 0,
            'skip_full_validation'   => !empty($options['skip_full_validation']),
            'manifest_offset'        => 0,
            'queue'                  => [''],          // Directory traversal queue for files/scan phase
            'entries_count'          => 0,
            'scan_indexed_files'     => 0,
            'total_bytes'            => 0,
            'processed_files'        => 0,
            'processed_bytes'        => 0,
            'skipped_count'          => 0,
            'warnings'               => [],
            'manifest'               => null,
            'validation_result'      => null,
            'package_fingerprint'    => null,
            'package_hash'           => null,
            'package_size'           => 0,
            'elapsed_seconds'        => 0.0,
            'created_at'             => time(),
            'updated_at'             => time(),
        ];
    }

    /**
     * Retrieve archive state from transient with user ownership validation.
     *
     * @param string $token
     * @param int    $currentUserId
     * @return array|null Returns state array, or null if expired, missing, or unauthorized.
     */
    public static function get($token, $currentUserId = 0)
    {
        if (empty($token) || !is_string($token) || strlen($token) !== 32 || !ctype_xdigit($token)) {
            return null;
        }

        $transientKey = self::TRANSIENT_PREFIX . $token;
        $state = get_transient($transientKey);

        if (!is_array($state) || !isset($state['token']) || $state['token'] !== $token) {
            return null;
        }

        if ($currentUserId > 0 && isset($state['user_id']) && (int) $state['user_id'] !== (int) $currentUserId) {
            return null;
        }

        return $state;
    }

    /**
     * Save archive state to transient with TTL renewal.
     *
     * @param string $token
     * @param array  $state
     * @return bool
     */
    public static function save($token, array $state)
    {
        if (empty($token) || !is_string($token) || strlen($token) !== 32 || !ctype_xdigit($token)) {
            return false;
        }

        $state['updated_at'] = time();
        $transientKey = self::TRANSIENT_PREFIX . $token;

        return set_transient($transientKey, $state, self::TTL);
    }

    /**
     * Delete archive state transient.
     *
     * @param string $token
     * @return bool
     */
    public static function delete($token)
    {
        if (empty($token) || !is_string($token) || strlen($token) !== 32 || !ctype_xdigit($token)) {
            return false;
        }

        $transientKey = self::TRANSIENT_PREFIX . $token;
        return delete_transient($transientKey);
    }

    /**
     * Record a warning sample up to the bounded limit.
     *
     * @param array  $warnings Warnings reference.
     * @param string $type     Warning category (e.g. unreadable_file, symlink_skipped).
     * @param string $path     Relative filesystem path.
     * @param string $message  Optional descriptive message.
     * @return void
     */
    public static function addWarning(array &$warnings, $type, $path, $message = '')
    {
        if (count($warnings) >= self::MAX_WARNINGS) {
            return;
        }

        $warnings[] = [
            'type'    => (string) $type,
            'path'    => (string) $path,
            'message' => (string) $message,
            'time'    => time(),
        ];
    }
}
