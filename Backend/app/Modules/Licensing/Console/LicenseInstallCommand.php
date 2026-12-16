<?php

namespace App\Modules\Licensing\Console;

use App\Modules\Licensing\LicenseService;
use Illuminate\Console\Command;

/**
 * `php artisan license:install "<key>"` — activate (or renew) the app with a
 * license key string issued by the vendor tool. Verifies the signature before
 * storing it into every copy. Admins can also paste the key in the UI; this
 * command is the server-side equivalent.
 */
class LicenseInstallCommand extends Command
{
    protected $signature = 'license:install {key? : The signed license key string} {--file= : Read the key from a file}';

    protected $description = 'Install or renew the license key';

    public function handle(LicenseService $service): int
    {
        $key = (string) $this->argument('key');

        if ($this->option('file')) {
            $path = (string) $this->option('file');
            if (! is_file($path)) {
                $this->error("File not found: {$path}");

                return self::FAILURE;
            }
            $key = (string) file_get_contents($path);
        }

        $key = trim($key);
        if ($key === '') {
            $key = (string) $this->ask('Paste the license key');
        }

        try {
            $token = $service->install($key);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('License installed for ' . ($token->customer() ?: $token->licenseId()) . '.');
        $this->line($token->isPermanent()
            ? 'Validity: PERMANENT'
            : 'Expires: ' . ($token->expiresAt()?->toDayDateTimeString() ?? '-'));
        $this->newLine();
        $this->line('Run  php artisan license:status  to confirm.');

        return self::SUCCESS;
    }
}
