// Shared by the bell and the notifications page: one icon per event, and the groups used by the filter.
export const ICONS = {
    cron_failed: 'bi-exclamation-octagon text-danger', sync_result: 'bi-arrow-repeat text-warning', shopify_version: 'bi-shop text-info',
    system: 'bi-cone-striped text-warning', login_locked: 'bi-shield-lock text-danger', login_blocked: 'bi-slash-circle text-danger', login_failed: 'bi-shield-exclamation text-warning',
    db_changes: 'bi-database-gear text-warning', db_error: 'bi-database-x text-danger', backup: 'bi-hdd text-warning',
    api_failed: 'bi-plug text-danger', queue_failed: 'bi-stack text-danger', user_changes: 'bi-person-gear text-info',
    pin_failed: 'bi-key text-danger', '2fa_required': 'bi-shield-lock text-primary', new_login: 'bi-person-exclamation text-warning', security_scan: 'bi-bug text-danger', custom: 'bi-megaphone text-primary',
};
export const notificationIcon = (e) => ICONS[e] ?? 'bi-bell text-secondary';

export function ago(iso) {
    const s = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
    if (s < 60) return 'just now';
    if (s < 3600) return Math.floor(s / 60) + ' min ago';
    if (s < 86400) return Math.floor(s / 3600) + ' h ago';
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
}
