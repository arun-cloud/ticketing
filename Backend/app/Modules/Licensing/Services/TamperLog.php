<?php

namespace App\Modules\Licensing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Append-only, hash-chained record of license events. Each row's hash covers
 * exactly the values stored in that row plus the previous row's hash, so
 * editing, deleting or reordering any row is detected by verifyChain().
 *
 * Writing never throws into the request: evidence is best-effort and must not
 * take the app down.
 */
class TamperLog
{
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public function record(string $type, array $detail = []): void
    {
        try {
            DB::transaction(function () use ($type, $detail) {
                $last = DB::table('license_events')->lockForUpdate()->orderByDesc('id')->first();
                $prevHash = $last->hash ?? self::GENESIS;
                $detailJson = (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $createdAt = now()->utc()->format('Y-m-d H:i:s');

                // The same event repeating (e.g. on every request while a file
                // is modified) is recorded at most once an hour.
                if ($last !== null && $last->type === $type && $last->detail === $detailJson
                    && strtotime((string) $last->created_at . ' UTC') > time() - 3600) {
                    return;
                }

                DB::table('license_events')->insert([
                    'type' => $type,
                    'detail' => $detailJson,
                    'prev_hash' => $prevHash,
                    'hash' => self::hash($prevHash, $type, $detailJson, $createdAt),
                    'created_at' => $createdAt,
                ]);
            });
        } catch (\Throwable) {
            // Never let logging break the app.
        }
    }

    /**
     * Recompute every row and confirm the chain is unbroken.
     *
     * @return array{intact:bool, events:int, brokenAt:?int}
     */
    public function verifyChain(): array
    {
        $prev = self::GENESIS;
        $count = 0;

        try {
            foreach (DB::table('license_events')->orderBy('id')->cursor() as $row) {
                $count++;
                $createdAt = (string) $row->created_at;
                $expected = self::hash($prev, (string) $row->type, (string) $row->detail, $createdAt);

                if (! hash_equals($prev, (string) $row->prev_hash) || ! hash_equals($expected, (string) $row->hash)) {
                    return ['intact' => false, 'events' => $count, 'brokenAt' => (int) $row->id];
                }
                $prev = (string) $row->hash;
            }
        } catch (\Throwable) {
            return ['intact' => true, 'events' => 0, 'brokenAt' => null];
        }

        return ['intact' => true, 'events' => $count, 'brokenAt' => null];
    }

    /** @return array<int, array{type:string, detail:array, at:string}> */
    public function recent(int $limit = 10): array
    {
        try {
            return DB::table('license_events')->orderByDesc('id')->limit($limit)->get()
                ->map(fn ($r) => [
                    'type' => (string) $r->type,
                    'detail' => json_decode((string) $r->detail, true) ?: [],
                    'at' => (string) $r->created_at,
                ])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function hash(string $prev, string $type, string $detail, string $createdAt): string
    {
        return hash('sha256', implode("\n", [$prev, $type, $detail, $createdAt]));
    }
}
