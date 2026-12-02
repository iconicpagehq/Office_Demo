<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasCampaignAudience;
use App\Models\Automation;
use App\Models\MarketingTemplate;
use App\Models\WaTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Creating or editing a rule — the only request in this module that writes
 * something that runs without a person watching it.
 *
 * Three things are checked here rather than in the controller because they all
 * have to hold before a row exists: the step list must reduce to the closed
 * vocabulary (Automation::normaliseSteps, so the stored JSON can never carry a
 * key the runner would interpret), the templates it names must be real, and the
 * audience must be *named*. An empty audience means "every lead I can see",
 * which is a reasonable answer for a send someone is watching and an unreasonable
 * one for a sequence that repeats next month.
 */
class StoreAutomationRequest extends FormRequest
{
    /** The trait's own after-hook, kept callable so this class can add its own. */
    use HasCampaignAudience {
        withValidator as private validateCampaignAudience;
    }

    public function authorize(): bool
    {
        $permission = $this->isMethod('POST') ? 'automations.create' : 'automations.edit';

        return $this->user()?->can($permission) ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return array_merge($this->campaignAudienceRules(), [
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'trigger' => ['required', 'in:'.implode(',', Automation::TRIGGERS)],
            'trigger_config' => 'nullable|array',
            'trigger_config.from' => 'nullable|string|max:40',
            'trigger_config.to' => 'nullable|string|max:40',
            'trigger_config.followup_type' => ['nullable', 'in:'.implode(',', Automation::FOLLOWUP_TYPES)],
            'steps' => 'required|array|max:'.config('automation.max_steps', 12),
            'entry_rule' => ['required', 'in:'.implode(',', Automation::ENTRY_RULES)],
            'rejoin_after_days' => 'nullable|integer|min:1|max:365',
            'status' => ['nullable', 'in:'.implode(',', [Automation::STATUS_DRAFT, Automation::STATUS_ACTIVE])],
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateCampaignAudience($validator);

        $validator->after(function (Validator $v): void {
            if ((string) $this->input('entry_rule') === Automation::ENTRY_REJOIN && ! $this->filled('rejoin_after_days')) {
                $v->errors()->add('rejoin_after_days', 'Say how many days have to pass before the same lead may rejoin.');
            }

            try {
                $steps = Automation::normaliseSteps((array) $this->input('steps', []));
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    $v->errors()->add($key, $messages[0] ?? 'Invalid step.');
                }

                return;
            }

            $this->assertTemplatesExist($steps, $v);
        });
    }

    /**
     * A step that names a deleted template is not a validation failure — people
     * delete templates — but a rule saved against an id that never existed is a
     * typo, and it would look healthy until the first lead reached that step.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    private function assertTemplatesExist(array $steps, Validator $v): void
    {
        $email = [];
        $wa = [];

        foreach ($steps as $step) {
            if (($step['type'] ?? null) === Automation::STEP_SEND_EMAIL) {
                $email[] = (int) $step['template_id'];
            }

            if (($step['type'] ?? null) === Automation::STEP_SEND_WHATSAPP) {
                $wa[] = (int) $step['wa_template_id'];
            }
        }

        if ($email !== []) {
            $found = MarketingTemplate::query()->whereIn('id', $email)->pluck('id')->all();

            if (count($found) !== count(array_unique($email))) {
                $v->errors()->add('steps', 'One of the email templates no longer exists.');
            }
        }

        if ($wa !== []) {
            $found = WaTemplate::query()->whereIn('id', $wa)->pluck('id')->all();

            if (count($found) !== count(array_unique($wa))) {
                $v->errors()->add('steps', 'One of the WhatsApp snippets no longer exists.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function automationPayload(): array
    {
        $trigger = (string) $this->input('trigger');
        $allowed = Automation::configKeysFor($trigger);

        $config = [];

        foreach ($allowed as $key) {
            $value = trim((string) Arr::get($this->input('trigger_config', []), $key, ''));

            if ($value !== '') {
                $config[$key] = $value;
            }
        }

        return [
            'name' => trim((string) $this->input('name')),
            'description' => $this->filled('description') ? trim((string) $this->input('description')) : null,
            'trigger' => $trigger,
            'trigger_config' => $config,
            'steps' => Automation::normaliseSteps((array) $this->input('steps', [])),
            'audience' => $this->campaignAudience(),
            'entry_rule' => (string) $this->input('entry_rule'),
            // 0 means "not applicable": the column is NOT NULL so a row cannot
            // hold a half-written rejoin.
            'rejoin_after_days' => (string) $this->input('entry_rule') === Automation::ENTRY_REJOIN
                ? (int) $this->input('rejoin_after_days')
                : 0,
        ];
    }
}
