<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\MarketingCampaignRecipient;
use App\Models\User;
use App\Support\MarketingHtmlSanitizer;

/**
 * Merge tags, and nothing else.
 *
 * The body is substituted with strtr over a frozen payload — it never goes
 * through the Blade compiler. That is the whole reason a template author cannot
 * write {{ App\Models\User::all() }} or @php and have it run against a customer
 * mailing list.
 */
class MarketingTemplateRenderer
{
    public function __construct(private readonly MarketingHtmlSanitizer $sanitizer)
    {
    }

    /**
     * Values for one recipient. Frozen onto the recipient row at prepare time,
     * so a lead edited mid-send cannot change what a later row says.
     *
     * @return array<string, string>
     */
    public function payload(Lead $lead, ?LeadFollowup $followup = null, ?User $sender = null): array
    {
        $name = trim((string) $lead->name) ?: 'there';

        $payload = [
            'name' => $name,
            'first_name' => preg_split('/\s+/', $name)[0] ?? $name,
            'email' => (string) $lead->email,
            'company' => trim((string) $lead->company),
            'phone' => trim((string) $lead->phone),
            'source' => ucfirst(str_replace('_', ' ', (string) $lead->source)),
            'status' => ucfirst(str_replace('_', ' ', (string) $lead->status)),
            'created_at' => $lead->created_at?->format('d M Y') ?? '',
            'last_activity' => $lead->activities()->latest('created_at')->value('created_at')?->format('d M Y') ?? '',
        ];

        $assigned = $followup?->user ?? $lead->assignedUser;

        $payload['assigned_to_name'] = trim((string) ($assigned?->name ?? ''));
        $payload['assigned_to_email'] = trim((string) ($assigned?->email ?? ''));

        if ($followup !== null) {
            $payload['subject'] = trim((string) $followup->agenda) ?: 'our meeting';
            $payload['agenda'] = trim((string) $followup->agenda);
            $payload['followup_date'] = $followup->followup_date?->format('l, F j, Y') ?? '';
            $payload['followup_time'] = $followup->followup_date?->format('g:i A') ?? '';
            $payload['followup_type'] = ucfirst((string) $followup->followup_type);
            $payload['meeting_link'] = (string) ($followup->meeting_link ?? '');
            $payload['meeting_platform'] = (string) ($followup->meeting_platform ?? '');
        }

        if ($sender !== null) {
            $payload['sender_name'] = trim((string) $sender->name);
            $payload['sender_email'] = trim((string) $sender->email);
        }

        $payload['sender_company'] = (string) config('marketing.sender_company', config('app.name'));

        return array_intersect_key($payload, $this->allowedTagsWithExtras());
    }

    /**
     * @param  array<string, string>  $payload
     */
    public function renderSubject(string $subject, array $payload): string
    {
        $rendered = $this->replace($subject, $payload, false);

        // Subjects are plain text. Collapsing whitespace here is what stops a
        // template written across two lines from mailing a broken header.
        $rendered = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($rendered), ENT_QUOTES, 'UTF-8'));

        $rendered = trim((string) $rendered);

        // An empty subject is a spam-filter hit, so it gets a fallback rather
        // than a silent success.
        return $rendered !== '' ? $rendered : (string) config('app.name');
    }

    /**
     * @param  array<string, string>  $payload
     */
    public function renderBody(string $html, array $payload): string
    {
        // Sanitise first, substitute second. If a merge value contained markup it
        // would be escaped below anyway, but the order also means an attacker
        // cannot break a tag by smuggling a quote through a company name.
        return $this->replace($this->sanitizer->clean($html), $payload, true);
    }

    /**
     * Substitute {{tag}} occurrences.
     *
     * A pattern over exact tag names, never a template engine: text between the
     * braces that is not a known tag — @php, {{ config('app.name') }}, anything
     * a template author pastes from a forum — is left as literal characters.
     * That is the whole defence against a template body becoming code execution.
     */
    private function replace(string $text, array $payload, bool $escape): string
    {
        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $matches) use ($payload, $escape): string {
                if (! array_key_exists($matches[1], $payload)) {
                    return $matches[0];
                }

                $value = (string) $payload[$matches[1]];

                return $escape
                    ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    : $value;
            },
            $text
        );

        return $rendered ?? $text;
    }

    /**
     * Render one recipient row from its frozen payload.
     *
     * @return array{subject: string, html: string}
     */
    public function forRecipient(
        MarketingCampaignRecipient $recipient,
        string $subjectTemplate,
        string $bodyTemplate,
        string $unsubscribeUrl,
    ): array {
        $payload = $recipient->merge_payload ?? [];
        $payload['unsubscribe_url'] = $unsubscribeUrl;

        return [
            'subject' => $this->renderSubject($subjectTemplate, $payload),
            'html' => $this->renderBody($bodyTemplate, $payload),
        ];
    }

    /**
     * Tags a template may use, for the editor helper and the validator.
     *
     * @return list<string>
     */
    public function availableTags(): array
    {
        return array_values($this->allowedTagsWithExtras());
    }

    /**
     * @return array<string, mixed>
     */
    private function allowedTagsWithExtras(): array
    {
        return array_flip((array) config('marketing.merge_tags', []));
    }
}
