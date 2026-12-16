<?php

use App\Modules\Licensing\LicenseServiceProvider;
use App\Providers\AppServiceProvider;
use Maatwebsite\Excel\ExcelServiceProvider;

return [
    AppServiceProvider::class,
    ExcelServiceProvider::class,
    LicenseServiceProvider::class,
];
