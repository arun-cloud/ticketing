<?php

/*
|--------------------------------------------------------------------------
| License protection
|--------------------------------------------------------------------------
|
| This app runs on the client's server. These settings drive the signed
| license gate that keeps the vendor's rights enforceable. Nothing here is
| a secret: the PRIVATE signing key lives only in the vendor tool, never on
| the client server. The app only ever VERIFIES, using the public key that
| is embedded in code (App\Modules\Licensing\Support\PublicKey), not here,
| so editing this file cannot swap the key.
|
| The gate DISABLES the app; it never deletes data or files. A read-only
| data export stays reachable while locked.
|
*/

return [

    // Short product slug the license is bound to. A license issued for a
    // different product is rejected.
    'product' => env('LICENSE_PRODUCT', 'ticketing'),

    // Master switch. In local/testing we leave the gate off so the app and
    // the test suite run without a license. Production ships with it ON.
    'enforce' => (bool) env('LICENSE_ENFORCE', false),

    // The host the license must be bound to. When empty we fall back to the
    // host of APP_URL / the incoming request.
    'domain' => env('LICENSE_DOMAIN', null),

    // Default grace window (days) used when the license itself does not set
    // one. During grace the app keeps working and only warns admins.
    'grace_days' => (int) env('LICENSE_GRACE_DAYS', 0),

    // Optional pull channel: a small signed status.json the app reads daily
    // from static hosting (e.g. GitHub Pages). Empty disables this channel.
    // If it cannot be reached the app keeps running; it only reacts to a
    // signed "locked" status, never to a failed request.
    'status_url' => env('LICENSE_STATUS_URL', null),

    // Where the license key copies live on disk. The app keeps several
    // copies (file + database + cache) and heals any that are removed or
    // edited, so deleting one gains nothing.
    'storage_path' => storage_path('app/license'),

    // Second, independent copy directory (see LicenseStore). One wipe should
    // not take both.
    'mirror_path' => base_path('bootstrap/cache/.license'),

    // Signed integrity manifest (list of file hashes for the license code).
    // Produced by the vendor tool and shipped read-only. When present the
    // app checks itself against it and fails closed (locked, never deleted)
    // on a mismatch.
    'manifest_path' => base_path('license.manifest'),

    // HTTP timeout (seconds) for the daily remote status pull. Kept short so
    // a slow network never stalls the scheduled job.
    'remote_timeout' => (int) env('LICENSE_REMOTE_TIMEOUT', 8),
];
