<?php

namespace App\Console\Commands;

use App\Services\SpreadsheetReader;
use App\Services\StudentImportService;
use Illuminate\Console\Command;

class ImportStudents extends Command
{
    protected $signature = 'students:import {file : Path to the Excel (.xlsx) or CSV file containing student data}';

    protected $description = 'Import students from an Excel or CSV file (same rules as the admin bulk upload)';

    public function handle(SpreadsheetReader $reader, StudentImportService $imports): int
    {
        $filePath = (string) $this->argument('file');

        if (!file_exists($filePath)) {
            $this->error("File not found: {$filePath}");

            return self::FAILURE;
        }

        $rows = $reader->read($filePath, pathinfo($filePath, PATHINFO_EXTENSION));
        $summary = $imports->preview($rows);
        if ($summary['missingColumns'] !== []) {
            $this->error('Missing columns: ' . implode(', ', $summary['missingColumns']));

            return self::FAILURE;
        }

        $result = $imports->import($rows);

        $this->table(['Status', 'Count'], [
            ['Created', $result['created']],
            ['Updated', $result['updated']],
            ['Errors', count($result['errors'])],
        ]);
        foreach ($result['errors'] as $error) {
            $this->line("Row {$error['row']}: {$error['message']}");
        }

        return self::SUCCESS;
    }
}
