<?php

return [
    'api_key' => env('CHATBOT_API_KEY', ''),
    'allowed_origins' => array_filter(array_map('trim', explode(',', (string) env('CHATBOT_ALLOWED_ORIGINS', '')))),
    'rate_limit_per_minute' => (int) env('CHATBOT_RATE_LIMIT_PER_MINUTE', 30),
    'max_context_chars' => (int) env('CHATBOT_MAX_CONTEXT_CHARS', 6000),
    'cache_ttl_seconds' => (int) env('CHATBOT_CACHE_TTL', 600),
    'language_default' => env('CHATBOT_DEFAULT_LANGUAGE', 'en'),

    'wp_base_url' => env('WP_BASE_URL', ''),
    'wp_post_types' => array_filter(array_map('trim', explode(',', (string) env('WP_POST_TYPES', 'page,post,program,department,course')))),
    'wp_per_page' => (int) env('WP_PER_PAGE', 5),
    'wp_timeout' => (int) env('WP_TIMEOUT', 8),
    'wp_basic_user' => env('WP_BASIC_USER', ''),
    'wp_basic_pass' => env('WP_BASIC_PASS', ''),

    'openai_api_key' => env('OPENAI_API_KEY', ''),
    'openai_model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    'openai_temperature' => (float) env('OPENAI_TEMPERATURE', 0.2),

    // Embedding / vector search
    'openai_embedding_model' => env('OPENAI_EMBEDDING_MODEL', 'text-embedding-3-small'),
    'use_vector_search' => env('CHATBOT_USE_VECTOR_SEARCH', false),
    'vector_top_k' => (int) env('CHATBOT_VECTOR_TOP_K', 5),
    'vector_similarity_threshold' => (float) env('CHATBOT_VECTOR_SIMILARITY_THRESHOLD', 0.35),
    'max_chunk_tokens' => (int) env('CHATBOT_MAX_CHUNK_TOKENS', 800),

    // Conversation context
    'max_conversation_history' => (int) env('CHATBOT_MAX_CONVERSATION_HISTORY', 10),
];
