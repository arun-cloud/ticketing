<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;

class WordPressClient
{
    private Client $client;

    public function __construct()
    {
        $this->client = new Client([
            'timeout' => (int) config('chatbot.wp_timeout'),
        ]);
    }

    public function search(string $query): array
    {
        $baseUrl = rtrim((string) config('chatbot.wp_base_url'), '/');
        if ($baseUrl === '') {
            return [];
        }

        $types = array_filter((array) config('chatbot.wp_post_types'));
        if ($types === []) {
            return [];
        }

        $results = [];
        foreach ($types as $type) {
            $items = $this->searchType($baseUrl, (string) $type, $query);
            $results = array_merge($results, $items);
        }

        return $results;
    }

    /**
     * Paginated fetch of /wp-json/wp/v2/programs with cache.
     *
     * Cache key: wp_programs:all
     * TTL: 6 hours
     *
     * NOTE: Must not touch/modify existing search() method.
     */
    public function getAllPrograms(): array
    {
        $baseUrl = rtrim((string) config('chatbot.wp_base_url'), '/');
        if ($baseUrl === '') {
            return [];
        }

        $cacheKey = 'wp_programs:all';
        $ttl = 6 * 60 * 60;

        return Cache::remember($cacheKey, $ttl, function () use ($baseUrl) {
            $perPage = 100;
            $page = 1;

            $all = [];
            $totalPages = null;

            while (true) {
                try {
                    $response = $this->client->get($baseUrl . '/wp-json/wp/v2/programs', [
                        'query' => [
                            'per_page' => $perPage,
                            'page' => $page,
                        ],
                        'auth' => $this->basicAuth(),
                    ]);

                    $body = json_decode((string) $response->getBody(), true);
                    if (!is_array($body)) {
                        return $all;
                    }

                    $headers = $response->getHeaders();
                    $totalPagesHeader = $headers['X-WP-TotalPages'][0] ?? null;
                    if ($totalPages === null && $totalPagesHeader !== null) {
                        $totalPages = (int) $totalPagesHeader;
                    }

                    $all = array_merge($all, $body);

                    if ($totalPages === null) {
                        // If header is missing, fall back to end detection.
                        if (count($body) < $perPage) {
                            break;
                        }
                    } elseif ($page >= $totalPages) {
                        break;
                    }

                    $page++;
                } catch (\Throwable $e) {
                    return $all;
                }
            }

            return $all;
        });
    }

    private function searchType(string $baseUrl, string $type, string $query): array
    {
        $ttl = (int) config('chatbot.cache_ttl_seconds');
        $cacheKey = 'wp_search:' . $type . ':' . md5($query);

        return Cache::remember($cacheKey, $ttl, function () use ($baseUrl, $type, $query) {
            try {
                $response = $this->client->get($baseUrl . '/wp-json/wp/v2/' . $type, [
                    'query' => [
                        'search' => $query,
                        'per_page' => (int) config('chatbot.wp_per_page'),
                        '_fields' => 'id,link,title,excerpt,content,slug,type',
                    ],
                    'auth' => $this->basicAuth(),
                ]);

                $data = json_decode((string) $response->getBody(), true);
                return is_array($data) ? $data : [];
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    private function basicAuth(): ?array
    {
        $user = (string) config('chatbot.wp_basic_user');
        $pass = (string) config('chatbot.wp_basic_pass');

        if ($user === '' || $pass === '') {
            return null;
        }

        return [$user, $pass];
    }
}
