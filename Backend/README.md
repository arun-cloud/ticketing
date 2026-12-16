# Hybrid AI Chatbot Backend (Laravel)

This Laravel service powers the chatbot for the college WordPress website. It retrieves relevant content from WordPress via WP REST API, builds a context, and uses OpenAI to generate responses in Arabic or English. A lightweight chat widget is served from this app and embedded in WordPress.

## Requirements

- PHP 8.2+
- Composer
- Network access to the WordPress site and OpenAI API

## Setup

1. Copy env file and set values:

   - CHATBOT_API_KEY
   - CHATBOT_ALLOWED_ORIGINS
   - WP_BASE_URL
   - OPENAI_API_KEY

2. Install dependencies:

   composer install

3. Run the app locally:

   php artisan serve

## Environment Variables

Required

- CHATBOT_API_KEY: API key required by the widget and any clients.
- CHATBOT_ALLOWED_ORIGINS: Comma-separated list of allowed origins for CORS.
- WP_BASE_URL: Base URL of the WordPress site (example: https://ibnsina.edu.sa).
- OPENAI_API_KEY: OpenAI API key.

Optional

- WP_POST_TYPES: Comma-separated WP post types to search.
- WP_BASIC_USER / WP_BASIC_PASS: Basic auth for WP REST if needed.
- CHATBOT_RATE_LIMIT_PER_MINUTE: Throttle limit for chat requests.
- CHATBOT_MAX_CONTEXT_CHARS: Max context size passed to AI.
- CHATBOT_CACHE_TTL: Cache lifetime in seconds.
- OPENAI_MODEL: OpenAI model name.
- OPENAI_TEMPERATURE: Response randomness.

## API Endpoints

- POST /api/chat
  - Headers: X-Chatbot-Api-Key
  - Body: { "message": "string", "language": "ar|en" }
  - Response: { "answer": "string", "sources": [ ... ] }

- GET /api/health
  - Response: { "status": "ok" }

## WordPress Widget Integration

Widget assets are served by this Laravel app:

- /chatbot/widget.js
- /chatbot/widget.css

Example embed snippet for WordPress (add to theme or a custom HTML block):

<link rel="stylesheet" href="https://YOUR-LARAVEL-DOMAIN/chatbot/widget.css" />
<script>
  window.ChatbotConfig = {
    apiUrl: "https://YOUR-LARAVEL-DOMAIN",
    apiKey: "YOUR_CHATBOT_API_KEY",
    title: "Ibn Sina College",
    welcomeMessage: "Hello! Ask me about programs, departments, or admissions.",
    position: "right",
    language: "auto"
  };
</script>
<script src="https://YOUR-LARAVEL-DOMAIN/chatbot/widget.js"></script>

## Deployment Notes

- Use HTTPS in production.
- Set CHATBOT_ALLOWED_ORIGINS to the WordPress site domain.
- Store secrets in environment variables, not in code.
- If WP content is not publicly available via REST, configure WP_BASIC_USER and WP_BASIC_PASS.
