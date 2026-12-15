<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Log;
use Modules\Core\Models\ActivityLog;
use Throwable;

/**
 * Replicates the legacy App\Core\Logger: writes to the activity_log table
 * (Laravel log channel only as a fallback), with request/response bodies attached
 * to logApiCall() context only on error responses to avoid huge log rows.
 */
class ActivityLogger
{
    public const DEBUG = 'debug';

    public const INFO = 'info';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    private array $levels = [
        'debug' => 0,
        'info' => 1,
        'warning' => 2,
        'error' => 3,
    ];

    public function log(string $level, string $message, string $category = 'system', ?array $context = null, ?string $userId = null): void
    {
        $minLevel = config('core.log.level', 'debug');

        if ($this->levels[$level] < $this->levels[$minLevel]) {
            return;
        }

        // The database is the primary destination. The Laravel log file is only
        // a fallback when DB logging is disabled or the DB write fails.
        if (config('core.log.db_logging', true) && $this->writeToDatabase($level, $category, $message, $context, $userId)) {
            return;
        }

        Log::channel(config('core.log.channel', 'stack'))->log($level, "[{$category}] {$message}", $context ?? []);
    }

    private function writeToDatabase(string $level, string $category, string $message, ?array $context, ?string $userId): bool
    {
        try {
            ActivityLog::create([
                'level' => $level,
                'category' => $category,
                'message' => $message,
                'context' => $context,
                'user_id' => $userId,
                'ip_address' => request()->ip() ?? null,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('Failed to write to DB activity log: '.$e->getMessage());

            return false;
        }
    }

    public function debug(string $message, string $category = 'system', ?array $context = null): void
    {
        $this->log(self::DEBUG, $message, $category, $context);
    }

    public function info(string $message, string $category = 'system', ?array $context = null): void
    {
        $this->log(self::INFO, $message, $category, $context);
    }

    public function warning(string $message, string $category = 'system', ?array $context = null): void
    {
        $this->log(self::WARNING, $message, $category, $context);
    }

    public function error(string $message, string $category = 'system', ?array $context = null): void
    {
        $this->log(self::ERROR, $message, $category, $context);
    }

    /**
     * Log an API call (request + response). Full bodies are only attached
     * on error responses (httpCode >= 400) to avoid bloating log storage.
     */
    public function logApiCall(string $service, string $method, string $endpoint, ?array $requestData, ?array $responseData, int $httpCode, ?string $errorMessage = null): void
    {
        $isError = $httpCode >= 400;
        $level = $isError ? self::ERROR : self::INFO;
        $message = "{$service} API {$method} {$endpoint} - HTTP {$httpCode}";

        if ($errorMessage) {
            $message .= " - Error: {$errorMessage}";
        }

        $context = $isError ? [
            'http_method' => $method,
            'endpoint' => $endpoint,
            'http_code' => $httpCode,
            'request_data' => $requestData,
            'response_data' => $responseData,
        ] : null;

        $category = strtolower($service).'_api';
        $this->log($level, $message, $category, $context);
    }

    /**
     * Log a sync action.
     */
    public function logSync(string $direction, string $entityType, string $entityId, string $status, ?string $errorMessage = null, ?array $context = null): void
    {
        $level = $status === 'failed' ? self::ERROR : self::INFO;
        $message = "Sync [{$direction}] {$entityType} #{$entityId} - {$status}";

        if ($errorMessage) {
            $message .= " - {$errorMessage}";
        }

        $syncContext = array_merge($context ?? [], [
            'direction' => $direction,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'status' => $status,
        ]);

        $this->log($level, $message, 'sync', $syncContext);
    }
}
