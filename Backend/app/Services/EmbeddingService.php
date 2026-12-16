<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

class EmbeddingService
{
    private Client $client;

    public function __construct()
    {
        $this->client = new Client([
            'base_uri' => 'https://api.openai.com',
            'timeout' => 30,
        ]);
    }

    /**
     * Embed a single text string.
     *
     * @return float[] The embedding vector (e.g. 1536 floats for text-embedding-3-small)
     */
    public function embed(string $text): array
    {
        $results = $this->embedBatch([$text]);

        return $results[0] ?? [];
    }

    /**
     * Embed multiple texts in a single API call (batch input).
     *
     * @param  string[]  $texts
     * @return array<int, float[]>
     */
    public function embedBatch(array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        $apiKey = (string) config('chatbot.openai_api_key');
        if ($apiKey === '') {
            Log::warning('EmbeddingService: Missing openai_api_key');

            return array_fill(0, count($texts), []);
        }

        $model = (string) config('chatbot.openai_embedding_model', 'text-embedding-3-small');

        try {
            $response = $this->client->post('/v1/embeddings', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $model,
                    'input' => $texts,
                ],
            ]);

            $payload = json_decode((string) $response->getBody(), true);
            $data = $payload['data'] ?? [];

            // Sort by index to preserve input order
            usort($data, fn (array $a, array $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

            $results = [];
            foreach ($data as $item) {
                $results[] = $item['embedding'] ?? [];
            }

            // If API returned fewer results than input, pad with empty arrays
            while (count($results) < count($texts)) {
                $results[] = [];
            }

            return $results;
        } catch (\Throwable $e) {
            Log::error('EmbeddingService: API call failed', [
                'error' => $e->getMessage(),
                'text_count' => count($texts),
            ]);

            return array_fill(0, count($texts), []);
        }
    }
}
