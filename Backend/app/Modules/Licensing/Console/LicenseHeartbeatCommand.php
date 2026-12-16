<?php

namespace App\Modules\Licensing\Console;

use App\Modules\Licensing\LicenseService;
use App\Modules\Licensing\Services\ClockGuard;
use App\Modules\Licensing\Services\RemoteStatus;
use Illuminate\Console\Command;

/**
 * `php artisan license:heartbeat` — scheduled daily. Pulls the signed remote
 * status (if a status URL is configured), advances the clock high-water-mark,
 * and refreshes the cached evaluation. Never blocks a web request: all live
 * network work happens here, in the background.
 *
 * Schedule it in routes/console.php or the server cron:
 *   * * * * * php /path/artisan schedule:run   (then Schedule::command daily)
 */
class LicenseHeartbeatCommand extends Command
{
    protected $signature = 'license:heartbeat';

    protected $description = 'Refresh license state from the remote status channel';

    public function handle(LicenseService $service, RemoteStatus $remote, ClockGuard $clock): int
    {
        $token = $service->token();
        if ($token === null) {
            $this->warn('No license installed; nothing to refresh.');

            return self::SUCCESS;
        }

        $clock->touch();
        $remote->pull($token->licenseId());
        $service->flush();

        $status = $service->status();
        $this->line('Heartbeat done. State: ' . strtoupper($status->state));

        return self::SUCCESS;
    }
}
