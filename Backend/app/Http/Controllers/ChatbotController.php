<?php

namespace App\Http\Controllers;

use App\Services\ContextBuilder;
use App\Services\LanguageDetector;
use App\Services\OpenAIClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatbotController extends Controller
{
    public function __construct(
        private ContextBuilder $contextBuilder,
        private LanguageDetector $languageDetector,
        private OpenAIClient $openAIClient
    ) {
    }

    public function chat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'language' => ['nullable', 'string', 'in:ar,en'],
            'conversation_history' => ['nullable', 'array'],
            'conversation_history.*.role' => ['required', 'string', 'in:user,assistant'],
            'conversation_history.*.content' => ['required', 'string', 'max:5000'],
        ]);

        $message = trim($data['message']);
        $language = $data['language'] ?? $this->languageDetector->detect($message);
        $conversationHistory = $data['conversation_history'] ?? [];

        $bundle = $this->contextBuilder->build($message);
        if ($bundle['context'] === '') {
            // If there is conversation history, let the AI try to answer from memory first.
            // Only force suggestions when there's no history at all.
            if (!empty($conversationHistory)) {
                try {
                    $result = $this->openAIClient->chatWithDebug($message, '', $language, $conversationHistory);
                    $answer = (string) ($result['answer'] ?? '');
                    if ($answer !== '') {
                        return response()->json([
                            'answer' => $answer,
                            'sources' => [],
                        ]);
                    }
                } catch (\Throwable $e) {
                    // Fall through to fallback
                }
            }

            $fallbackResult = $this->openAIClient->fallbackWithSuggestions($message, $language, $conversationHistory);
            return response()->json([
                'answer' => $fallbackResult['answer'],
                'sources' => [],
                'suggestions' => $fallbackResult['suggestions'],
            ]);
        }

        $debugContext = $request->boolean('debug_context');
        if ($debugContext && config('app.debug')) {
            $processedSources = $this->processSources($bundle['sources']);
            $urlKey = $this->getUrlKey($processedSources);
            $response = [
                'context' => $bundle['context'],
                'sources' => $processedSources,
                'language' => $language,
            ];
            if ($urlKey !== null) {
                $response['url_key'] = $urlKey;
            }
            return response()->json($response);
        }

        $debugOpenAI = $request->boolean('debug_openai') && config('app.debug');
        $answer = '';
        $openAIDebugPayload = null;

        try {
            $result = $this->openAIClient->chatWithDebug($message, $bundle['context'], $language, $conversationHistory);
            $answer = (string) ($result['answer'] ?? '');

            // Only attach debug payload in debug mode
            if ($debugOpenAI) {
                $openAIDebugPayload = $result['debug'] ?? null;
            }
        } catch (\Throwable $e) {
            // Capture error details only in debug mode
            if (config('app.debug')) {
                $openAIDebugPayload = [
                    'error' => $e->getMessage(),
                    'exception_class' => get_class($e),
                ];
            }

            $answer = '';
        }

        if ($answer === '') {
            $fallbackResult = $this->openAIClient->fallbackWithSuggestions($message, $language, $conversationHistory);
            $processedSources = $this->processSources($bundle['sources']);
            $urlKey = $this->getUrlKey($processedSources);
            $response = [
                'answer' => $fallbackResult['answer'],
                'sources' => $processedSources,
                'suggestions' => $fallbackResult['suggestions'],
            ];
            if ($urlKey !== null) {
                $response['url_key'] = $urlKey;
            }

            if ($debugOpenAI || $openAIDebugPayload !== null) {
                $response['debug'] = $openAIDebugPayload;
            }

            return response()->json($response, 502);
        }

        $processedSources = $this->processSources($bundle['sources']);
        $urlKey = $this->getUrlKey($processedSources);
        $response = [
            'answer' => $answer,
            'sources' => $processedSources,
        ];
        if ($urlKey !== null) {
            $response['url_key'] = $urlKey;
        }

        if ($debugOpenAI || $openAIDebugPayload !== null) {
            $response['debug'] = $openAIDebugPayload;
        }

        return response()->json($response);
    }

    /**
     * Remove the 'similarity' key from each source in the array.
     */
    private function processSources(array $sources): array
    {
        return array_map(function (array $source) {
            unset($source['similarity']);
            return $source;
        }, $sources);
    }

    /**
     * Check if the top 2 sources have the same non-null 'url' value.
     * If so, return that URL. Otherwise return null.
     */
    private function getUrlKey(array $sources): ?string
    {
        $topTwo = array_slice($sources, 0, 2);
        if (count($topTwo) < 2) {
            return null;
        }

        $url0 = $topTwo[0]['url'] ?? null;
        $url1 = $topTwo[1]['url'] ?? null;

        if ($url0 !== null && $url1 !== null && $url0 === $url1) {
            return $url0;
        }

        return null;
    }

}
