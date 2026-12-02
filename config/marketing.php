<?php

/**
 * Lead email engine.
 *
 * Everything that decides *how much* mail leaves the application lives here, so
 * a throttle change is one env line rather than a code edit — Hostinger's
 * outbound limit is the constraint this file exists to respect.
 */
return [

    // Master switch. Also hides the lead-screen Email button. Transactional lead
    // event mails (invite/reschedule/cancel) ignore this: a late meeting link is
    // worse than a slow campaign.
    'enabled' => filter_var(env('MARKETING_ENABLED', false), FILTER_VALIDATE_BOOL),

    // Rows one marketing:send tick is allowed to claim.
    'batch_per_run' => (int) env('MARKETING_BATCH_PER_RUN', 40),

    // Mailbox-level ceiling, counted from the DB over a rolling window.
    'max_per_hour' => (int) env('MARKETING_MAX_PER_HOUR', 300),

    // Per-sender ceiling so one salesperson's sweep cannot spend the team's budget.
    // Admins are exempt (they run the deliverability warm-up sends).
    'per_user_daily_cap' => (int) env('MARKETING_MAX_PER_USER_PER_DAY', 150),

    'sleep_ms' => (int) env('MARKETING_SLEEP_MS', 500),

    // A row still `sending` after this long belongs to a PHP process that died
    // mid-tick; cron hands it back to the queue rather than losing the mail.
    'stale_sending_minutes' => (int) env('MARKETING_STALE_SENDING_MINUTES', 15),

    'max_attempts' => (int) env('MARKETING_MAX_ATTEMPTS', 3),

    // Consecutive connection failures that pause a campaign.
    'circuit_breaker' => (int) env('MARKETING_CIRCUIT_BREAKER', 3),

    // Selections at or under this size send inside the HTTP request, which is what
    // makes the one-click button feel instant. Keep it small in production.
    'sync_send_max' => (int) env('MARKETING_SYNC_SEND_MAX', 3),

    // Double-send guard: same lead + same template inside this window needs a confirm.
    'cooldown_hours' => (int) env('MARKETING_COOLDOWN_HOURS', 24),

    // Optional global per-lead ceiling across all templates (0 disables the check).
    'per_lead_cap' => (int) env('MARKETING_PER_LEAD_CAP', 0),
    'per_lead_cap_days' => (int) env('MARKETING_PER_LEAD_CAP_DAYS', 7),

    // Rolling window the hourly ceiling is measured over.
    'hourly_window' => 3600,

    'recurring_enabled' => filter_var(env('MARKETING_RECURRING_ENABLED', true), FILTER_VALIDATE_BOOL),
    'recurring_max_per_run' => (int) env('MARKETING_RECURRING_MAX_PER_RUN', 500),

    'open_tracking' => filter_var(env('MARKETING_OPEN_TRACKING', true), FILTER_VALIDATE_BOOL),
    'click_tracking' => filter_var(env('MARKETING_CLICK_TRACKING', true), FILTER_VALIDATE_BOOL),

    // Unsubscribe tokens are single-purpose and expire; a click on a stale token
    // shows a friendly page rather than suppressing nothing.
    'unsubscribe_ttl_days' => (int) env('MARKETING_UNSUBSCRIBE_TTL_DAYS', 180),

    /*
    |--------------------------------------------------------------------------
    | HTML allow-list
    |--------------------------------------------------------------------------
    |
    | Template bodies are stored as HTML and mailed to real customers, so the
    | sanitizer is the only thing between a pasted-in builder export and a
    | script tag in a lead's inbox. Anything not listed here is stripped.
    |
    */

    'allowed_tags' => [
        'a', 'abbr', 'b', 'blockquote', 'br', 'code', 'col', 'colgroup', 'div', 'em',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'li', 'ol', 'p', 'pre', 'small',
        'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead',
        'tr', 'u', 'ul',
    ],

    'allowed_attrs' => [
        'a' => ['href', 'title', 'target', 'rel'],
        '*' => ['align', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'class',
                'color', 'colspan', 'height', 'href', 'rowspan', 'style', 'target', 'valign', 'width'],
    ],

    // Merge tags the renderer will substitute. Anything else is left literal, so a
    // typo in a template shows up as {{tag}} instead of a blank email.
    'merge_tags' => [
        'name', 'first_name', 'email', 'company', 'phone', 'source', 'status',
        'assigned_to_name', 'assigned_to_email', 'created_at', 'last_activity',
        'subject', 'agenda', 'followup_date', 'followup_time', 'followup_type',
        'meeting_link', 'meeting_platform', 'sender_name', 'sender_email',
        'sender_company', 'unsubscribe_url',
    ],

    // Pre-filled in the template editor so a new template starts from something
    // that renders. Not a merge source on its own.
    'sender_company' => env('MARKETING_SENDER_COMPANY', 'Iconic Pages'),

    /*
    |--------------------------------------------------------------------------
    | Segment grammar
    |--------------------------------------------------------------------------
    |
    | The only place a segment rule's field name is decided. The resolver has no
    | code path that takes a column name from the request, so a rule naming
    | anything outside these lists is rejected before a query is built.
    |
    */

    'segment_fields' => [
        'lead' => ['status', 'source', 'assigned_to', 'created_by', 'company', 'created_at',
                   'has_phone', 'has_email', 'extra.*'],
        'activity' => ['last_activity_days', 'days_since_note', 'status_changed_to_within'],
        'followup' => ['has_pending_followup', 'next_followup_within', 'followup_overdue_days',
                       'no_followup_in', 'followup_type', 'last_followup_status'],
        'email' => ['emailed_with_template', 'not_emailed_in_days', 'never_emailed',
                    'opened_last_within', 'never_opened', 'clicked', 'unsubscribed'],
    ],

    'segment_operators' => ['in', 'not_in', 'eq', 'neq', 'gt', 'lt', 'between',
                            'before', 'after', 'is_null', 'not_null'],

    /*
    | Each whitelisted field described for the builder: the words shown to a
    | person, the control that collects the value, and the operators that field
    | actually understands. segment_fields above remains the whitelist — a field
    | with no entry here is still a usable rule, it just has no pretty name.
    |
    | A "bool" control always answers the question its own label asks, so a
    | negative rule is labelled negatively ("Never been emailed" — Yes really
    | does mean never) and the resolver reads the field name as the condition.
    */
    'segment_field_meta' => [
        'status' => [
            'label' => 'Lead status', 'control' => 'enum', 'operators' => ['in', 'not_in', 'eq', 'neq'],
            'options' => ['new' => 'New', 'contacted' => 'Contacted', 'follow_up' => 'Follow-up',
                          'interested' => 'Interested', 'qualified' => 'Qualified', 'won' => 'Won',
                          'converted' => 'Converted', 'lost' => 'Lost'],
        ],
        'source' => ['label' => 'Lead source', 'control' => 'source', 'operators' => ['in', 'not_in', 'eq', 'neq', 'is_null', 'not_null']],
        'assigned_to' => ['label' => 'Assigned to', 'control' => 'user', 'operators' => ['in', 'not_in', 'eq', 'neq', 'is_null', 'not_null']],
        'created_by' => ['label' => 'Created by', 'control' => 'user', 'operators' => ['in', 'not_in', 'eq', 'neq', 'is_null', 'not_null']],
        'company' => ['label' => 'Company', 'control' => 'text', 'operators' => ['eq', 'neq', 'in', 'not_in', 'is_null', 'not_null']],
        'created_at' => ['label' => 'Added on', 'control' => 'date', 'operators' => ['between', 'before', 'after', 'is_null', 'not_null']],
        'has_email' => ['label' => 'Has an email address', 'control' => 'bool', 'operators' => ['eq']],
        'has_phone' => ['label' => 'Has a phone number', 'control' => 'bool', 'operators' => ['eq']],
        'extra.*' => ['label' => 'Custom field (from an import column)', 'control' => 'extra', 'operators' => ['eq', 'neq', 'is_null', 'not_null']],

        'last_activity_days' => ['label' => 'Days since any activity', 'control' => 'days', 'operators' => ['gt', 'lt']],
        'days_since_note' => ['label' => 'Days since a note', 'control' => 'days', 'operators' => ['gt', 'lt']],
        'status_changed_to_within' => [
            'label' => 'Status changed to', 'control' => 'status_days', 'operators' => ['eq'],
            'options' => ['contacted' => 'Contacted', 'interested' => 'Interested', 'qualified' => 'Qualified',
                          'won' => 'Won', 'converted' => 'Converted', 'lost' => 'Lost'],
        ],

        'has_pending_followup' => ['label' => 'Has a pending follow-up', 'control' => 'bool', 'operators' => ['eq']],
        'next_followup_within' => ['label' => 'Next follow-up due within', 'control' => 'days', 'operators' => ['lt', 'gt']],
        'followup_overdue_days' => ['label' => 'Follow-up overdue by at least', 'control' => 'days', 'operators' => ['lt', 'gt']],
        'no_followup_in' => ['label' => 'No follow-up in the last', 'control' => 'days', 'operators' => ['lt', 'gt']],
        'followup_type' => [
            'label' => 'Follow-up type', 'control' => 'enum', 'operators' => ['in', 'not_in'],
            'options' => ['call' => 'Call', 'email' => 'Email', 'meeting' => 'Meeting', 'visit' => 'Visit', 'other' => 'Other'],
        ],
        'last_followup_status' => [
            'label' => 'Follow-up status', 'control' => 'enum', 'operators' => ['in', 'not_in'],
            'options' => ['pending' => 'Pending', 'completed' => 'Completed', 'missed' => 'Missed', 'cancelled' => 'Cancelled'],
        ],

        'never_emailed' => ['label' => 'Never been emailed', 'control' => 'bool', 'operators' => ['eq']],
        'not_emailed_in_days' => ['label' => 'Days since the last email', 'control' => 'days', 'operators' => ['gt']],
        'emailed_with_template' => ['label' => 'Emailed with template', 'control' => 'template', 'operators' => ['in']],
        'opened_last_within' => ['label' => 'Recorded an open within (days)', 'control' => 'days', 'operators' => ['lt', 'gt']],
        'never_opened' => ['label' => 'No recorded email opens', 'control' => 'bool', 'operators' => ['eq']],
        'clicked' => ['label' => 'Has clicked a link', 'control' => 'bool', 'operators' => ['eq']],
        'unsubscribed' => ['label' => 'Is on the do-not-mail list', 'control' => 'bool', 'operators' => ['eq']],
    ],

    'segment_max_rules' => (int) env('MARKETING_SEGMENT_MAX_RULES', 20),
    'segment_max_groups' => (int) env('MARKETING_SEGMENT_MAX_GROUPS', 8),
    'segment_count_ttl' => (int) env('MARKETING_SEGMENT_COUNT_TTL', 600),

    // Lead values offered to the merge renderer. Keeping the list here means a
    // template asking for {{company}} and a bug report about it agree on the name.
    'lead_merge_fields' => ['name', 'first_name', 'email', 'company', 'phone', 'source', 'status', 'created_at'],

    // Transactional lead event mails. Routed onto marketing_smtp, never
    // suppression-gated, never delayed behind a campaign throttle.
    'lead_event_mails' => [
        \App\Mail\LeadMeetingInviteMail::class,
        \App\Mail\LeadMeetingRescheduledMail::class,
        \App\Mail\LeadMeetingCancelledMail::class,
    ],

    'lead_event_enabled' => filter_var(env('MARKETING_LEAD_EVENT_MAIL', true), FILTER_VALIDATE_BOOL),
];
