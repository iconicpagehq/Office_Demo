<?php

/**
 * Cross-channel automation (email + WhatsApp).
 *
 * What a rule may *do* is decided by the step vocabulary in
 * App\Models\Automation::STEP_TYPES. What it may do *to how many people* is
 * decided here, in one file, so "how much does this CRM send on its own?" has
 * one answer instead of one per caller.
 */
return [

    // Master switch, off by default. Nothing sends because a rule exists: an
    // automation has to be `active` AND this be true AND the tick be running.
    'enabled' => filter_var(env('AUTOMATION_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Enrollments one automation:run tick may claim. Kept small because each one
    // can put a real message on a real phone.
    'batch_per_run' => (int) env('AUTOMATION_BATCH_PER_RUN', 20),

    'max_attempts' => (int) env('AUTOMATION_MAX_ATTEMPTS', 3),

    // An enrollment still `running` after this long belongs to a PHP process that
    // died mid-step; the next tick hands it back instead of losing the sequence.
    'stale_minutes' => (int) env('AUTOMATION_STALE_MINUTES', 15),

    // Minutes before a failed step is retried.
    'retry_after_minutes' => (int) env('AUTOMATION_RETRY_AFTER_MINUTES', 30),

    // Automated touches per lead over a rolling window, across BOTH channels.
    // The per-channel guards below (cooldown, WA_DAILY_CAP) cannot see the other
    // channel, so without this a ladder can be email+email+WhatsApp+WhatsApp.
    'contact_cap' => (int) env('AUTOMATION_CONTACT_CAP', 3),
    'contact_cap_days' => (int) env('AUTOMATION_CONTACT_CAP_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Quiet hours
    |--------------------------------------------------------------------------
    |
    | A message from the office number at 2 a.m. is a reportable event, and a
    | 3 a.m. email reads like a compromise. A step landing inside a closed
    | window is deferred to the next opening — it is never dropped, because a
    | dropped step silently ends the sequence it belongs to.
    |
    */
    'quiet_hours' => [
        'email' => [
            'from' => env('AUTOMATION_QUIET_EMAIL_FROM', '22:00'),
            'to' => env('AUTOMATION_QUIET_EMAIL_TO', '07:00'),
        ],
        'whatsapp' => [
            // Wider closure than email: WhatsApp is a personal channel.
            'from' => env('AUTOMATION_QUIET_WHATSAPP_FROM', '21:00'),
            'to' => env('AUTOMATION_QUIET_WHATSAPP_TO', '08:00'),
        ],
    ],

    'timezone' => env('AUTOMATION_TZ', 'Asia/Kolkata'),

    /*
    | Fields a `stop_if` step may read. Same rule as the segment whitelist: the
    | column name never comes from the request, so a rule naming anything outside
    | this list is rejected before a query is built. `label` is what the editor
    | shows; `operators` is the only comparison that field understands.
    */
    'condition_fields' => [
        'status' => [
            'label' => 'Lead status',
            'operators' => ['eq', 'neq', 'in', 'not_in'],
            'options' => ['new' => 'New', 'contacted' => 'Contacted', 'follow_up' => 'Follow-up',
                          'interested' => 'Interested', 'qualified' => 'Qualified', 'won' => 'Won',
                          'converted' => 'Converted', 'lost' => 'Lost'],
        ],
        'source' => ['label' => 'Lead source', 'operators' => ['eq', 'neq']],
        'days_since_created' => ['label' => 'Days since the lead was added', 'operators' => ['gt', 'lt']],
        'days_since_activity' => ['label' => 'Days since any activity', 'operators' => ['gt', 'lt']],
        'has_pending_followup' => ['label' => 'Has a pending follow-up', 'operators' => ['eq']],
    ],

    'max_steps' => (int) env('AUTOMATION_MAX_STEPS', 12),
    'max_wait_hours' => (int) env('AUTOMATION_MAX_WAIT_HOURS', 2160), // 90 days
];
