<?php

namespace WBM\Database;

defined('ABSPATH') || exit;

/**
 * Database export state management via WordPress Transients.
 *
 * Enforces 128-bit tokens, user ownership verification, 300-second TTL,
 * table and row level continuation cursors, and honest state reporting.
 */
class ExportState
{
    /**
     * Transient key prefix.
     *
     * @var string
     */
    const TRANSIENT_PREFIX = 'wbm_db_exp_';

    /**
     * Default TTL in seconds.
     *
     * @var int
     */
    const TTL = 300;

    /**
     * Generate 128-bit cryptographically secure random export token.
     *
     * @return string 32-character hexadecimal token.
     */
    public static function generateToken()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Create initial database export state array.
     *
     * @param string   $token
     * @param int      $userId
     * @param string[] $selectedTables
     * @param string   $outputFile
     * @param int      $totalRowsEstimated
     * @return array
     */
    public static function createInitialState($token, $userId, array $selectedTables, $outputFile, $totalRowsEstimated = 0)
    {
        return [
            'token'                => $token,
            'user_id'              => (int) $userId,
            'status'               => 'initialized', // initialized, exporting, completed, partial, failed
            'is_partial'           => false,
            'partial_reason'       => null,
            'phase'                => 'schema', // schema, data, completed
            'selected_tables'      => array_values($selectedTables),
            'current_table_index'  => 0,
            'current_row_offset'   => 0,
            'last_pk'              => null,
            'total_tables'         => count($selectedTables),
            'completed_tables'     => 0,
            'total_rows_estimated' => (int) $totalRowsEstimated,
            'total_rows_exported'  => 0,
            'output_file'          => $outputFile,
            'file_size_bytes'      => 0,
            'elapsed_seconds'      => 0.0,
            'created_at'           => time(),
            'updated_at'           => time(),
        ];
    }

    /**
     * Retrieve export state from transient with user ownership validation.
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
     * Save export state to transient.
     *
     * @param string $token
     * @param array  $state
     * @return bool
     */
    public static function save($token, array $state)
    {
        $state['updated_at'] = time();
        $transientKey = self::TRANSIENT_PREFIX . $token;

        return (bool) set_transient($transientKey, $state, self::TTL);
    }

    /**
     * Delete transient export state.
     *
     * @param string $token
     * @return bool
     */
    public static function delete($token)
    {
        $transientKey = self::TRANSIENT_PREFIX . $token;
        return (bool) delete_transient($transientKey);
    }
}
