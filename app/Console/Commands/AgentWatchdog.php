<?php

namespace App\Console\Commands;

use App\Support\AgentWatchdog as Watchdog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Company\Services\CurrentCompany;

/**
 * Every minute: while the SyncCare Agent is ON (Settings > General) in at least one active company, check system and security
 * health and send the alert nobody sent yet. The checks are server-wide, so the run happens once, not once per company.
 */
class AgentWatchdog extends Command
{
    protected $signature = 'agent:watchdog {--dry-run : List the problems without sending anything}';

    protected $description = 'The SyncCare Agent checks system / security health and sends alerts that were not sent yet';

    public function handle(): int
    {
        if (! $this->option('dry-run') && ! Cache::add('agent_watchdog_tick', 1, 50)) {
            return self::SUCCESS; // the scheduler may call this once per company tick
        }

        $companyId = null;
        foreach (DB::table('companies')->whereNull('deleted_at')->where('is_active', true)->orderBy('id')->pluck('id') as $id) {
            if (app(CurrentCompany::class)->runAs((int) $id, fn () => Watchdog::enabled())) {
                $companyId = (int) $id;
                break;
            }
        }
        if ($companyId === null) {
            $this->info('The agent is off for every company: nothing to do.');

            return self::SUCCESS;
        }

        return app(CurrentCompany::class)->runAs($companyId, function () {
            if ($this->option('dry-run')) {
                $issues = Watchdog::issues();
                foreach ($issues as $i) {
                    $this->line("[{$i['severity']}] {$i['title']} - {$i['detail']}");
                }
                $this->info(count($issues).' problem(s) found.');

                return self::SUCCESS;
            }
            $n = Watchdog::run();
            $this->info("{$n} alert(s) sent.");

            return self::SUCCESS;
        });
    }
}
