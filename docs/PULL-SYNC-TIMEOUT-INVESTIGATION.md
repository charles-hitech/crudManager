# ERPLY Pull-Sync Timeout — Investigation Notes

**Status:** Open — root cause of the timeout is confirmed; a follow-up question (why the `sync_from_date` / `sync_state` filter isn't taking effect) is mid-diagnosis.
**Nothing in the codebase has been changed.** Everything below came from reading the code and the local logs.

## The original symptom

Calling the ERPLY pull endpoint (`type=invoice`) appears to hang and never completes.

## Root cause: no date filter on first sync → full history pull → PHP timeout

`PullSyncController::fetch()` (`Modules/SyncCore/app/Http/Controllers/PullSyncController.php`) sets:

```php
set_time_limit(120);
```

For `type=invoice`, it calls `SalesSync::fetchFromErply()`, which loops through ERPLY's `getSalesDocuments` 30 records per page via `fetchAllPages()`:

```php
do {
    $params['pageNo'] = $page;
    $batch = $this->erply->getSalesDocuments($params);
    $all = array_merge($all, $batch);
    $page++;
} while (count($batch) >= 30);
```

It only narrows this with a `changedSince` param if `applyChangedSince()` finds either a Settings `sync_from_date` value or an existing `sync_state.last_sync_at`. With neither set (a first-ever sync), there's no date filter at all — it walks the *entire* ERPLY sales history, ~1–2 seconds per page.

**Confirmed live in `storage/logs/laravel.log`:** hundreds of consecutive `getSalesDocuments — HTTP 200` calls, then:

```
Maximum execution time of 120 seconds exceeded
... vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php:2524
```

Because all pages are only saved to the DB *after* the full loop finishes, a mid-loop kill throws away everything fetched — so every retry restarts from page 1 and hits the same wall. That's why it looks permanently stuck rather than just slow.

## Side investigation: "connection actively refused" DB errors

While the above was running, `storage/logs/laravel.log` also showed intermittent:

```
SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it
```

Traced this to Laragon itself, not the app or the database:

- `D:\laragon\bin\laragon\laragon.log` logged `Graceful shutdown failed!!! Did you change the root's password? — trying to force it shutdown...` at the **exact same timestamps** (accounting for the UTC vs. Sydney local offset) as the app's connection-refused errors.
- `D:\laragon\data\mysql\mysqld.log` confirmed MySQL was force-killed rather than stopped cleanly (`InnoDB: Database was not shutdown normally!` → crash recovery on every subsequent boot).
- Cause: Laragon's internally stored root password (used to issue a clean `mysqladmin shutdown`) doesn't match the actual MySQL root password, so the graceful stop fails auth and Laragon force-kills the process instead — which briefly takes MySQL offline mid-restart.
- Both restarts happened *while a sync was actively running*, well before the 120s PHP timeout would have fired — consistent with someone restarting Laragon/MySQL mid-sync to try to unstick it, which doesn't stop the running PHP process but does briefly kill the DB connection.

**Conclusion:** the database itself is healthy. This was a one-off caused by a Laragon restart, not a real DB problem — confirmed further by normal login/logout working fine.
**Suggested (not yet applied) fix:** re-enter the correct root password in Laragon's MySQL settings so future stops are clean.

## Current thread: the date filter still isn't kicking in

Two attempts to narrow the pull by date, so far without confirmed effect:

1. **Settings → "Sync Invoices From" (`sync_from_date`).** Existing UI field (`Modules/Settings/resources/views/index.blade.php`), feeds `SalesSync::applyChangedSince()`. Set, but the timeout persisted.
   - Flagged a possible related bug: `SalesSync::loadSettings()` reads the `settings` table **without** scoping by `mode`, unlike every other settings read in the app (`SettingsController::index/save` both filter `where('mode', $mode)`). If more than one mode exists, this could silently read the wrong mode's (blank) value. Not yet confirmed as the actual cause here since the active mode is `demo` (the schema default).

2. **Directly editing `sync_state.last_sync_at`** for the `invoice` / `order` rows. Still timed out. The exact query this endpoint relies on is:

   ```php
   $lastSyncAt = DB::table('sync_state')
       ->where('entity_type', 'invoice')
       ->where('direction', 'erply_pull')
       ->where('mode', $mode)
       ->value('last_sync_at');
   ```

   All three columns (`entity_type`, `direction`, `mode`) have to match the edited row exactly, or this returns `null` and no filter is applied. Also worth noting: this combined invoice+order fetch only ever reads the `entity_type = 'invoice'` row — the `order` row's `last_sync_at` isn't consulted here at all.

### Next diagnostic step (not yet run)

The code already has a built-in debug hook — no code change needed:

```php
// SalesSync::fetchFromErply(), line ~156
if ($debug == 3) dd($mode, $lastSyncAt);
```

Two routes reach this same method with different auth, discovered while working out how to trigger it:

| Route | Auth | Use |
|---|---|---|
| `GET/POST /api/pull-sync/fetch` | Logged-in browser session (`auth` middleware) | Manual testing from the UI |
| `GET /v1/erply/pull` | `access_key` query param checked against `.env`'s `CRON_ACCESS_KEY` (`cron.key` middleware, `app/Http/Middleware/VerifyCronApiKey.php`) | Actual cron job calls |

To see exactly what the code is reading right now, hit whichever route matches how this is actually invoked, e.g.:

```
http://localhost:8000/v1/erply/pull?access_key=123456&type=invoice&debug=3
```

This halts execution and dumps the real `$mode` and `$lastSyncAt` values — settling definitively whether the edited `sync_state` row is being found at all, or whether it's found correctly and the problem is actually that ERPLY isn't honoring the `changedSince` parameter as expected.

## What we're exploring right now

Waiting on that `debug=3` dump to tell us which of these it is:

- **(a)** the `sync_state` row doesn't match on `entity_type` / `direction` / `mode` → `lastSyncAt` comes back `null` → no filter is being sent to ERPLY at all (same failure mode as before, just via a different setting), or
- **(b)** `lastSyncAt` comes back correct, but ERPLY is still returning the full history regardless — meaning the `changedSince` parameter itself isn't having the effect the code assumes, which would need a different fix on the ERPLY request side.

No code has been changed while chasing this — everything above is read-only investigation.
