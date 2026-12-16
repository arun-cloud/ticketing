<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\SpreadsheetReader;
use App\Services\StudentImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Bulk student upload from the admin panel: template → preview (nothing saved) → run in small
 * batches. Creating accounts hashes a password per student, which is too slow for one web request
 * at this scale, so the client calls `run` repeatedly and shows progress; no queue worker is needed.
 * The validated rows wait in private storage (they hold national IDs) and are deleted when finished.
 */
class StudentImportController extends Controller
{
    private const BATCH_SIZE = 50;
    private const DIRECTORY = 'student-imports';

    public function template()
    {
        $sample = ['20240001', 'Omar Ali', 'عمر علي', 'omar@example.com', '1012345678', 'male', '2005-01-31', '0500000000', 'Saudi', 'Medicine', 'Active'];
        $csv = "\u{FEFF}" . implode(',', StudentImportService::COLUMNS) . "\n" . implode(',', $sample) . "\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="students-template.csv"',
        ]);
    }

    public function preview(Request $request, SpreadsheetReader $reader, StudentImportService $imports)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:20480'],
        ]);

        $file = $request->file('file');
        try {
            $rows = $reader->read($file->getRealPath(), $file->getClientOriginalExtension());
        } catch (\RuntimeException) {
            return $this->fileError('The file could not be read. Upload an Excel (.xlsx) or CSV file.');
        }

        if ($rows === []) {
            return $this->fileError('The file has no student rows.');
        }
        if (count($rows) > StudentImportService::MAX_ROWS) {
            return $this->fileError('A single upload can include up to ' . StudentImportService::MAX_ROWS . ' students.');
        }

        $this->deleteAbandonedImports();

        $summary = $imports->preview($rows);
        $token = null;
        if ($summary['missingColumns'] === [] && $summary['create'] + $summary['update'] > 0) {
            $token = (string) Str::uuid();
            Storage::disk('local')->put($this->path($token), json_encode([
                'userId' => $request->user()->id,
                'rows' => $summary['validRows'],
            ], JSON_UNESCAPED_UNICODE));
        }
        unset($summary['validRows']);

        return response()->json($summary + ['token' => $token]);
    }

    /** POST …/import/{token}/run  Body: offset. Saves one batch and reports progress. */
    public function run(Request $request, string $token, StudentImportService $imports)
    {
        $data = $request->validate(['offset' => ['required', 'integer', 'min:0']]);

        $disk = Storage::disk('local');
        $path = $this->path($token);
        $stored = Str::isUuid($token) && $disk->exists($path) ? json_decode((string) $disk->get($path), true) : null;

        if (!$stored || (int) $stored['userId'] !== (int) $request->user()->id) {
            return response()->json(['message' => 'This upload has expired. Please upload the file again.'], 404);
        }

        $total = count($stored['rows']);
        $batch = array_slice($stored['rows'], (int) $data['offset'], self::BATCH_SIZE, true);
        $result = $imports->saveRows($batch);

        $next = (int) $data['offset'] + count($batch);
        $done = $next >= $total;
        if ($done) {
            $disk->delete($path);
            app(AuditLogService::class)->record(
                $request->user(),
                'STUDENTS_IMPORTED',
                'user',
                'bulk',
                'Student bulk upload',
                "Bulk student upload finished ({$total} rows).",
                ['rows' => $total],
                $request
            );
        }

        return response()->json($result + ['total' => $total, 'nextOffset' => $next, 'done' => $done]);
    }

    private function fileError(string $message)
    {
        return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
    }

    private function path(string $token): string
    {
        return self::DIRECTORY . '/' . $token . '.json';
    }

    /** Uploads previewed but never run must not leave national IDs lying around. */
    private function deleteAbandonedImports(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIRECTORY) as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }
}
