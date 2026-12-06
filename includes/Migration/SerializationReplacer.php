<?php
/**
 * Serialization-Safe Search & Replace Engine
 *
 * Recursively updates strings, URLs, domain names, and absolute filesystem paths
 * inside plain text, JSON structures, PHP serialized arrays, and objects
 * while recalculating serialized byte length headers (`s:len:"val";`).
 *
 * @package WP_Backup_Migrator
 * @subpackage Migration
 */

namespace WBM\Migration;

defined('ABSPATH') || exit;

class SerializationReplacer
{
    /**
     * Check if a string is a PHP serialized string.
     *
     * @param mixed $data Data to test.
     * @param bool $strict Whether to strictly require closing delimiter.
     * @return bool
     */
    public static function isSerialized($data, bool $strict = true): bool
    {
        if (!is_string($data)) {
            return false;
        }

        $data = trim($data);
        if ('N;' === $data) {
            return true;
        }

        if (strlen($data) < 4) {
            return false;
        }

        if (':' !== $data[1]) {
            return false;
        }

        if ($strict) {
            $last = substr($data, -1);
            if (';' !== $last && '}' !== $last) {
                return false;
            }
        }

        $token = $data[0];
        switch ($token) {
            case 's':
                if ($strict) {
                    if ('"' !== substr($data, -2, 1)) {
                        return false;
                    }
                } elseif (false === strpos($data, '"')) {
                    return false;
                }
                // fall-through
            case 'a':
            case 'O':
            case 'o':
            case 'C':
                return (bool) preg_match("/^{$token}:[0-9]+:/s", $data);
            case 'b':
            case 'i':
            case 'd':
                $type = $strict ? '[0-9.E+-]+;' : '[0-9.E+-]+';
                return (bool) preg_match("/^{$token}:{$type}$/s", $data);
        }

        return false;
    }

    /**
     * Determine if a string contains raw binary data.
     *
     * @param string $data
     * @return bool
     */
    public static function isBinary(string $data): bool
    {
        if (self::isSerialized($data)) {
            return false;
        }

        // Check for null bytes or control characters outside standard whitespace
        return (strpos($data, "\0") !== false || (bool) preg_match('/[^\x09\x0A\x0D\x20-\x7E\x80-\xFF]/', $data));
    }

    /**
     * Normalize raw search-and-replace pairs:
     * - Generates trailing-slash and non-trailing-slash variants for URLs.
     * - Generates JSON-escaped slash variants (\/) for URLs in JSON/Gutenberg.
     * - Generates Windows (\\) and Unix (/) variants for filesystem paths.
     * - Sorts pairs by string length descending to prevent partial prefix collisions.
     *
     * @param array $rawPairs Key => Value search and replace mapping.
     * @return array Normalized pairs.
     */
    public static function normalizePairs(array $rawPairs): array
    {
        $normalized = [];

        foreach ($rawPairs as $from => $to) {
            $from = (string) $from;
            $to = (string) $to;

            if ($from === '' || $from === $to) {
                continue;
            }

            // Base pair
            $normalized[$from] = $to;

            // URL handling
            if (preg_match('#^https?://#i', $from)) {
                $fromNoSlash = rtrim($from, '/');
                $toNoSlash = rtrim($to, '/');
                $fromWithSlash = $fromNoSlash . '/';
                $toWithSlash = $toNoSlash . '/';

                $normalized[$fromWithSlash] = $toWithSlash;
                $normalized[$fromNoSlash] = $toNoSlash;

                // JSON-escaped slash variants
                $normalized[str_replace('/', '\/', $fromWithSlash)] = str_replace('/', '\/', $toWithSlash);
                $normalized[str_replace('/', '\/', $fromNoSlash)] = str_replace('/', '\/', $toNoSlash);
            } elseif (strpos($from, '/') !== false || strpos($from, '\\') !== false) {
                // Filesystem path handling: support both forward and backward slashes in source
                $unixFrom = str_replace('\\', '/', $from);
                $winFrom = str_replace('/', '\\', $from);

                // Map both variants of source to destination
                $normalized[$unixFrom] = $to;
                $normalized[$winFrom] = $to;

                // With trailing slashes
                $fromUnixTrailing = rtrim($unixFrom, '/') . '/';
                $fromWinTrailing = rtrim($winFrom, '\\') . '\\';
                $toTrailing = (strpos($to, '\\') !== false && strpos($to, '/') === false)
                    ? (rtrim($to, '\\') . '\\')
                    : (rtrim($to, '/') . '/');

                $normalized[$fromUnixTrailing] = $toTrailing;
                $normalized[$fromWinTrailing] = $toTrailing;

                // JSON escaped backslash variants
                $jsonWinFrom = str_replace('\\', '\\\\', $winFrom);
                $jsonWinTo = str_replace('\\', '\\\\', $to);
                $normalized[$jsonWinFrom] = $jsonWinTo;
            }
        }

        // Sort by search key length descending so longer paths/URLs are replaced first
        uksort($normalized, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });

        return $normalized;
    }

    /**
     * Recursively replace search strings inside data structures.
     * Preserves types (null, bool, int, float, array, object) and byte lengths.
     *
     * @param mixed $data Target data (string, array, object, scalar, null).
     * @param array $pairs Search => Replace map (pre-normalized via normalizePairs).
     * @return mixed Modified data.
     */
    public static function replace($data, array $pairs)
    {
        if (empty($pairs)) {
            return $data;
        }

        // Preserve null, booleans, and numeric types unchanged
        if (null === $data || is_bool($data) || is_int($data) || is_float($data)) {
            return $data;
        }

        // Handle arrays
        if (is_array($data)) {
            $newArr = [];
            foreach ($data as $k => $v) {
                $newKey = is_string($k) ? str_replace(array_keys($pairs), array_values($pairs), $k) : $k;
                $newArr[$newKey] = self::replace($v, $pairs);
            }
            return $newArr;
        }

        // Handle objects (stdClass or defined classes)
        if (is_object($data)) {
            if (!($data instanceof \__PHP_Incomplete_Class)) {
                foreach (get_object_vars($data) as $propName => $propVal) {
                    $data->{$propName} = self::replace($propVal, $pairs);
                }
            }
            return $data;
        }

        // Handle strings
        if (is_string($data)) {
            if ($data === '') {
                return $data;
            }

            // Do not alter raw binary values
            if (self::isBinary($data)) {
                return $data;
            }

            // Quick check: if none of the search keys exist in this string, return early
            $matched = false;
            foreach ($pairs as $from => $to) {
                if (strpos($data, $from) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return $data;
            }

            // Check if serialized data
            if (self::isSerialized($data)) {
                // If it contains an undefined object class, use byte token replacer directly
                // to avoid PHP 8.2+ dynamic property creation fatal error on __PHP_Incomplete_Class
                if (preg_match('/^O:\d+:"([^"]+)":/', $data, $m)) {
                    $cls = $m[1];
                    if (!class_exists($cls)) {
                        return self::replaceSerializedTokens($data, $pairs);
                    }
                }

                $unserialized = @unserialize($data);
                if ($unserialized !== false || $data === 'b:0;') {
                    if (!self::containsIncompleteClass($unserialized)) {
                        $replacedUnserialized = self::replace($unserialized, $pairs);
                        return serialize($replacedUnserialized);
                    }
                }

                // Fallback to byte-accurate token replacer if unserialize failed or returned incomplete class
                return self::replaceSerializedTokens($data, $pairs);
            }

            // Check if JSON structure
            if (isset($data[0]) && ($data[0] === '{' || $data[0] === '[')) {
                $decoded = json_decode($data, true);
                if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))) {
                    $replacedJson = self::replace($decoded, $pairs);
                    return json_encode($replacedJson, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }

            // Standard string replacement
            return str_replace(array_keys($pairs), array_values($pairs), $data);
        }

        return $data;
    }

    /**
     * Check if a structure contains an incomplete class instance.
     *
     * @param mixed $item
     * @return bool
     */
    private static function containsIncompleteClass($item): bool
    {
        if ($item instanceof \__PHP_Incomplete_Class) {
            return true;
        }

        if (is_array($item) || is_object($item)) {
            foreach ($item as $sub) {
                if (self::containsIncompleteClass($sub)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Byte-accurate serialized token replacer.
     * Scans serialized byte offsets for `s:<len>:"<bytes>";`, updates the inner bytes,
     * and writes back the exact recalculated `strlen()` byte count header.
     *
     * @param string $data Serialized string.
     * @param array $pairs Normalized search => replace pairs.
     * @return string Recalculated serialized string.
     */
    public static function replaceSerializedTokens(string $data, array $pairs): string
    {
        $offset = 0;
        $result = '';
        $pattern = '/s:(\d+):"/';

        while (preg_match($pattern, $data, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $matchStart = $matches[0][1];
            $matchLen   = strlen($matches[0][0]);
            $strLen     = (int) $matches[1][0];

            // Append chunk before match
            $result .= substr($data, $offset, $matchStart - $offset);

            $strStart = $matchStart + $matchLen;
            $extracted = substr($data, $strStart, $strLen);
            $afterStr  = substr($data, $strStart + $strLen, 2);

            if ($afterStr === '";') {
                $replaced = str_replace(array_keys($pairs), array_values($pairs), $extracted);
                $newLen   = strlen($replaced);
                $result  .= 's:' . $newLen . ':"' . $replaced . '";';
                $offset   = $strStart + $strLen + 2;
            } else {
                $result .= substr($data, $matchStart, $matchLen);
                $offset  = $matchStart + $matchLen;
            }
        }

        $result .= substr($data, $offset);
        return $result;
    }
}
