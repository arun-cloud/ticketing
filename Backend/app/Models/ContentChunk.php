<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentChunk extends Model
{
    protected $table = 'content_chunks';

    protected $fillable = [
        'source_type',
        'source_id',
        'title',
        'chunk_text',
        'embedding',
        'content_hash',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'embedding' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * Compute the cosine similarity between this chunk's embedding and a query embedding.
     * Both should be arrays of floats with the same dimension.
     */
    public function cosineSimilarity(array $queryEmbedding): float
    {
        $stored = $this->embedding;

        if ($stored === null || count($stored) === 0 || count($queryEmbedding) === 0) {
            return 0.0;
        }

        $dotProduct = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        $count = min(count($stored), count($queryEmbedding));

        for ($i = 0; $i < $count; $i++) {
            $a = (float) $stored[$i];
            $b = (float) $queryEmbedding[$i];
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
