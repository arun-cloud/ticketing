<?php

namespace App\Services;

use App\Models\ContentChunk;
use App\Models\CourseCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ContextBuilder
{
    private EmbeddingService $embeddingService;

    /**
     * NOTE: Chatbot runtime MUST NOT depend on WordPress.
     * This builder uses local synced data: course_catalog (keyword fallback) or content_chunks (vector search).
     */
    public function __construct(?EmbeddingService $embeddingService = null)
    {
        $this->embeddingService = $embeddingService ?? app(EmbeddingService::class);
    }

    public function build(string $question): array
    {
        $ttl = (int) config('chatbot.cache_ttl_seconds');
        $cacheKey = 'chat_context:db:v2:' . md5($question);

        return Cache::remember($cacheKey, $ttl, function () use ($question) {
            // Route to vector search or keyword fallback based on feature flag
            $useVectorSearch = (bool) config('chatbot.use_vector_search', false);

            if ($useVectorSearch) {
                return $this->buildWithVectorSearch($question);
            }

            return $this->buildWithKeywordFallback($question);
        });
    }

    // ========================================================================
    //  Vector search path
    // ========================================================================

    /**
     * Keywords/phrases that indicate a "list/catalog all" request.
     * Used to fall back to a full course listing when vector search is empty.
     */
    private const CATALOG_KEYWORDS = [
        'available courses',
        'all courses',
        'list courses',
        'show courses',
        'what courses',
        'what programs',
        'available programs',
        'all programs',
        'list programs',
        'show programs',
        'what majors',
        'list of courses',
        'list of programs',
        'كافة المقررات',
        'جميع المقررات',
        'جميع البرامج',
        'كافة البرامج',
        'المقررات المتاحة',
        'البرامج المتاحة',
        'ما هي المقررات',
        'ما هي البرامج',
    ];

    private function buildWithVectorSearch(string $question): array
    {
        $maxChars = (int) config('chatbot.max_context_chars');
        $topK = (int) config('chatbot.vector_top_k', 15);
        $threshold = (float) config('chatbot.vector_similarity_threshold', 0.35);

        // 1. Embed the question
        $queryEmbedding = $this->embeddingService->embed($question);

        if ($queryEmbedding === []) {
            Log::warning('ContextBuilder: Empty query embedding, falling through');

            return ['context' => '', 'sources' => []];
        }

        // 2. Fetch all stored embeddings (brute-force cosine similarity — acceptable at current scale)
        $chunks = ContentChunk::query()
            ->select(['id', 'chunk_text', 'embedding', 'title', 'source_type', 'source_id', 'metadata'])
            ->whereNotNull('embedding')
            ->get();

        if ($chunks->isEmpty()) {
            Log::info('ContextBuilder: No embedded chunks found for vector search');

            return ['context' => '', 'sources' => []];
        }

        // 3. Compute cosine similarity for each chunk
        $scored = [];
        foreach ($chunks as $chunk) {
            $stored = $chunk->embedding;
            if (!is_array($stored) || count($stored) === 0) {
                continue;
            }

            $similarity = $this->cosineSimilarity($queryEmbedding, $stored);
            $scored[] = [
                'chunk' => $chunk,
                'similarity' => $similarity,
            ];
        }

        // 4. Sort by similarity descending, filter by threshold
        usort($scored, fn (array $a, array $b) => $b['similarity'] <=> $a['similarity']);

        // Log scores for tuning
        $topScores = array_map(fn ($s) => round($s['similarity'], 4), array_slice($scored, 0, $topK));


        $matched = array_filter($scored, fn ($s) => $s['similarity'] >= $threshold);

        if ($matched === []) {


            // Option C: Fall back to catalog listing for "list all" type questions
            if ($this->isCatalogQuery($question)) {
                return $this->buildFullCatalog();
            }

            return ['context' => '', 'sources' => []];
        }

        // 5. Build context from top-k chunks
        $topChunks = array_slice(array_values($matched), 0, $topK);

        $contextParts = [];
        $sources = [];
        $currentSize = 0;

        foreach ($topChunks as $item) {
            $chunk = $item['chunk'];
            $text = $chunk->chunk_text;
            $meta = is_array($chunk->metadata) ? $chunk->metadata : [];

            // Append source document download link to the chunk text
            // so OpenAI can reference it in the answer (e.g. "للتفاصيل، راجع المستند كاملاً")
            $downloadUrl = $meta['download_url'] ?? null;
            if ($downloadUrl !== null) {
                $text .= "\n\n[Source document: {$downloadUrl}]";
            }

            $textSize = strlen($text);
            if ($currentSize + $textSize > $maxChars) {
                break;
            }

            $contextParts[] = $text;

            $sources[] = [
                'title' => (string) ($chunk->title ?? ''),
                'url' => $downloadUrl,
                'type' => $chunk->source_type ?? 'program',
                'code' => $meta['code'] ?? '',
                'program_name' => $meta['program_name'] ?? '',
                'year' => $meta['year'] ?? null,
                'semester' => $meta['semester'] ?? null,
                'similarity' => round($item['similarity'], 4),
            ];

            $currentSize += $textSize;
        }



        return [
            'context' => implode("\n\n", $contextParts),
            'sources' => $sources,
        ];
    }

    /**
     * Detect if the question is asking for a broad catalog listing.
     */
    private function isCatalogQuery(string $question): bool
    {
        $normalized = mb_strtolower(trim($question));

        foreach (self::CATALOG_KEYWORDS as $keyword) {
            if (mb_strpos($normalized, mb_strtolower($keyword)) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a full catalog listing of all courses grouped by program.
     * Used as fallback when vector search is empty for "list all" questions.
     */
    private function buildFullCatalog(): array
    {
        $courses = CourseCatalog::query()
            ->select(['code', 'title', 'credit_hours', 'program_name', 'year', 'semester'])
            ->orderBy('program_name')
            ->orderBy('year')
            ->orderBy('semester')
            ->orderBy('code')
            ->get();

        if ($courses->isEmpty()) {
            return ['context' => '', 'sources' => []];
        }

        // Group by program
        $grouped = [];
        foreach ($courses as $course) {
            $program = $course->program_name ?? 'Unknown';
            $grouped[$program][] = $course;
        }

        $lines = [];
        $sources = [];
        $maxChars = (int) config('chatbot.max_context_chars');
        $currentSize = 0;

        foreach ($grouped as $program => $programCourses) {
            $programLines = [];
            $programLines[] = "=== Program: {$program} ===";
            $programLines[] = '';

            foreach ($programCourses as $course) {
                $code = trim((string) ($course->code ?? ''));
                $title = trim((string) ($course->title ?? ''));
                $credits = trim((string) ($course->credit_hours ?? ''));
                $year = $course->year ?? null;
                $semester = $course->semester ?? null;

                $parts = [$code, $title];
                if ($credits !== '') {
                    $parts[] = "({$credits})";
                }
                if ($year !== null) {
                    $parts[] = "Year {$year}";
                }
                if ($semester !== null) {
                    $parts[] = "Sem {$semester}";
                }

                $programLines[] = implode(' — ', $parts);
            }

            $programLines[] = '';
            $block = implode("\n", $programLines);

            $textSize = strlen($block);
            if ($currentSize + $textSize > $maxChars) {
                break;
            }

            $lines[] = $block;
            $sources[] = [
                'title' => "All courses — {$program}",
                'url' => null,
                'type' => 'catalog',
                'code' => '',
                'program_name' => $program,
                'year' => null,
                'semester' => null,
            ];

            $currentSize += $textSize;
        }



        return [
            'context' => implode("\n", $lines),
            'sources' => $sources,
        ];
    }

    // ========================================================================
    //  Keyword fallback (original logic, preserved for A/B comparison)
    // ========================================================================

    private function buildWithKeywordFallback(string $question): array
    {
        $tokens = $this->tokenize($question);
        if ($tokens === []) {
            return ['context' => '', 'sources' => []];
        }

        $maxChars = (int) config('chatbot.max_context_chars');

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
            ->get()
            ->all();

        if ($rows === []) {
            return ['context' => '', 'sources' => []];
        }

        $ranked = $this->rankRowsKeyword($rows, $tokens);

        $contextParts = [];
        $sources = [];
        $currentSize = 0;

        foreach ($ranked as $row) {
            $text = $this->formatRowKeyword($row);
            if ($text === '') {
                continue;
            }

            $textSize = strlen($text);
            if ($currentSize + $textSize > $maxChars) {
                break;
            }

            $contextParts[] = $text;
            $sources[] = [
                'title' => (string) ($row->program_name ?? ''),
                'url' => null,
                'type' => 'program',
                'code' => (string) ($row->code ?? ''),
                'wp_program_slug' => (string) ($row->wp_program_slug ?? ''),
                'year' => $row->year ?? null,
                'semester' => $row->semester ?? null,
            ];
            $currentSize += $textSize;
        }

        return [
            'context' => implode("\n\n", $contextParts),
            'sources' => $sources,
        ];
    }

    /**
     * @param  array<int, \App\Models\CourseCatalog>  $rows
     * @return array<int, \App\Models\CourseCatalog>
     */
    private function rankRowsKeyword(array $rows, array $tokens): array
    {
        usort($rows, function (CourseCatalog $a, CourseCatalog $b) use ($tokens) {
            $scoreA = $this->scoreRowKeyword($a, $tokens);
            $scoreB = $this->scoreRowKeyword($b, $tokens);

            return $scoreB <=> $scoreA;
        });

        return $rows;
    }

    private function scoreRowKeyword(CourseCatalog $row, array $tokens): int
    {
        $haystack = strtolower(
            (string) ($row->program_name ?? '') . ' ' .
            (string) ($row->title ?? '') . ' ' .
            (string) ($row->code ?? '') . ' ' .
            (string) ($row->credit_hours ?? '') . ' ' .
            (string) ($row->year ?? '') . ' ' .
            (string) ($row->semester ?? '')
        );

        $score = 0;
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            if (str_contains($haystack, $token)) {
                $score += 1;
            }
        }

        return $score;
    }

    private function formatRowKeyword($row): string
    {
        $title = trim((string) ($row->title ?? ''));
        $code = trim((string) ($row->code ?? ''));
        $program = trim((string) ($row->program_name ?? ''));

        $creditHours = (string) ($row->credit_hours ?? '');
        $year = $row->year ?? null;
        $semester = $row->semester ?? null;

        if ($title === '' && $code === '' && $program === '') {
            return '';
        }

        $meta = [];
        if ($code !== '') {
            $meta[] = "Code: {$code}";
        }
        if ($program !== '') {
            $meta[] = "Program: {$program}";
        }
        if ($creditHours !== '') {
            $meta[] = "Credit hours: {$creditHours}";
        }
        if ($year !== null) {
            $meta[] = "Year: {$year}";
        }
        if ($semester !== null) {
            $meta[] = "Semester: {$semester}";
        }

        return "Program course:\n" . implode("\n", $meta) . "\nTitle: {$title}";
    }

    private function tokenize(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);

        return array_values(array_filter(preg_split('/\s+/', (string) $text)));
    }

    // ========================================================================
    //  Cosine similarity (shared utility)
    // ========================================================================

    /**
     * Compute cosine similarity between two float arrays of equal dimension.
     */
    private function cosineSimilarity(array $vecA, array $vecB): float
    {
        $dotProduct = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        $count = min(count($vecA), count($vecB));

        for ($i = 0; $i < $count; $i++) {
            $a = (float) $vecA[$i];
            $b = (float) $vecB[$i];
            $dotProduct += $a * $b;
            $normA += $a * $a;
            $normB += $b * $b;
        }

        $denominator = sqrt($normA) * sqrt($normB);

        if ($denominator === 0.0) {
            return 0.0;
        }

        return $dotProduct / $denominator;
    }
}
