<?php

namespace App\Modules\Licensing\Console;

use App\Modules\Licensing\LicenseService;
use App\Modules\Licensing\LicenseStatus;
use App\Modules\Licensing\Services\IntegrityCheck;
use App\Modules\Licensing\Services\RemoteStatus;
use App\Modules\Licensing\Services\TamperLog;
use Illuminate\Console\Command;

/**
 * `php artisan license:status` — health check to run on the server. Shows the
 * customer, licensed hosts, PERMANENT or the days remaining, features, the
 * live state, vendor lock, code integrity and the evidence-log chain.
 * Exit code 0 when the app may run, 1 otherwise (usable in monitoring).
 */
class LicenseStatusCommand extends Command
{
    protected $signature = 'license:status {--json : Output machine-readable JSON} {--events : Show recent license events}';

    protected $description = 'Show the license: remaining time or permanent, live state and integrity';

    public function handle(LicenseService $service, RemoteStatus $remote, IntegrityCheck $integrity, TamperLog $log): int
    {
        $status = $service->status();
        $token = $status->token;
        $lock = $token ? $remote->lockState($token->licenseId()) : ['locked' => false, 'channel' => null, 'at' => null];
        $files = $integrity->verify();
        $chain = $log->verifyChain();

        if ($this->option('json')) {
            $this->line((string) json_encode($status->toArray() + [
                'host' => $status->details['host'] ?? null,
                'lock' => $lock,
                'integrity' => $files,
                'evidenceChain' => $chain,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $status->allowed() ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('  <options=bold>LICENSE STATUS</>');
        $this->line('  ' . str_repeat('-', 56));

        if ($token === null) {
            $this->row('License', '<fg=red>none installed</>');
            $this->line('  Install one with:  php artisan license:install --file=license.key');
        } else {
            $this->row('Customer', $token->customer() ?: '-');
            $this->row('License ID', $token->licenseId());
            $this->row('Hosts', implode(', ', $token->domains()) ?: '(unbound)');
            $this->row('Features', implode(', ', $token->features()) ?: '(all)');
            $this->row('Issued', $token->issuedAt()?->toDayDateTimeString() ?? '-');

            if ($token->isPermanent()) {
                $this->row('Validity', '<fg=green>PERMANENT</> (no expiry)');
            } else {
                $days = $status->daysRemaining ?? 0;
                $remaining = $days > 0 ? "{$days} day(s) remaining" : ($days === 0 ? 'expires today' : abs($days) . ' day(s) ago');
                $this->row('Expires', ($token->expiresAt()?->toDayDateTimeString() ?? '-') . "  ({$remaining})");
            }

            $this->row('Vendor lock', $lock['locked'] ? "<fg=red>LOCKED</> via {$lock['channel']} ({$lock['at']})" : 'none');
        }

        $this->row('This host', (string) ($status->details['host'] ?? '-'));
        $this->row('Integrity', match ($files['state']) {
            IntegrityCheck::OK => "<fg=green>ok</> ({$files['files']} files)",
            IntegrityCheck::MISSING => 'no manifest' . ($token?->manifestRequired() ? ' <fg=red>(required)</>' : ''),
            IntegrityCheck::MISMATCH => "<fg=red>MODIFIED</> {$files['file']}",
            default => '<fg=red>manifest invalid</>',
        });
        $this->row('Evidence log', $chain['intact']
            ? "<fg=green>intact</> ({$chain['events']} events)"
            : "<fg=red>BROKEN</> at event #{$chain['brokenAt']}");
        $this->row('Enforcement', $status->enforced ? 'ON' : 'OFF (local/testing only)');

        $color = match ($status->state) {
            LicenseStatus::VALID => 'green',
            LicenseStatus::GRACE => 'yellow',
            default => 'red',
        };
        $this->line('  ' . str_repeat('-', 56));
        $this->line(sprintf('  %-14s <fg=%s;options=bold>%s</>', 'State', $color, strtoupper($status->state)));
        if ($status->reason) {
            $this->line(sprintf('  %-14s %s', '', $status->reason));
        }

        if ($this->option('events')) {
            $this->newLine();
            $this->line('  <options=bold>Recent events</>');
            foreach ($log->recent(15) as $e) {
                $this->line(sprintf('  %s  %-18s %s', $e['at'], $e['type'], json_encode($e['detail'], JSON_UNESCAPED_SLASHES)));
            }
        }
        $this->newLine();

        return $status->allowed() ? self::SUCCESS : self::FAILURE;
    }

    private function row(string $label, string $value): void
    {
        $this->line(sprintf('  %-14s %s', $label, $value));
    }
}
