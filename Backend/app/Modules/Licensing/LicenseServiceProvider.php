<?php

namespace App\Modules\Licensing;

use App\Modules\Licensing\Services\ClockGuard;
use App\Modules\Licensing\Services\IntegrityCheck;
use App\Modules\Licensing\Services\LicenseStore;
use App\Modules\Licensing\Services\RemoteStatus;
use App\Modules\Licensing\Services\TamperLog;
use App\Modules\Licensing\Support\KeyRing;
use Illuminate\Support\ServiceProvider;

class LicenseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(KeyRing::class, fn () => new KeyRing());
        $this->app->singleton(IntegrityCheck::class);
        $this->app->singleton(LicenseStore::class);
        $this->app->singleton(TamperLog::class);
        $this->app->singleton(RemoteStatus::class);
        $this->app->singleton(ClockGuard::class);
        $this->app->singleton(LicenseService::class);
    }

    public function boot(): void
    {
        $this->commands([
            \App\Modules\Licensing\Console\LicenseStatusCommand::class,
            \App\Modules\Licensing\Console\LicenseInstallCommand::class,
            \App\Modules\Licensing\Console\LicenseHeartbeatCommand::class,
        ]);
    }
}
