<?php

namespace App\Console\Commands;

use App\Support\ReverbProcess;
use App\Support\ReverbSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Settings\Models\AppSetting;

/**
 * Every minute (scheduler): if the Reverb socket server stopped, start it again.
 *
 * Cheap on purpose: when the server answers it is one local GET /up (1 s connect timeout) and nothing else. It never touches
 * a running server, starts at most once per 2 minutes, and gives up after 5 failed starts in a row (the Start button in
 * Settings still works). Switch: Settings > Live updates > "Start automatically" (reverb_auto_start, on by default).
 */
class ReverbEnsure extends Command
{
    public const LOCK_KEY = 'reverb.autostart.lock';

    public const FAILS_KEY = 'reverb.autostart.fails';

    public const MAX_FAILS = 5;

    protected $signature = 'reverb:ensure';

    protected $description = 'Start the Reverb socket server again if it is not answering';

    public function handle(): int
    {
        if (! AppSetting::realtimeAvailable() || ! ReverbSettings::autoStart()) {
            return self::SUCCESS;
        }

        if (ReverbSettings::test()['ok']) {
            Cache::forget('rt.down');
            Cache::forget(self::FAILS_KEY);

            return self::SUCCESS;
        }

        $fails = (int) Cache::get(self::FAILS_KEY, 0);
        if ($fails >= self::MAX_FAILS || ! Cache::add(self::LOCK_KEY, 1, 120)) {
            return self::SUCCESS;
        }

        $result = ReverbProcess::start();
        if ($result['ok']) {
            Cache::forget(self::FAILS_KEY);
            Cache::forget('rt.down');
            Log::channel(config('logging.default'))->info('Reverb auto-start: socket server started again.');
            $this->info($result['message']);

            return self::SUCCESS;
        }

        Cache::put(self::FAILS_KEY, $fails + 1, 3600);
        Log::warning('Reverb auto-start failed ('.($fails + 1).'/'.self::MAX_FAILS.'): '.$result['message']);
        $this->warn($result['message']);

        return self::SUCCESS;
    }
}
