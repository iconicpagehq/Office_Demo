<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasCampaignAudience;
use App\Models\MarketingCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * The campaign wizard, in whichever order the steps were filled in.
 *
 * One request for all four outcomes — save as a draft, send now, schedule once,
 * repeat on a cadence — because they differ only in what happens to the row
 * after the audience and the template are agreed. Splitting them would mean
 * four definitions of "a valid audience", which is the part that must not
 * disagree with the send.
 */
class StoreMarketingCampaignRequest extends FormRequest
{
    use HasCampaignAudience;

    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.create') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return array_merge($this->campaignAudienceRules(), [
            'name' => 'required|string|max:150',
            'marketing_template_id' => 'required|integer|exists:marketing_templates,id',
            'notes' => 'nullable|string|max:1000',
            'open_tracking' => 'nullable|boolean',
            'click_tracking' => 'nullable|boolean',

            // `send` is the only action that lets anyone out of the wizard with
            // mail already left the building, so it is the one that needs the
            // same typed confirm the leads-screen modal asks for.
            'action' => 'required|in:draft,send,schedule,repeat',
            'confirmed' => 'nullable|boolean',
            'scheduled_at' => 'nullable|required_if:action,schedule|date',
            'recurrence' => 'nullable|required_if:action,repeat|in:'.implode(',', [
                MarketingCampaign::RECURRENCE_WEEKLY,
                MarketingCampaign::RECURRENCE_BIWEEKLY,
                MarketingCampaign::RECURRENCE_MONTHLY,
            ]),
            'recurrence_time' => 'nullable|required_if:action,repeat|date_format:H:i',
        ]);
    }

    public function action(): string
    {
        return (string) $this->input('action');
    }

    public function templateId(): int
    {
        return (int) $this->input('marketing_template_id');
    }

    public function scheduledAt(): ?Carbon
    {
        return $this->action() === 'schedule'
            ? Carbon::parse((string) $this->input('scheduled_at'))
            : null;
    }

    public function openTracking(): bool
    {
        return $this->boolean('open_tracking') && (bool) config('marketing.open_tracking', false);
    }

    public function clickTracking(): bool
    {
        return $this->boolean('click_tracking') && (bool) config('marketing.click_tracking', false);
    }

    /**
     * The cadence as it is stored on the row: definition only, no pointer.
     * scheduleNextRun() works out when the first run falls.
     *
     * @return array{recurrence: string|null, recurrence_time: string|null}
     */
    public function cadence(): array
    {
        if ($this->action() !== 'repeat') {
            return ['recurrence' => null, 'recurrence_time' => null];
        }

        return [
            'recurrence' => (string) $this->input('recurrence'),
            'recurrence_time' => (string) $this->input('recurrence_time'),
        ];
    }
}
