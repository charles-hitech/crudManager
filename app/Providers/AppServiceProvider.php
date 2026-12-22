<?php

namespace App\Providers;

use App\Support\Modules\ModuleRegistry;
use App\Support\OpsAlerts;
use App\Support\RequestLimits;
use App\Support\ReverbSettings;
use App\View\Composers\SidebarComposer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Modules\Company\Models\Company;
use Modules\Company\Models\MaintenanceLog;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Settings\Models\AppSetting;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class, fn () => new ModuleRegistry(
            base_path('Modules'),
            base_path('modules_statuses.json'),
        ));

        // Every enabled module (modules_statuses.json) registers its own Modules\<Name>\Providers\<Name>ServiceProvider.
        $registry = $this->app->make(ModuleRegistry::class);
        foreach ($registry->enabled() as $name) {
            if (class_exists($provider = $registry->providerClass($name))) {
                $this->app->register($provider);
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.app', SidebarComposer::class);

        // Failed queue jobs piling up -> push alert (OpsAlerts throttles it).
        Queue::failing(fn () => OpsAlerts::failedJobs());

        // Behind Cloudflare / a reverse proxy the app can see plain http. If APP_URL is https, always
        // generate https URLs and redirects so the browser never gets a blocked mixed-content redirect.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Reverb connection saved in Settings > General (database) overrides the .env values. Never fatal.
        try {
            ReverbSettings::apply();
        } catch (\Throwable) {
        }

        $this->guardWritesWhenCompanyDown();
        $this->registerRequestLimiters();
    }

    /** Incoming request limits: named limiters whose per-minute number is a super-admin setting (see RequestLimits). Counted per group + route + IP. */
    private function registerRequestLimiters(): void
    {
        foreach (array_keys(RequestLimits::GROUPS) as $name) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute(RequestLimits::limit($name))
                ->by($name.'|'.($request->route()?->uri() ?? '').'|'.$request->ip()));
        }
    }

    /**
     * Maintenance mode safety net: while a company (or everything) is down, no company-owned model
     * can be created, updated or deleted. This also stops a job that was already running when the
     * company was taken down. Company and AppSetting stay writable so it can be brought back up.
     */
    private function guardWritesWhenCompanyDown(): void
    {
        // The maintenance history itself must stay writable (it records the up/down changes).
        $exempt = [Company::class, AppSetting::class, MaintenanceLog::class];
        $owned = [];

        Event::listen(['eloquent.creating: *', 'eloquent.updating: *', 'eloquent.deleting: *'], function (string $event, array $payload) use ($exempt, &$owned) {
            $model = $payload[0] ?? null;
            if (! $model instanceof Model || in_array($model::class, $exempt, true)) {
                return;
            }

            $current = app(CurrentCompany::class);
            $uses = $owned[$model::class] ??= in_array(BelongsToCompany::class, class_uses_recursive($model), true);
            $hasColumn = array_key_exists('company_id', $model->getAttributes());
            if (! $uses && ! $hasColumn) {
                return;
            }

            $companyId = (int) ($model->getAttribute('company_id') ?: (($uses && $current->hasContext()) ? $current->id() : 0));
            if ($companyId > 0 && $current->isDown($companyId)) {
                throw new \RuntimeException('Company is down for maintenance: '.$current->downMessage($companyId));
            }
        });
    }
}
