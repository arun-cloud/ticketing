<?php

namespace App\Console\Commands;

use App\Models\ContentChunk;
use App\Services\ChunkingService;
use App\Services\EmbeddingService;
use Illuminate\Console\Command;
use Throwable;

class IngestContent extends Command
{
    protected $signature = 'chatbot:ingest
                            {--force : Re-embed all chunks even if content_hash has not changed}';

    protected $description = 'Ingest course/program content into content_chunks: chunk, embed, and upsert';

    public function __construct(
        private readonly ChunkingService $chunkingService,
        private readonly EmbeddingService $embeddingService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Starting chatbot:ingest...');
        $force = (bool) $this->option('force');

        // Step 1: Chunk course catalog records
        $this->info('Chunking course catalog...');
        $chunks = $this->chunkingService->chunkAll();

        if ($chunks === []) {
            $this->warn('No chunks generated from course catalog. Is course_catalog populated?');
            return self::SUCCESS;
        }

        $this->info('Chunks generated: ' . count($chunks));

        // Step 2: Determine which chunks need embedding
        $toEmbed = [];
        $skipped = 0;
        $validHashesBySourceId = [];

        foreach ($chunks as $chunk) {
            $hash = hash('sha256', $chunk['chunk_text']);
            $sourceId = $chunk['source_id'] ?? '';

            // Track every hash this run considers current for this source, regardless of
            // whether it needs (re-)embedding — used below to prune stale chunks whose
            // content_hash no longer matches anything chunkAll() currently produces (e.g.
            // after a grouping or underlying course_catalog data change).
            $validHashesBySourceId[$sourceId][] = $hash;

            if (!$force) {
                $existing = ContentChunk::where('source_type', $chunk['source_type'])
                    ->where('source_id', $chunk['source_id'])
                    ->where('content_hash', $hash)
                    ->first();

                if ($existing !== null) {
                    $skipped++;
                    continue;
                }
            }

            $toEmbed[] = [
                'chunk' => $chunk,
                'hash' => $hash,
            ];
        }

        $this->info('Chunks to embed: ' . count($toEmbed));
        $this->info('Chunks skipped (unchanged): ' . $skipped);

        // Step 2b: Prune stale chunks — rows left over from a previous run whose
        // content_hash no longer matches anything chunkAll() currently produces for that
        // source_id (e.g. course_catalog data changed, or a group's membership shifted).
        // Without this, updateOrCreate() below can only ever INSERT a new row when content
        // changes shape (since content_hash is part of its lookup key) — it can never
        // clean up the old, now-incorrect row, which stays fully embedded and retrievable
        // forever alongside the correct one.
        $prunedTotal = 0;
        foreach ($validHashesBySourceId as $sourceId => $hashes) {
            $prunedTotal += ContentChunk::where('source_type', 'wp_program')
                ->where('source_id', $sourceId)
                ->whereNotIn('content_hash', array_unique($hashes))
                ->delete();
        }

        if ($prunedTotal > 0) {
            $this->info("Pruned stale chunks: {$prunedTotal}");
        }

        if ($toEmbed === []) {
            $this->info('Nothing new to embed. All chunks are up to date.');
            return self::SUCCESS;
        }

        // Step 3: Embed in batches
        $this->info('Embedding chunks via OpenAI...');
        $bar = $this->output->createProgressBar(count($toEmbed));
        $bar->start();

        $batchSize = 20; // OpenAI supports up to 2048 inputs per batch
        $embedded = 0;

        foreach (array_chunk($toEmbed, $batchSize) as $batchIndex => $batch) {
            $texts = array_map(fn ($item) => $item['chunk']['chunk_text'], $batch);
            $embeddings = $this->embeddingService->embedBatch($texts);

            foreach ($batch as $i => $item) {
                $embedding = $embeddings[$i] ?? [];

                if ($embedding === []) {
                    $this->line("\n<error>Failed to embed chunk: {$item['chunk']['title']}</error>");
                    $bar->advance();
                    continue;
                }

                try {
                    ContentChunk::updateOrCreate(
                        [
                            'source_type' => $item['chunk']['source_type'],
                            'source_id' => $item['chunk']['source_id'] ?? '',
                            'content_hash' => $item['hash'],
                        ],
                        [
                            'title' => $item['chunk']['title'],
                            'chunk_text' => $item['chunk']['chunk_text'],
                            'embedding' => $embedding,
                            'metadata' => $item['chunk']['metadata'],
                        ]
                    );

                    $embedded++;
                } catch (Throwable $e) {
                    $this->line("\n<error>DB insert failed for chunk {$item['chunk']['title']}: {$e->getMessage()}</error>");
                }

                $bar->advance();
            }
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('Ingestion complete.');
        $this->info('Embedded and stored: ' . $embedded);
        $this->info('Total chunks in content_chunks: ' . ContentChunk::count());

        return self::SUCCESS;
    }
}
