<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Mode;
use Throwable;

/**
 * Replicates the legacy App\Core\Database mode-switching behavior.
 * Bound as a singleton so a forced mode (set by cron iterating modes)
 * survives for the lifetime of one request/console invocation, the
 * same way the legacy static property survived one PHP process.
 */
class ModeManager
{
    private ?string $cachedMode = null;

    private ?string $forcedMode = null;

    public function getActiveMode(): string
    {
        if ($this->forcedMode !== null) {
            return $this->forcedMode;
        }

        if ($this->cachedMode !== null) {
            return $this->cachedMode;
        }

        try {
            $mode = Mode::where('is_active', true)->value('name');
            $this->cachedMode = $mode !== null ? (string) $mode : 'demo';
        } catch (Throwable $e) {
            $this->cachedMode = 'demo';
        }

        return $this->cachedMode;
    }

    /**
     * Force a specific mode for the current process (used by cron to iterate modes).
     * Pass null to remove the override and fall back to the DB-driven active mode.
     */
    public function setMode(?string $mode): void
    {
        $this->forcedMode = $mode;
        $this->cachedMode = $mode;
    }

    public function getModes()
    {
        try {
            return Mode::orderBy('id')->get();
        } catch (Throwable $e) {
            return collect();
        }
    }

    /**
     * Switch the active UI mode. Does NOT affect cron_enabled flags.
     */
    public function switchMode(string $modeName): bool
    {
        try {
            Mode::query()->update(['is_active' => false]);
            Mode::where('name', $modeName)->update(['is_active' => true]);
            $this->cachedMode = $modeName;
            $this->forcedMode = null;

            return true;
        } catch (Throwable $e) {
            Log::error('ModeManager::switchMode failed', ['mode' => $modeName, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
