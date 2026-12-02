<?php

namespace App\Http\Controllers;

use App\Http\Requests\MarketingPreviewRequest;
use App\Http\Requests\MarketingQuickSendRequest;
use App\Http\Requests\MarketingTestSendRequest;
use App\Mail\MarketingTestMail;
use App\Models\Lead;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Services\EmailLogService;
use App\Services\MarketingAudienceResolver;
use App\Services\MarketingCampaignService;
use App\Services\MarketingTemplateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * The Email button on the leads screen.
 *
 * Deliberately thin: every decision about who may be mailed and what they
 * receive lives in MarketingCampaignService, so this controller and the cron
 * command cannot drift apart.
 */
class LeadEmailController extends Controller
{
    public function __construct(
        private readonly MarketingCampaignService $campaigns,
        private readonly MarketingAudienceResolver $resolver,
        private readonly MarketingTemplateRenderer $renderer,
        private readonly EmailLogService $transport,
    ) {
    }

    /**
     * Templates the picker may show. A salesperson only ever sees the list;
     * editing lives behind email_marketing.templates.
     */
    public function templates(): JsonResponse
    {
        $templates = MarketingTemplate::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'subject', 'description', 'followup_event']);

        return response()->json([
            'templates' => $templates->map(fn (MarketingTemplate $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'subject' => $t->subject,
                'description' => $t->description,
                'event' => $t->followup_event,
            ])->all(),
            'enabled' => (bool) config('marketing.enabled'),
            'sync_limit' => (int) config('marketing.sync_send_max', 3),
        ]);
    }

    /**
     * Render the mail as the first mailable lead would receive it, plus an honest
     * count of who actually gets it. The count comes from the same evaluate()
     * pass the send uses, so "will send to 2 of 3" is not a guess — and when the
     * target is a filter or a segment rather than ticked rows, it is the same
     * resolver call with the same audience array, which is what lets the modal
     * name a number it cannot be wrong about.
     */
    public function preview(MarketingPreviewRequest $request): JsonResponse
    {
        $template = MarketingTemplate::active()->findOrFail($request->templateId());
        $audience = $request->audience();

        $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $this->actor());

        $plan = $this->campaigns->preview(
            $template,
            $audience,
            $this->actor(),
            $request->ignoreCooldown(),
            // A whole filter or segment is counted in SQL, not enumerated: the
            // per-lead filtering is reported as what the queued send will do.
            $request->targetsWholeAudience(),
            $request->confirmThreshold(),
        );

        if ($plan['sample'] === null) {
            return response()->json(['error' => 'None of those leads are yours to mail.'], 422);
        }

        $payload = $this->renderer->payload($plan['sample'], null, $this->actor());

        return response()->json([
            'subject' => $this->renderer->renderSubject((string) $template->subject, $payload),
            'html' => $this->renderer->renderBody((string) $template->html_body, $payload),
            'to' => (string) $plan['sample']->email,
            'total' => $plan['total'],
            'sendable' => $plan['sendable'],
            'skipped' => $plan['skipped'],
            'cooldown' => $plan['cooldown'],
            'remaining_daily' => $plan['remaining_daily'],
            'inline_limit' => (int) config('marketing.sync_send_max', 3),
            'confirm_threshold' => $plan['threshold'],
            'confirm_required' => $plan['confirm_required'],
        ]);
    }

    /**
     * One-click send. Small selections go out before the response returns;
     * larger ones leave a campaign in `sending` and cron drains it.
     */
    public function send(MarketingQuickSendRequest $request): RedirectResponse|JsonResponse
    {
        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off.');

        $json = $request->wantsJson() || $request->ajax();
        $template = MarketingTemplate::active()->findOrFail($request->templateId());
        $audience = $request->audience();

        $this->resolver->assertSegmentsUsable((array) ($audience['segment_ids'] ?? []), $this->actor());

        // The count is re-resolved here rather than trusted from the preview:
        // the leads may have moved out of scope between the two requests, and an
        // unconfirmed blast sized from stale numbers is exactly the mistake this
        // guard exists to stop.
        if ($request->targetsWholeAudience() && ! $request->boolean('confirmed')) {
            $total = $this->resolver->count($audience, $this->actor());

            if ($total > $request->confirmThreshold()) {
                $error = sprintf(
                    'This matches %d leads, over the %d-an-hour this mailbox will carry. Nothing was sent. '
                    .'Press Email again and confirm to queue the send in batches.',
                    $total,
                    $request->confirmThreshold()
                );

                if ($json) {
                    return response()->json(['success' => false, 'error' => $error], 422);
                }

                return back()->with('error', $error);
            }
        }

        $result = $this->campaigns->quickSend(
            $template,
            $request->leadIds(),
            $this->actor(),
            $request->ignoreCooldown(),
            $request->targetsWholeAudience() ? $audience : [],
        );

        $selected = $result['sendable'] + count($result['skipped']);

        if ($result['sendable'] === 0) {
            $error = 'Nothing to send — all '.$selected.' lead(s) were filtered out as invalid, duplicate, suppressed or recently mailed.';

            if ($json) {
                return response()->json(['success' => false, 'error' => $error], 422);
            }

            return back()->with('error', $error);
        }

        if (! $result['delivered']) {
            $message = sprintf(
                'Queued %d of %d leads for "%s". They go out over the next few minutes.',
                $result['sendable'],
                $selected,
                $template->name
            );

            if ($json) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => ['sendable' => $result['sendable'], 'selected' => $selected],
                ]);
            }

            return back()->with('success', $message);
        }

        $message = sprintf(
            'Sent "%s" to %d of %d leads%s.',
            $template->name,
            $result['sendable'],
            $selected,
            $result['cooldown'] !== [] ? ' — '.$this->cooldownNote($result['cooldown']) : ''
        );

        if ($json) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['sendable' => $result['sendable'], 'selected' => $selected],
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Send the rendered template to one address, usually the actor's own inbox.
     * Merge values come from a real lead so the test matches a live send.
     */
    public function test(MarketingTestSendRequest $request): RedirectResponse|JsonResponse
    {
        abort_unless(config('marketing.enabled'), 403, 'Lead email is switched off.');

        $json = $request->wantsJson() || $request->ajax();
        $template = MarketingTemplate::active()->findOrFail((int) $request->input('marketing_template_id'));

        $audience = $request->filled('lead_id')
            ? ['lead_ids' => [(int) $request->input('lead_id')]]
            : [];

        // Resolver first, not Lead::find(): a test must not let someone read a
        // lead outside their data scope through its merge tags.
        $lead = $this->resolver->query($audience, $this->actor())->orderBy('leads.id')->first();

        $payload = $this->renderer->payload($lead ?: new Lead(['name' => 'there']), null, $this->actor());

        $mailable = new MarketingTestMail(
            (string) $request->input('address'),
            $this->renderer->renderSubject((string) $template->subject, $payload),
            $this->renderer->renderBody((string) $template->html_body, $payload),
        );

        try {
            $this->transport->deliver($mailable);
        } catch (\Throwable $e) {
            report($e);
            $error = 'The test could not be sent: '.$e->getMessage();

            if ($json) {
                return response()->json(['success' => false, 'error' => $error], 422);
            }

            return back()->with('error', $error);
        }

        $message = 'Test email sent to '.$request->input('address').'.';

        if ($json) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    private function cooldownNote(array $cooldownIds): string
    {
        return sprintf(
            '%d skipped by the cooldown guard — resend with "ignore cooldown" to override',
            count($cooldownIds)
        );
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
