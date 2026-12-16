<?php

namespace App\Console\Commands;

use App\Models\ContentChunk;
use App\Services\EmbeddingService;
use Database\Seeders\PolicyChunkData;
use Illuminate\Console\Command;
use Throwable;

class IngestPolicy extends Command
{
    protected $signature = 'chatbot:ingest-policy
                            {--force : Re-embed all chunks even if content_hash has not changed}';

    protected $description = 'Ingest policy document chunks into content_chunks: embed and upsert from static seed data';

    public function __construct(
        private readonly EmbeddingService $embeddingService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Starting chatbot:ingest-policy...');
        $force = (bool) $this->option('force');

        // Step 1: Get static policy chunk data
        $chunks = PolicyChunkData::getChunks();

        if ($chunks === []) {
            $this->warn('No policy chunks found in seed data.');
            return self::SUCCESS;
        }

        $this->info('Policy chunks to process: ' . count($chunks));

        // Step 2: Determine which chunks need embedding (check content_hash)
        $toEmbed = [];
        $skipped = 0;

        foreach ($chunks as $chunk) {
            $hash = hash('sha256', $chunk['chunk_text']);

            if (!$force) {
                $existing = ContentChunk::where('source_type', $chunk['source_type'])
                    ->where('source_id', $chunk['chunk_id'])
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

        $this->info('Policy chunks to embed: ' . count($toEmbed));
        $this->info('Policy chunks skipped (unchanged): ' . $skipped);

        if ($toEmbed === []) {
            $this->info('Nothing new to embed. All policy chunks are up to date.');
            return self::SUCCESS;
        }

        // Step 3: Embed in batches
        $this->info('Embedding policy chunks via OpenAI...');
        $bar = $this->output->createProgressBar(count($toEmbed));
        $bar->start();

        $batchSize = 20;
        $embedded = 0;

        foreach (array_chunk($toEmbed, $batchSize) as $batch) {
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
                            'source_id' => $item['chunk']['chunk_id'],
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

        $this->info('Policy ingestion complete.');
        $this->info('Embedded and stored: ' . $embedded);
        $this->info('Total chunks in content_chunks: ' . ContentChunk::count());

        return self::SUCCESS;
    }
}
