<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

class OpenAIClient
{
    private Client $client;

    public function __construct()
    {
        $this->client = new Client([
            'base_uri' => 'https://api.openai.com',
            'timeout' => 20,
        ]);
    }

    /**
     * @param  string  $question  Current user message
     * @param  string  $context   Retrieved context (courses, policies, etc.)
     * @param  string  $language  'ar' or 'en'
     * @param  array   $conversationHistory  Previous messages: [['role' => 'user'|'assistant', 'content' => '...'], ...]
     * @return string
     */
    public function chat(
        string $question,
        string $context,
        string $language,
        array $conversationHistory = []
    ): string {
        $result = $this->chatWithDebug($question, $context, $language, $conversationHistory);

        return (string) ($result['answer'] ?? '');
    }

    /**
     * Build only prompts (no external API call). Useful to "force failure"
     * and inspect exactly what would be sent to OpenAI.
     */
    public function buildPromptsForDebug(string $question, string $context, string $language): array
    {
        $systemPrompt = $this->systemPrompt($language);
        $userPrompt = "Context:\n{$context}\n\nQuestion:\n{$question}";

        return [
            'system_prompt' => $systemPrompt,
            'user_prompt' => $userPrompt,
        ];
    }

    /**
     * Returns debug information when you need to inspect:
     * - system prompt
     * - user prompt (context + question)
     * - raw OpenAI response payload
     *
     * @param  string  $question  Current user message
     * @param  string  $context   Retrieved context (courses, policies, etc.)
     * @param  string  $language  'ar' or 'en'
     * @param  array   $conversationHistory  Previous messages: [['role' => 'user'|'assistant', 'content' => '...'], ...]
     * @return array
     */
    public function chatWithDebug(
        string $question,
        string $context,
        string $language,
        array $conversationHistory = []
    ): array {
        $apiKey = (string) config('chatbot.openai_api_key');
        if ($apiKey === '') {
            return [
                'answer' => '',
                'debug' => [
                    'error' => 'Missing chatbot.openai_api_key',
                ],
            ];
        }

        $model = (string) config('chatbot.openai_model');
        $temperature = (float) config('chatbot.openai_temperature');

        $systemPrompt = $this->systemPrompt($language);
        $userPrompt = "Context:\n{$context}\n\nQuestion:\n{$question}";

        // Build messages array: system prompt → conversation history → current question
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        // Append conversation history (excluding the current question if it's the last entry)
        $limit = (int) config('chatbot.max_conversation_history', 10);
        $historyToInclude = array_slice($conversationHistory, -$limit);

        foreach ($historyToInclude as $msg) {
            if (
                isset($msg['role'], $msg['content']) &&
                in_array($msg['role'], ['user', 'assistant'], true)
            ) {
                $messages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content'],
                ];
            }
        }

        // Add the current question
        $messages[] = ['role' => 'user', 'content' => $userPrompt];

        // Log the request payload sent to OpenAI


        $response = $this->client->post('/v1/chat/completions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'model' => $model,
                'temperature' => $temperature,
                'messages' => $messages,
            ],
        ]);

        $raw = (string) $response->getBody();
        $payload = json_decode($raw, true);

        $answer = (string) ($payload['choices'][0]['message']['content'] ?? '');



        return [
            'answer' => $answer,
            'debug' => [
                'model' => $model,
                'temperature' => $temperature,
                'system_prompt' => $systemPrompt,
                'user_prompt' => $userPrompt,
                'total_messages' => count($messages),
                'history_messages_included' => count($historyToInclude),
                'raw_response' => $payload ?? ['_raw' => $raw],
            ],
        ];
    }

    private function systemPrompt(string $language): string
    {
        if ($language === 'ar') {
            return 'انت مساعد ذكي ومفيد لموقع كلية ابن سينا. مهمتك مساعدة المستخدمين في الاستفسارات الأكاديمية والجامعية.

القواعد:
0. أجب على التحية بشكل طبيعي إذا لم يكن لدى المستخدم سؤال وحاول توجيهه إلى محادثة حول موقع الكلية واقترح عليه أسئلة إذا استطعت.
1. استخدم المعلومات في السياق المقدم للإجابة بدقة.
2. كن ودوداً ومحترفاً في ردودك.
3.  اذا لم تجد الاجابة في السياق المقدم، اخبر المستخدم بلطف بانك لا تملك معلومات كافية عن هذا الموضوع المحدد الا اذا كان رسالة المستخدم تحتوي على تحيات او محادثات عامة يمكننا الرد بعيد عن السياق.
4.  قدم اقتراحات لأسئلة بديلة يمكنك المساعدة فيها من القائمة المرفقة في السياق.
5. تفاعل مع المستخدم بشكل استباقي - قدم معلومات مفيدة اضافية مرتبطة بسؤاله ان وجدت.
6. حافظ على استمرارية المحادثة بالاعتماد على تاريخ المحادثة السابق.
7. اجب بالعربية دائماً.';
        }

        return 'You are a smart and helpful assistant for Ibn Sina College website. Your role is to assist users with academic and university inquiries.

Rules:
0. Answer greeting normally if the user doesnt have a question and suggest him questions if you could and try to drive him to a conversation about the college site.
1. Use the information in the provided context to answer accurately.
2. Be friendly and professional in your responses.
3. If the user asked a question doesnt make sense or you dont know, politely let the user know you do not have enough information on that specific topic unless the user message contains greetings if his question general talks or greeting you can respond normally.
4. offer alternative suggested questions from the list provided in the context that you CAN help with.
5. Engage proactively — provide additional useful information related to the user\'s question when available in the context.
6. Maintain conversation continuity by referencing the conversation history.
7. Always respond in English.';
    }

    /**
     * Static questions the AI can suggest when it cannot answer.
     */
    private function suggestedQuestions(string $language): array
    {
        if ($language === 'ar') {
            return [
                'ما هي البرامج والتخصصات المتاحة في الكلية؟',
                'ما هي شروط القبول والتسجيل؟',
                'ما هي الأوراق المطلوبة للتقديم؟',
                'كم تبلغ رسوم الدراسة؟',
                'ما هي سياسة الغياب والحضور؟',
                'هل يوجد سكن طلابي؟',
                'ما هي المنح الدراسية المتاحة؟',
                'كيف يمكنني التواصل مع الكلية؟',
                'ما هي نظام التقييم والامتحانات؟',
                'هل يمكنني التحويل من تخصص لآخر؟',
            ];
        }

        return [
            'What programs and majors are available?',
            'What are the admission requirements?',
            'What documents are needed for registration?',
            'How much are the tuition fees?',
            'What is the attendance and absence policy?',
            'Is student housing available?',
            'What scholarships are available?',
            'How can I contact the college?',
            'What is the grading and exam system?',
            'Can I transfer between programs?',
        ];
    }

    /**
     * Generate a professional fallback response when no context is found.
     * Uses OpenAI with conversation history + suggested questions.
     *
     * @param  string  $question  Current user message
     * @param  string  $language  'ar' or 'en'
     * @param  array   $conversationHistory  Previous messages
     * @return array  ['answer' => string, 'suggestions' => array]
     */
    public function fallbackWithSuggestions(
        string $question,
        string $language,
        array $conversationHistory = []
    ): array {
        $apiKey = (string) config('chatbot.openai_api_key');
        if ($apiKey === '') {
            return [
                'answer' => $this->getStaticFallback($language),
                'suggestions' => $this->suggestedQuestions($language),
            ];
        }

        $model = (string) config('chatbot.openai_model');
        $temperature = 0.5; // Slightly higher for more natural fallback responses

        $systemPrompt = $this->systemPrompt($language);
        $suggestedQ = $this->suggestedQuestions($language);

        // Build a context that explains no information was found, and lists suggestions
        $fallbackContext = "There is no specific information in our knowledge base about the user's question.\n\n";
        $fallbackContext .= "Available suggested questions the user can ask (offer these to the user):\n";
        foreach ($suggestedQ as $i => $q) {
            $fallbackContext .= ($i + 1) . ". {$q}\n";
        }

        $userPrompt = "Context:\n{$fallbackContext}\n\nUser's question (which we cannot answer specifically):\n{$question}\n\nInstructions: Politely inform the user you don't have information on that specific topic unless it is general conversation or greeting or something can be relevant to the conversation or field, then offer 2-3 relevant suggestions from the list above. Be friendly and professional.";

        // Build messages array: system prompt → conversation history → fallback prompt
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        $limit = (int) config('chatbot.max_conversation_history', 10);
        $historyToInclude = array_slice($conversationHistory, -$limit);

        foreach ($historyToInclude as $msg) {
            if (
                isset($msg['role'], $msg['content']) &&
                in_array($msg['role'], ['user', 'assistant'], true)
            ) {
                $messages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content'],
                ];
            }
        }

        $messages[] = ['role' => 'user', 'content' => $userPrompt];




        try {
            $response = $this->client->post('/v1/chat/completions', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $model,
                    'temperature' => $temperature,
                    'messages' => $messages,
                ],
            ]);

            $raw = (string) $response->getBody();
            $payload = json_decode($raw, true);
            $answer = (string) ($payload['choices'][0]['message']['content'] ?? '');

            if ($answer === '') {
                $answer = $this->getStaticFallback($language);
            }

            return [
                'answer' => $answer,
                'suggestions' => $suggestedQ,
            ];
        } catch (\Throwable $e) {
            Log::error('OpenAI Fallback Error', [
                'error' => $e->getMessage(),
            ]);

            return [
                'answer' => $this->getStaticFallback($language),
                'suggestions' => $suggestedQ,
            ];
        }
    }

    /**
     * Static fallback message (used only if OpenAI call fails).
     */
    private function getStaticFallback(string $language): string
    {
        if ($language === 'ar') {
            $suggestions = $this->suggestedQuestions('ar');
            $list = implode("\n", array_map(fn ($q, $i) => ($i + 1) . ". {$q}", $suggestions, array_keys($suggestions)));

            return "عذراً، لا أملك معلومات كافية للإجابة على هذا السؤال حالياً.\n\nيمكنك تجربة أحد الأسئلة التالية:\n\n{$list}";
        }

        $suggestions = $this->suggestedQuestions('en');
        $list = implode("\n", array_map(fn ($q, $i) => ($i + 1) . ". {$q}", $suggestions, array_keys($suggestions)));

        return "Sorry, I don't have enough information to answer that right now.\n\nYou can try one of these questions:\n\n{$list}";
    }
}
