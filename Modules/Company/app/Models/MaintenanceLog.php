<?php

namespace Modules\Company\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Maintenance history, one row per event: down, time_changed, message_changed, up_manual, up_auto.
 * company_id NULL = the "Down all companies" switch. Written by the Companies page actions and the auto-up task.
 */
class MaintenanceLog extends Model
{
    protected $table = 'company_maintenance_events';

    protected $fillable = [
        'company_id', 'event', 'at', 'by_id', 'by_name', 'old_until', 'new_until',
        'old_message', 'new_message', 'duration_seconds',
    ];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'old_until' => 'datetime', 'new_until' => 'datetime'];
    }

    /** It was taken down. */
    public static function down(?int $companyId, $until, ?string $message, ?User $by): self
    {
        return static::record($companyId, 'down', $by, ['new_until' => $until, 'new_message' => $message]);
    }

    /**
     * Auto up time and/or message changed while down: one row per thing that really changed (none when nothing did).
     */
    public static function changed(?int $companyId, $oldUntil, $newUntil, ?string $oldMessage, ?string $newMessage, ?User $by): void
    {
        if (static::sameTime($oldUntil, $newUntil) === false) {
            static::record($companyId, 'time_changed', $by, ['old_until' => $oldUntil, 'new_until' => $newUntil]);
        }
        if ((string) $oldMessage !== (string) $newMessage) {
            static::record($companyId, 'message_changed', $by, ['old_message' => $oldMessage, 'new_message' => $newMessage]);
        }
    }

    /** Brought up by hand. */
    public static function upManual(?int $companyId, ?User $by): self
    {
        return static::record($companyId, 'up_manual', $by, ['duration_seconds' => static::downFor($companyId)]);
    }

    /** Came back by itself: recorded at the planned time, even if the cleanup task noticed a little later. */
    public static function upAuto(?int $companyId, $plannedAt): self
    {
        $at = $plannedAt ? Carbon::parse($plannedAt) : now();

        return static::record($companyId, 'up_auto', null, ['duration_seconds' => static::downFor($companyId, $at)], $at);
    }

    /** True when the company's latest event is a down/change (so an "up" has not been recorded yet). */
    public static function isOpen(?int $companyId): bool
    {
        $last = static::scope($companyId)->orderByDesc('id')->value('event');

        return $last !== null && ! str_starts_with($last, 'up_');
    }

    private static function record(?int $companyId, string $event, ?User $by, array $data = [], $at = null): self
    {
        return static::create([
            'company_id' => $companyId,
            'event' => $event,
            'at' => $at ?? now(),
            'by_id' => $by?->id,
            'by_name' => $by?->name,
        ] + $data);
    }

    private static function scope(?int $companyId)
    {
        return static::query()->when($companyId === null, fn ($q) => $q->whereNull('company_id'), fn ($q) => $q->where('company_id', $companyId));
    }

    /** Seconds since the latest "down" event of this scope (null when there is none). */
    private static function downFor(?int $companyId, $until = null): ?int
    {
        $down = static::scope($companyId)->where('event', 'down')->orderByDesc('id')->value('at');

        return $down ? (int) max(0, Carbon::parse($down)->diffInSeconds($until ?? now(), false)) : null;
    }

    /** null when both are empty, otherwise whether they are the same moment. */
    private static function sameTime($a, $b): ?bool
    {
        if (! $a && ! $b) {
            return null;
        }
        if (! $a || ! $b) {
            return false;
        }

        return Carbon::parse($a)->equalTo(Carbon::parse($b));
    }
}
