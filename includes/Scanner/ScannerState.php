<?php

namespace WBM\Scanner;

defined('ABSPATH') || exit;

/**
 * Scan state persistence and lifecycle management via WordPress Transients.
 *
 * Enforces 128-bit cryptographically secure tokens, user authentication binding,
 * 300-second TTL, 64 KB serialized payload boundary, and two-stage compaction recovery.
 */
class ScannerState
{
    /**
     * Transient key prefix.
     *
     * @var string
     */
    const TRANSIENT_PREFIX = 'wbm_scan_';

    /**
     * Default transient expiration in seconds.
     *
     * @var int
     */
    const TTL = 300;

    /**
     * Hard ceiling for serialized transient payload (64 KB).
     *
     * @var int
     */
    const MAX_PAYLOAD_BYTES = 65536;

    /**
     * Maximum paths stored in warning samples.
     *
     * @var int
     */
    const MAX_WARNING_SAMPLES = 50;

    /**
     * Maximum pending directory queue capacity before overflow.
     *
     * @var int
     */
    const MAX_QUEUE_CAPACITY = 25000;

    /**
     * Generate a new 128-bit cryptographically secure random scan token.
     *
     * @return string 32-character hexadecimal token.
     */
    public static function generateToken()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Create an initialized scan state array.
     *
     * @param string $token      32-character hex token.
     * @param int    $userId     Current authenticated user ID.
     * @param array  $exclusions Active exclusion parameters.
     * @return array
     */
    public static function createInitialState($token, $userId, array $exclusions = [])
    {
        return [
            'token'           => $token,
            'user_id'         => (int) $userId,
            'status'          => 'initialized', // initialized, scanning, completed, partial
            'is_partial'      => false,
            'partial_reason'  => null,
            'created_at'      => time(),
            'updated_at'      => time(),
            'elapsed_seconds' => 0.0,
            'persisted'       => true,
            'queue'           => [''], // Start at root directory (relative: empty string)
            'queue_overflow'  => false,
            'exclusions'      => $exclusions,
            'accounting'      => [
                'total_file_entries_encountered' => 0,
                'eligible_files'                 => 0,
                'eligible_bytes'                 => 0,
                'excluded_files_inspected'       => 0,
                'excluded_bytes_inspected'       => 0,
                'unreadable_files'               => 0,
                'unreadable_bytes'               => null,
                'pruned_directory_subtrees'      => 0,
                'pruned_bytes'                   => null,
                'skipped_symlinks'               => 0,
            ],
            'warnings'        => [
                'unreadable_files'       => ['count' => 0, 'samples' => [], 'has_more' => false],
                'unreadable_directories' => ['count' => 0, 'samples' => [], 'has_more' => false],
                'skipped_symlinks'       => ['count' => 0, 'samples' => [], 'has_more' => false],
                'incomplete_directories' => ['count' => 0, 'samples' => [], 'has_more' => false],
            ],
        ];
    }

    /**
     * Retrieve scan state from transient with user ownership validation.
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

        // Validate user binding if currentUserId provided.
        if ($currentUserId > 0 && isset($state['user_id']) && (int) $state['user_id'] !== (int) $currentUserId) {
            return null;
        }

        return $state;
    }

    /**
     * Save scan state with strict 64 KB enforcement and two-stage compaction.
     *
     * @param string $token
     * @param array  $state
     * @return array Result array: ['success' => bool, 'persisted' => bool, 'state' => array]
     */
    public static function save($token, array $state)
    {
        $state['updated_at'] = time();
        $transientKey = self::TRANSIENT_PREFIX . $token;

        $serialized = serialize($state);
        $payloadSize = strlen($serialized);

        // Check if payload exceeds 64 KB limit.
        if ($payloadSize > self::MAX_PAYLOAD_BYTES) {
            // Stage 1 Compaction: Evacuate pending directory queue.
            $state['queue'] = [];
            $state['status'] = 'partial';
            $state['is_partial'] = true;
            $state['partial_reason'] = 'state_size_limit_exceeded';

            // Re-serialize compacted state.
            $serialized = serialize($state);
            $payloadSize = strlen($serialized);

            if ($payloadSize <= self::MAX_PAYLOAD_BYTES) {
                // Compacted state fits safely.
                $state['persisted'] = true;
                $saved = set_transient($transientKey, $state, self::TTL);
                return [
                    'success'   => (bool) $saved,
                    'persisted' => true,
                    'state'     => $state,
                ];
            }

            // Stage 2: Even compacted state exceeds 64 KB (pathological warning strings).
            // Do NOT write oversized state. Clear any stale transient, mark unpersisted, and return in-memory state.
            delete_transient($transientKey);
            $state['persisted'] = false;
            return [
                'success'   => true,
                'persisted' => false,
                'state'     => $state,
            ];
        }

        // Normal persistence within 64 KB.
        $state['persisted'] = true;
        $saved = set_transient($transientKey, $state, self::TTL);

        return [
            'success'   => (bool) $saved,
            'persisted' => true,
            'state'     => $state,
        ];
    }

    /**
     * Add a warning sample path with $O(1)$ memory capping.
     *
     * @param array  $warnings State warnings reference.
     * @param string $type     Warning category name.
     * @param string $path     Relative path to record.
     * @return void
     */
    public static function addWarning(array &$warnings, $type, $path)
    {
        if (!isset($warnings[$type])) {
            $warnings[$type] = ['count' => 0, 'samples' => [], 'has_more' => false];
        }

        $warnings[$type]['count']++;
        if (count($warnings[$type]['samples']) < self::MAX_WARNING_SAMPLES) {
            $warnings[$type]['samples'][] = $path;
        } else {
            $warnings[$type]['has_more'] = true;
        }
    }

    /**
     * Delete transient scan state.
     *
     * @param string $token
     * @return bool
     */
    public static function delete($token)
    {
        $transientKey = self::TRANSIENT_PREFIX . $token;
        return delete_transient($transientKey);
    }
}
