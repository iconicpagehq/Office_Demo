<?php

return [
    'enabled' => (bool) env('ASSISTANT_ENABLED', true),

    // Tool rounds Gemini may take to answer one question.
    'max_tool_rounds' => 5,

    // Earlier messages sent along with a new question.
    'history_messages' => 10,

    // Questions per admin per day.
    'daily_limit' => (int) env('ASSISTANT_DAILY_LIMIT', 200),

    // Seconds to wait for one Gemini round before moving to the fallback model.
    'request_timeout' => (int) env('ASSISTANT_REQUEST_TIMEOUT', 15),

    // How long a model that failed is tried last instead of first.
    'model_cooldown_minutes' => 5,

    // Seconds after which no further Gemini round is started.
    'deadline' => 60,
];
