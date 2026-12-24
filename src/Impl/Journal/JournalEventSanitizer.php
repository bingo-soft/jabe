<?php

namespace Jabe\Impl\Journal;

/**
 * Produces bounded, redacted execution journal payloads for Jabe events.
 *
 * The sink receives only the documented event contract fields; variables,
 * payloads, secrets and PII are never copied into an event.
 */
final class JournalEventSanitizer
{
    public const MAX_EVENT_BYTES = 16384;
    public const MAX_DETAILS_KEYS = 50;
    public const MAX_DETAILS_STRING_BYTES = 2048;
    public const MAX_DETAILS_ARRAY_BYTES = 4096;
    public const MAX_STACK_LINES = 30;

    private const REDACTED = '[redacted]';
    private const NULL_VALUE = '~NULL_VALUE~';
    private const SENSITIVE_KEY_PATTERN = '/(password|passwd|secret|token|credential|authorization|cookie|api[_-]?key|variables|payload|params|body|data|user|username|email|phone)/i';
    private const SAFE_KEY_PATTERN = '/^(metadata|(user|username|email|phone)_?id)$/i';

    private const ALLOWED_FIELDS = [
        'stage',
        'status',
        'timestamp',
        'duration_ms',
        'process_instance_id',
        'root_process_instance_id',
        'trace_id',
        'process_definition_id',
        'process_definition_key',
        'process_definition_name',
        'business_key',
        'activity_id',
        'activity_name',
        'activity_type',
        'execution_id',
        'job_id',
        'task_id',
        'command_id',
        'error',
        'details',
    ];

    private const STATUS_SYNONYMS = [
        'running' => 'running',
        'success' => 'success',
        'completed' => 'success',
        'complete' => 'success',
        'ok' => 'success',
        'failure' => 'failure',
        'failed' => 'failure',
        'error' => 'failure',
        'fatal' => 'failure',
        'warning' => 'warning',
        'warn' => 'warning',
        'retry' => 'retry',
        'waiting' => 'waiting',
        'skipped' => 'skipped',
        'canceled' => 'canceled',
        'cancelled' => 'canceled',
        'cancel' => 'canceled',
        'unknown' => 'unknown',
    ];

    public static function sanitize(string $event, array $payload): array
    {
        $eventName = self::redact(self::cut($event, 256));
        $result = [
            'stage' => $eventName,
            'status' => self::normalizeStatus($payload['status'] ?? self::statusForEvent($eventName)),
        ];

        foreach (self::ALLOWED_FIELDS as $field) {
            if ($field === 'stage' || $field === 'status') {
                continue;
            }
            if (!array_key_exists($field, $payload) || $payload[$field] === null) {
                continue;
            }
            switch ($field) {
                case 'timestamp':
                    $result[$field] = self::normalizeTimestamp($payload[$field]);
                    break;
                case 'duration_ms':
                    $duration = self::normalizeDuration($payload[$field]);
                    if ($duration !== null) {
                        $result[$field] = $duration;
                    }
                    break;
                case 'error':
                    $error = self::sanitizeError($payload[$field]);
                    if ($error !== null) {
                        $result[$field] = $error;
                    }
                    break;
                case 'details':
                    $details = self::sanitizeDetails($payload[$field]);
                    if ($details !== null) {
                        $result[$field] = $details;
                    }
                    break;
                default:
                    $value = self::sanitizeString($payload[$field]);
                    if ($value !== null) {
                        $result[$field] = $value;
                    }
                    break;
            }
        }

        if (!isset($result['timestamp'])) {
            $result['timestamp'] = self::nowUtc();
        }
        if (!isset($result['stage']) || $result['stage'] === '') {
            $result['stage'] = $eventName;
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $encoded = json_encode($result, $flags);
        if (!is_string($encoded)) {
            $result['details'] = null;
            $result['error'] = null;
            return $result;
        }
        $guard = 0;
        while (strlen($encoded) > self::MAX_EVENT_BYTES && $guard++ < 64) {
            if (isset($result['details'])) {
                $result['details'] = null;
            } elseif (isset($result['error'])) {
                $result['error'] = null;
            } else {
                $longestKey = null;
                $longestLength = 0;
                foreach ($result as $key => $value) {
                    if (in_array($key, ['stage', 'status', 'timestamp'], true) || !is_string($value)) {
                        continue;
                    }
                    if (strlen($value) > $longestLength) {
                        $longestLength = strlen($value);
                        $longestKey = $key;
                    }
                }
                if ($longestKey === null || $longestLength <= 32) {
                    break;
                }
                $result[$longestKey] = self::cut($result[$longestKey], max(16, (int) floor($longestLength / 2)));
            }
            $encoded = json_encode($result, $flags);
            if (!is_string($encoded)) {
                return $result;
            }
        }
        return $result;
    }

    public static function sanitizeError($value): ?array
    {
        if ($value instanceof \Throwable) {
            $input = [
                'class' => get_class($value),
                'message' => $value->getMessage(),
                'code' => $value->getCode(),
                'stack' => $value->getTraceAsString(),
                'cause_chain' => self::buildCauseChain($value->getPrevious()),
                'retryable' => null,
                'service' => 'jabe',
            ];
        } elseif (is_array($value)) {
            $input = $value;
        } else {
            return null;
        }

        $class = self::sanitizeErrorString($input['class'] ?? null, 512);
        $message = self::sanitizeErrorString($input['message'] ?? null, 2048);
        $code = self::sanitizeErrorCode($input['code'] ?? null);
        $stack = self::sanitizeStack($input['stack'] ?? null);
        $cause = self::sanitizeCauseChain($input['cause_chain'] ?? null);
        $retryable = array_key_exists('retryable', $input) && $input['retryable'] !== null
            ? self::normalizeBool($input['retryable'])
            : null;
        $service = self::sanitizeErrorString($input['service'] ?? 'jabe', 128);
        if ($service === null || $service === '') {
            $service = 'jabe';
        }
        $fingerprint = self::sanitizeErrorString($input['fingerprint'] ?? null, 128);
        if ($fingerprint === null || $fingerprint === '') {
            $fingerprint = substr(hash('sha256', ($class ?? '') . '|' . ($message ?? '') . '|' . (is_scalar($code) ? (string) $code : '')), 0, 16);
        }
        return [
            'class' => $class,
            'message' => $message,
            'code' => $code,
            'fingerprint' => $fingerprint,
            'cause_chain' => $cause,
            'stack' => $stack,
            'retryable' => $retryable,
            'service' => $service,
        ];
    }

    public static function sanitizeDetails($value): ?array
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return null;
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (count($result) >= self::MAX_DETAILS_KEYS) {
                $result['_truncated'] = true;
                break;
            }
            $stringKey = is_int($key) ? $key : (string) $key;
            if (is_string($stringKey) && self::isSensitiveKey($stringKey)) {
                $result[$key] = self::REDACTED;
                continue;
            }
            $sanitized = self::sanitizeDetailValue($item, 0);
            if ($sanitized !== null) {
                $result[$key] = $sanitized;
            }
        }
        if ($result === []) {
            return null;
        }
        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_DETAILS_ARRAY_BYTES) {
            return ['_truncated' => true];
        }
        return $result;
    }

    public static function isSensitiveKey(string $key): bool
    {
        if (preg_match(self::SAFE_KEY_PATTERN, $key) === 1) {
            return false;
        }
        return preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    public static function redact(string $value): string
    {
        $value = preg_replace(
            "/((?:\"|')?(?:password|passwd|token|secret|credential|authorization|cookie|api[_-]?key|payload|variables|params|body|data|user|username|email|phone)(?:\"|')?\\s*[=:]\\s*)(?:\"(?:\\\\.|[^\"])*\"|'(?:\\\\.|[^'])*'|[^\\s,;]+)/i",
            '$1[redacted]',
            $value
        ) ?? $value;
        $value = preg_replace('/(\bBearer\s+)[A-Za-z0-9\-._~+\/]+=*/i', '$1[redacted]', $value) ?? $value;
        $value = preg_replace('/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/', '[redacted]', $value) ?? $value;
        return $value;
    }

    public static function cut(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return (string) mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }
        return substr($value, 0, $maxBytes);
    }

    public static function nowUtc(?float $unixSeconds = null): string
    {
        $seconds = $unixSeconds ?? microtime(true);
        $whole = (int) floor($seconds);
        $millis = (int) floor(($seconds - $whole) * 1000);
        if ($millis < 0) {
            $millis = 0;
        } elseif ($millis > 999) {
            $millis = 999;
        }
        $date = (new \DateTimeImmutable('@' . $whole))->setTimezone(new \DateTimeZone('UTC'));
        return $date->format('Y-m-d\TH:i:s') . sprintf('.%03dZ', $millis);
    }

    public static function durationMs(?float $startedAt): ?float
    {
        if ($startedAt === null) {
            return null;
        }
        $value = round((microtime(true) - $startedAt) * 1000.0, 3);
        return $value < 0 ? 0.0 : $value;
    }

    public static function normalizeStatus($value): string
    {
        if (is_string($value) || is_int($value)) {
            $normalized = strtolower(trim((string) $value));
            if (isset(self::STATUS_SYNONYMS[$normalized])) {
                return self::STATUS_SYNONYMS[$normalized];
            }
        }
        return 'unknown';
    }

    public static function statusForEvent(string $event): string
    {
        if (str_ends_with($event, '.started') || $event === 'command.started') {
            return 'running';
        }
        if (str_ends_with($event, '.completed') || $event === 'timer.fired') {
            return 'success';
        }
        if (str_ends_with($event, '.failed')) {
            return 'failure';
        }
        if (str_ends_with($event, '.terminated') || str_ends_with($event, '.canceled')) {
            return 'canceled';
        }
        if (str_ends_with($event, '.retry') || str_ends_with($event, '.incident') || $event === 'timer.rescheduled') {
            return 'warning';
        }
        return 'unknown';
    }

    private static function sanitizeDetailValue($value, int $depth)
    {
        if ($depth >= 4 && (is_array($value) || is_object($value))) {
            return '[max-depth]';
        }
        if (is_object($value)) {
            if ($value instanceof \Stringable) {
                return self::sanitizeDetailValue((string) $value, $depth);
            }
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                if (count($result) >= self::MAX_DETAILS_KEYS) {
                    $result['_truncated'] = true;
                    break;
                }
                $stringKey = is_int($key) ? $key : (string) $key;
                if (is_string($stringKey) && self::isSensitiveKey($stringKey)) {
                    $result[$key] = self::REDACTED;
                    continue;
                }
                $result[$key] = self::sanitizeDetailValue($item, $depth + 1);
            }
            $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($encoded) || strlen($encoded) > self::MAX_DETAILS_ARRAY_BYTES) {
                return ['_truncated' => true];
            }
            return $result;
        }
        if (is_string($value)) {
            return self::cut(self::redact($value), self::MAX_DETAILS_STRING_BYTES);
        }
        if (is_bool($value) || is_int($value) || $value === null) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if (is_resource($value)) {
            return '[resource]';
        }
        return null;
    }

    private static function sanitizeString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $string = $value;
        } elseif (is_int($value) || is_float($value)) {
            $string = (string) $value;
        } elseif ($value instanceof \Stringable) {
            try {
                $string = (string) $value;
            } catch (\Throwable $ignored) {
                return null;
            }
        } else {
            return null;
        }
        $string = self::redact($string);
        if ($string === '') {
            return null;
        }
        return self::cut($string, 1024);
    }

    private static function sanitizeErrorString($value, int $maxBytes): ?string
    {
        $string = self::sanitizeString($value);
        if ($string === null) {
            return null;
        }
        return self::cut($string, $maxBytes);
    }

    private static function sanitizeErrorCode($value)
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        return self::sanitizeErrorString($value, 128);
    }

    private static function sanitizeStack($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $value = implode("\n", array_map(static function ($line): string {
                return is_scalar($line) || $line instanceof \Stringable ? (string) $line : '';
            }, $value));
        }
        if (!is_string($value) && !$value instanceof \Stringable) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', (string) $value) ?: [];
        $lines = array_slice($lines, 0, self::MAX_STACK_LINES);
        return self::cut(self::redact(implode("\n", $lines)), 8192);
    }

    private static function sanitizeCauseChain($value)
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) || is_object($value)) {
            return self::sanitizeDetailValue($value, 0);
        }
        return self::sanitizeErrorString($value, 4096);
    }

    private static function buildCauseChain(?\Throwable $throwable): ?array
    {
        if ($throwable === null) {
            return null;
        }
        $chain = [];
        $current = $throwable;
        $guard = 0;
        while ($current !== null && $guard++ < 10) {
            $chain[] = [
                'class' => get_class($current),
                'message' => $current->getMessage(),
                'code' => $current->getCode(),
            ];
            $current = $current->getPrevious();
        }
        return $chain;
    }

    private static function normalizeDuration($value)
    {
        if (is_bool($value) || $value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $float = (float) trim($value);
        } else {
            return null;
        }
        if (!is_finite($float) || $float < 0) {
            return null;
        }
        $rounded = round($float, 3);
        return abs($rounded - round($rounded)) < 1e-9 ? (int) round($rounded) : $rounded;
    }

    private static function normalizeBool($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        return null;
    }

    private static function normalizeTimestamp($value): string
    {
        try {
            if ($value instanceof \DateTimeInterface) {
                $date = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
                return $date->format('Y-m-d\TH:i:s.v\Z');
            }
            if (is_string($value) && trim($value) !== '') {
                $date = new \DateTimeImmutable(trim($value));
                return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            }
        } catch (\Throwable $ignored) {
        }
        return self::nowUtc();
    }
}
