<?php

namespace App\Services;

use App\Models\CourseCatalog;
use Illuminate\Support\Str;

class ChunkingService
{
    /**
     * Maximum tokens per chunk. Soft limit — if a single course exceeds this,
     * it becomes its own chunk anyway.
     */
    private int $maxChunkTokens;

    /**
     * Rough ratio: 1 token ≈ 4 characters in English text.
     */
    private const CHARS_PER_TOKEN = 4;

    public function __construct()
    {
        $this->maxChunkTokens = (int) config('chatbot.max_chunk_tokens', 800);
    }

    /**
     * Chunk all course catalog records into embeddable chunks.
     *
     * Strategy:
     * 1. Group courses by program_name, year, semester
     * 2. For each group, build a combined text block
     * 3. If the block exceeds max_chunk_tokens, split into individual courses
     * 4. If an individual course still exceeds the limit, split by course fields
     *
     * @return array<int, array{chunk_text: string, title: string, source_type: string, source_id: string|null, metadata: array}>
     */
    public function chunkAll(): array
    {
        $rows = CourseCatalog::query()
            ->select([
                'code',
                'title',
                'credit_hours',
                'program_name',
                'year',
                'semester',
                'wp_program_slug',
                'wp_post_id',
            ])
            ->orderBy('program_name')
            ->orderBy('year')
            ->orderBy('semester')
            ->orderBy('code')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Group by program + year + semester
        $groups = [];
        foreach ($rows as $row) {
            $key = $row->program_name . '|' . ($row->year ?? '0') . '|' . ($row->semester ?? '0');
            $groups[$key][] = $row;
        }

        $chunks = [];

        foreach ($groups as $groupKey => $groupRows) {
            [$programName, $year, $semester] = explode('|', $groupKey);

            // Try building a combined chunk first
            $combined = $this->buildGroupText($programName, $year, $semester, $groupRows);
            $estimatedTokens = $this->estimateTokens($combined);

            if ($estimatedTokens <= $this->maxChunkTokens) {
                // Combined chunk fits within limit
                $chunks[] = $this->makeChunk(
                    chunkText: $combined,
                    title: $programName . ' — Year ' . $year . ', Semester ' . $semester,
                    sourceType: 'wp_program',
                    sourceId: (string) ($groupRows[0]->wp_post_id ?? ''),
                    metadata: [
                        'program_name' => $programName,
                        'year' => $year !== '0' ? (int) $year : null,
                        'semester' => $semester !== '0' ? (int) $semester : null,
                        'course_count' => count($groupRows),
                    ]
                );
            } else {
                // Split into individual course chunks
                foreach ($groupRows as $row) {
                    $courseText = $this->buildCourseText($row);
                    $chunks[] = $this->makeChunk(
                        chunkText: $courseText,
                        title: $row->code . ' — ' . ($row->title ?? ''),
                        sourceType: 'wp_program',
                        sourceId: (string) ($row->wp_post_id ?? ''),
                        metadata: [
                            'program_name' => $row->program_name,
                            'code' => $row->code,
                            'year' => $row->year,
                            'semester' => $row->semester,
                            'credit_hours' => $row->credit_hours,
                        ]
                    );
                }
            }
        }

        return $chunks;
    }

    /**
     * Build a combined text block for a group of courses in one program/year/semester.
     */
    private function buildGroupText(string $programName, string $year, string $semester, iterable $rows): string
    {
        $lines = [];
        $lines[] = "Program: {$programName}";

        if ($year !== '0') {
            $lines[] = "Year: {$year}";
        }
        if ($semester !== '0') {
            $lines[] = "Semester: {$semester}";
        }

        $lines[] = '';

        foreach ($rows as $row) {
            $code = trim((string) ($row->code ?? ''));
            $title = trim((string) ($row->title ?? ''));
            $credits = trim((string) ($row->credit_hours ?? ''));

            $courseLine = $code;
            if ($title !== '') {
                $courseLine .= ' — ' . $title;
            }
            if ($credits !== '') {
                $courseLine .= ' (' . $credits . ' credit hours)';
            }

            $lines[] = $courseLine;
        }

        return implode("\n", $lines);
    }

    /**
     * Build a text block for a single course.
     */
    private function buildCourseText($row): string
    {
        $lines = [];

        $code = trim((string) ($row->code ?? ''));
        $title = trim((string) ($row->title ?? ''));
        $program = trim((string) ($row->program_name ?? ''));
        $credits = trim((string) ($row->credit_hours ?? ''));

        $lines[] = "Program: {$program}";
        $lines[] = "Course Code: {$code}";

        if ($title !== '') {
            $lines[] = "Title: {$title}";
        }
        if ($credits !== '') {
            $lines[] = "Credit Hours: {$credits}";
        }
        if ($row->year !== null) {
            $lines[] = "Year: {$row->year}";
        }
        if ($row->semester !== null) {
            $lines[] = "Semester: {$row->semester}";
        }

        return implode("\n", $lines);
    }

    /**
     * Estimate token count from character length.
     * 1 token ≈ 4 characters for English text (rough heuristic).
     */
    private function estimateTokens(string $text): int
    {
        $length = strlen($text);

        return (int) ceil($length / self::CHARS_PER_TOKEN);
    }

    /**
     * Helper to build a chunk array with metadata.
     */
    private function makeChunk(
        string $chunkText,
        string $title,
        string $sourceType,
        ?string $sourceId,
        array $metadata
    ): array {
        return [
            'chunk_text' => $chunkText,
            'title' => $title,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'metadata' => $metadata,
        ];
    }
}
