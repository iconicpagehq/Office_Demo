<?php

/**
 * WhatsApp transport (wa-gateway, Baileys).
 *
 * Laravel owns messages, leads and permissions; the gateway is a local Node
 * process that owns the WhatsApp session. The two share two random secrets:
 * one authenticates our requests to it, one authenticates its webhooks back.
 */
return [

    // Master switch. When off the lead-screen send returns a clear "not
    // configured on this server" error and the pairing page says the same.
    'enabled' => filter_var(env('WA_ENABLED', true), FILTER_VALIDATE_BOOL),

    'gateway_url' => rtrim((string) env('WA_GATEWAY_URL', 'http://127.0.0.1:3001'), '/'),
    'gateway_token' => (string) env('WA_GATEWAY_TOKEN', ''),

    // Header `x-wa-webhook-secret` must match, hash_equals, on every webhook post.
    'webhook_secret' => (string) env('WA_WEBHOOK_SECRET', ''),

    // The gateway answers instantly for status/qr; send waits on WhatsApp's ack.
    'timeout' => (int) env('WA_GATEWAY_TIMEOUT', 10),

    // A bare 10-digit number stored on a lead gets this country code, same rule
    // the gateway applies, so a number cannot normalize two different ways.
    'default_cc' => (string) env('WA_DEFAULT_CC', '91'),

    // WhatsApp's text-message ceiling.
    'max_body_length' => 4096,

    // Attachments. Uploads are validated against this extension list, stored on
    // the private local disk and streamed to the gateway by the queue worker,
    // so the request itself never waits on WhatsApp.
    'media_max_kb' => (int) env('WA_MEDIA_MAX_KB', 16384),
    'media_mimes' => env('WA_MEDIA_MIMES', 'jpg,jpeg,jfif,png,webp,gif,avif,heic,heif,bmp,svg,pdf,doc,docx,xls,xlsx,csv,ppt,pptx,txt,rtf,odt,ods,zip,mp4,mov,webm,mp3,ogg,wav,m4a,aac'),

    /*
    | Campaign pacing, CRM side. The gateway enforces its own minimum gap and a
    | daily ceiling on the way out; these are the campaign's own limits, so a
    | 2,000-contact list cannot become a 2,000-message burst the moment the number
    | is idle. Both are per-campaign columns too — this is only the default a new
    | campaign starts with, and the cap is what applies when a row has none.
    |
    | The numbers are deliberately modest. A paired personal number is the asset
    | here, and WhatsApp limits accounts for behaviour that looks automated long
    | before it looks profitable.
    */
    'campaign_interval_ms' => (int) env('WA_CAMPAIGN_INTERVAL_MS', 4000),
    'campaign_daily_cap' => (int) env('WA_CAMPAIGN_DAILY_CAP', 100),
    'campaign_max_per_tick' => (int) env('WA_CAMPAIGN_MAX_PER_TICK', 20),

    // Uploading bytes to the gateway takes longer than a text send. Kept under
    // the queue's 90s retry_after so a slow upload cannot be re-reserved and
    // sent twice.
    'media_timeout' => (int) env('WA_MEDIA_TIMEOUT', 45),

    /*
    | Inbound texts that mean "stop messaging me". Matched on the whole trimmed
    | message, so "stop" opts out and "stop by the office later" does not — an
    | opt-out that fires on a substring would silence customers who never asked
    | to be silenced, and nobody would notice until the follow-ups stopped.
    |
    | Deliberately not behind AUTOMATION_ENABLED: an opt-out is a fact about the
    | contact, and it has to hold even on a box that runs no sequences at all.
    */
    'opt_out_keywords' => ['stop', 'unsubscribe', 'optout', 'opt out', 'band karo', 'band'],
];
