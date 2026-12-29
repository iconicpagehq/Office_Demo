<?php

namespace App\Http\Controllers\AppApi\Concerns;

use App\Models\Brand;
use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadNote;
use App\Models\Project;
use App\Models\Service;
use App\Models\Task;

/**
 * One serializer per domain model. List and detail endpoints share these so a
 * field name never differs between screens in the Android app.
 */
trait SerializesDomain
{
    protected function leadPayload(Lead $lead, bool $detailed = false): array
    {
        $payload = [
            'id' => $lead->id,
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'company' => $lead->company,
            'source' => $lead->source,
            'status' => $lead->status,
            'status_label' => str_replace('_', ' ', ucfirst((string) $lead->status)),
            'assigned_to' => $lead->assigned_to,
            'assigned_user' => $this->userBrief($lead->relationLoaded('assignedUser') ? $lead->assignedUser : null),
            'created_by' => $lead->created_by,
            'created_by_user' => $this->userBrief($lead->relationLoaded('creator') ? $lead->creator : null),
            'extra_fields' => $lead->extra_fields ?? [],
            'converted_to_customer_id' => $lead->converted_to_customer_id,
            'created_at' => $this->iso($lead->created_at),
            'updated_at' => $this->iso($lead->updated_at),
        ];

        if ($detailed) {
            $payload['formatted_extra_fields'] = $lead->formatted_extra_fields;
            $payload['notes'] = $lead->relationLoaded('notes')
                ? $lead->notes->map(fn (LeadNote $note) => $this->leadNotePayload($note))->values()
                : [];
            $payload['followups'] = $lead->relationLoaded('followups')
                ? $lead->followups->map(fn (LeadFollowup $followup) => $this->followupPayload($followup))->values()
                : [];
            $payload['activities'] = $lead->relationLoaded('activities')
                ? $lead->activities->map(fn ($activity) => [
                    'id' => $activity->id,
                    'activity_type' => $activity->activity_type,
                    'description' => $activity->description,
                    'user' => $this->userBrief($activity->relationLoaded('user') ? $activity->user : null),
                    'created_at' => $this->iso($activity->created_at),
                ])->values()
                : [];
        }

        return $payload;
    }

    protected function leadNotePayload(LeadNote $note): array
    {
        return [
            'id' => $note->id,
            'note' => $note->note,
            'is_internal' => (bool) $note->is_internal,
            'user' => $this->userBrief($note->relationLoaded('user') ? $note->user : null),
            'created_at' => $this->iso($note->created_at),
        ];
    }

    protected function followupPayload(LeadFollowup $followup): array
    {
        return [
            'id' => $followup->id,
            'lead_id' => $followup->lead_id,
            'followup_date' => $this->iso($followup->followup_date),
            'followup_type' => $followup->followup_type,
            'description' => $followup->description,
            'agenda' => $followup->agenda,
            'meeting_link' => $followup->meeting_link,
            'meeting_platform' => $followup->meeting_platform,
            'status' => $followup->status,
            'completed_at' => $this->iso($followup->completed_at),
            'is_overdue' => $followup->isOverdue(),
            'user' => $this->userBrief($followup->relationLoaded('user') ? $followup->user : null),
            'created_at' => $this->iso($followup->created_at),
        ];
    }

    protected function customerPayload(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'company' => $customer->company,
            'brands' => $customer->brands_list,
            'address' => $customer->address,
            'status' => $customer->status,
            'portal_enabled' => (bool) $customer->portal_enabled,
            'designated_person' => $customer->designated_person,
            'assigned_to' => $customer->assigned_to,
            'assigned_person' => $this->userBrief($customer->relationLoaded('assignedPerson') ? $customer->assignedPerson : null),
            'created_by' => $customer->created_by,
            'created_by_user' => $this->userBrief($customer->relationLoaded('creator') ? $customer->creator : null),
            'created_at' => $this->iso($customer->created_at),
            'updated_at' => $this->iso($customer->updated_at),
        ];
    }

    protected function projectPayload(Project $project, bool $detailed = false): array
    {
        $total = (int) ($project->total_tasks_count ?? 0);
        $completed = (int) ($project->completed_tasks_count ?? 0);

        $payload = [
            'id' => $project->id,
            'title' => $project->title,
            'description' => $project->description,
            'client_name' => $project->client_name,
            'customer_id' => $project->customer_id,
            'customer' => $project->relationLoaded('customer') && $project->customer
                ? ['id' => $project->customer->id, 'name' => $project->customer->name]
                : null,
            'client_visible' => (bool) $project->client_visible,
            'client_update' => $project->client_update,
            'client_updated_at' => $this->iso($project->client_updated_at),
            'department' => $project->department,
            'status' => $project->status,
            'status_label' => str_replace('_', ' ', ucfirst((string) $project->status)),
            'color' => $project->color,
            'due_date' => $this->dateOnly($project->due_date),
            'is_overdue' => $project->isOverdue(),
            'progress' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
            'tasks_total' => $total,
            'tasks_completed' => $completed,
            'created_at' => $this->iso($project->created_at),
            'updated_at' => $this->iso($project->updated_at),
        ];

        if ($detailed && $project->relationLoaded('tasks')) {
            $payload['tasks'] = $project->tasks
                ->map(fn (Task $task) => $this->taskPayload($task))
                ->values();
        }

        return $payload;
    }

    protected function taskPayload(Task $task, bool $detailed = false): array
    {
        $payload = [
            'id' => $task->id,
            'formatted_id' => $task->formatted_id,
            'title' => $task->title,
            'description' => $task->description,
            'expected_outcomes' => $task->expected_outcomes,
            'project_id' => $task->project_id,
            'project' => $task->relationLoaded('project') && $task->project
                ? ['id' => $task->project->id, 'title' => $task->project->title]
                : null,
            'project_name' => $task->project_name,
            'assigned_to' => $task->assigned_to,
            'assignee' => $this->userBrief($task->relationLoaded('assignee') ? $task->assignee : null),
            'assigned_by' => $task->assigned_by,
            'creator' => $this->userBrief($task->relationLoaded('creator') ? $task->creator : null),
            'department' => $task->department,
            'priority' => $task->priority,
            'priority_label' => $task->priorityLabel(),
            'status' => $task->status,
            'status_label' => $task->statusLabel(),
            'start_date' => $this->dateOnly($task->start_date),
            'due_date' => $this->dateOnly($task->due_date),
            'progress' => (int) $task->progress,
            'review_required' => (bool) $task->review_required,
            'is_escalated' => (bool) $task->is_escalated,
            'is_overdue' => $task->isOverdue(),
            'time_spent' => $task->formattedTimeSpent(),
            'completed_at' => $this->iso($task->completed_at),
            'created_at' => $this->iso($task->created_at),
            'updated_at' => $this->iso($task->updated_at),
        ];

        if ($detailed) {
            $payload['subtasks'] = $task->relationLoaded('subtasks')
                ? $task->subtasks->map(fn ($subtask) => [
                    'id' => $subtask->id,
                    'title' => $subtask->title,
                    'is_completed' => (bool) $subtask->is_completed,
                    'assigned_to' => $subtask->assigned_to,
                    'sort_order' => (int) $subtask->sort_order,
                ])->values()
                : [];
            $payload['comments'] = $task->relationLoaded('comments')
                ? $task->comments->map(fn ($comment) => $this->taskCommentPayload($comment))->values()
                : [];
            $payload['collaborators'] = $task->relationLoaded('collaboratorUsers')
                ? $task->collaboratorUsers->map(fn ($user) => $this->userBrief($user))->values()
                : [];
            $payload['attachments'] = $task->relationLoaded('attachments')
                ? $task->attachments->map(fn ($attachment) => [
                    'id' => $attachment->id,
                    'file_name' => $attachment->file_name ?? $attachment->original_name ?? null,
                    'file_size' => $attachment->file_size ?? null,
                    'mime_type' => $attachment->mime_type ?? null,
                    'uploaded_by' => $this->userBrief($attachment->relationLoaded('user') ? $attachment->user : null),
                    'created_at' => $this->iso($attachment->created_at),
                ])->values()
                : [];
        }

        return $payload;
    }

    protected function taskCommentPayload($comment): array
    {
        return [
            'id' => $comment->id,
            'comment' => $comment->comment ?? $comment->body ?? null,
            'parent_id' => $comment->parent_id ?? null,
            'user' => $this->userBrief($comment->relationLoaded('user') ? $comment->user : null),
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn ($reply) => $this->taskCommentPayload($reply))->values()
                : [],
            'created_at' => $this->iso($comment->created_at),
        ];
    }

    protected function invoicePayload(Invoice $invoice, bool $detailed = false): array
    {
        $paid = (float) ($invoice->paid_amount ?? ($invoice->relationLoaded('payments') ? $invoice->payments->sum('amount') : 0));
        $total = (float) $invoice->total_amount;

        $payload = [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer_id' => $invoice->customer_id,
            'customer' => $invoice->relationLoaded('customer') && $invoice->customer
                ? ['id' => $invoice->customer->id, 'name' => $invoice->customer->name, 'email' => $invoice->customer->email]
                : null,
            'brand' => $invoice->brand,
            'invoice_date' => $this->dateOnly($invoice->invoice_date),
            'due_date' => $this->dateOnly($invoice->due_date),
            'subtotal' => (float) $invoice->subtotal,
            'tax_amount' => (float) $invoice->tax_amount,
            'discount_amount' => (float) $invoice->discount_amount,
            'total_amount' => $total,
            'paid_amount' => round($paid, 2),
            'remaining_amount' => round(max(0, $total - $paid), 2),
            'status' => $invoice->status,
            'status_label' => ucfirst((string) $invoice->status),
            'is_overdue' => $invoice->isOverdue(),
            'is_recurring' => (bool) $invoice->is_recurring,
            'payment_terms' => $invoice->payment_terms,
            'notes' => $invoice->notes,
            'created_at' => $this->iso($invoice->created_at),
            'updated_at' => $this->iso($invoice->updated_at),
        ];

        if ($detailed) {
            $payload['items'] = $invoice->relationLoaded('items')
                ? $invoice->items->map(fn ($item) => [
                    'id' => $item->id,
                    'service_id' => $item->service_id,
                    'service' => $item->relationLoaded('service') && $item->service
                        ? ['id' => $item->service->id, 'name' => $item->service->name]
                        : null,
                    'description' => $item->description,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'total' => (float) $item->total,
                ])->values()
                : [];
            $payload['payments'] = $invoice->relationLoaded('payments')
                ? $invoice->payments->map(fn (InvoicePayment $payment) => $this->paymentPayload($payment))->values()
                : [];
        }

        return $payload;
    }

    protected function paymentPayload(InvoicePayment $payment): array
    {
        return [
            'id' => $payment->id,
            'amount' => (float) $payment->amount,
            'payment_date' => $this->dateOnly($payment->payment_date),
            'payment_method' => $payment->payment_method,
            'reference_number' => $payment->reference_number,
            'notes' => $payment->notes,
            'created_at' => $this->iso($payment->created_at),
        ];
    }

    protected function expensePayload(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'description' => $expense->description,
            'amount' => (float) $expense->amount,
            'expense_date' => $this->dateOnly($expense->expense_date),
            'status' => $expense->status,
            'category_id' => $expense->category_id,
            'category' => $expense->relationLoaded('category') && $expense->category
                ? ['id' => $expense->category->id, 'name' => $expense->category->name]
                : null,
            'ai_tool' => $expense->ai_tool,
            'user' => $this->userBrief($expense->relationLoaded('user') ? $expense->user : null),
            'receipt_url' => $this->fileUrl($expense->receipt),
            'rejection_reason' => $expense->rejection_reason,
            'approved_at' => $this->iso($expense->approved_at),
            'created_at' => $this->iso($expense->created_at),
        ];
    }

    protected function contentPostPayload(ContentPost $post, string $mediaBase = '/api/v1/admin/content/media'): array
    {
        // Staff still see what was saved, so they can correct it.
        $forClient = str_starts_with($mediaBase, '/api/v1/client/');
        $link = fn (?string $url) => $forClient ? $this->withoutCredentials($this->webUrl($url)) : $this->webUrl($url);

        return [
            'id' => $post->id,
            'title' => $post->title,
            'post_type' => $post->post_type,
            'post_type_label' => $post->postTypeLabel(),
            'caption' => $post->caption,
            'hashtags' => $post->hashtags,
            'scheduled_at' => $this->iso($post->scheduled_at),
            'published_at' => $this->iso($post->published_at),
            'timezone' => $post->timezone,
            'status' => $post->status,
            'status_label' => $post->statusLabel(),
            'client_visible' => (bool) $post->client_visible,
            'client_id' => $post->client_id,
            'client' => $post->relationLoaded('client') && $post->client
                ? ['id' => $post->client->id, 'name' => $post->client->name]
                : null,
            'brand_id' => $post->brand_id,
            'brand' => $post->relationLoaded('brand') && $post->brand
                ? ['id' => $post->brand->id, 'name' => $post->brand->name, 'color' => $post->brand->color]
                : null,
            'assignee' => $this->userBrief($post->relationLoaded('assignee') ? $post->assignee : null),
            'reviewer' => $this->userBrief($post->relationLoaded('reviewer') ? $post->reviewer : null),
            'published_url' => $link($post->published_url),
            // Only web links: the client portal renders this as a clickable href.
            'drive_link' => $link($post->drive_link),
            'media' => $post->relationLoaded('media')
                ? $post->media->map(fn (ContentMedia $media) => $this->mediaPayload($media, $mediaBase))->values()
                : [],
            'platform_schedules' => $post->relationLoaded('platformSchedules')
                ? $post->platformSchedules->map(fn ($schedule) => [
                    'id' => $schedule->id,
                    'platform' => $schedule->platform,
                    'scheduled_at' => $this->iso($schedule->scheduled_at),
                    'status' => $schedule->status,
                    'published_at' => $this->iso($schedule->published_at),
                    'published_url' => $link($schedule->published_url),
                ])->values()
                : [],
            'created_at' => $this->iso($post->created_at),
            'updated_at' => $this->iso($post->updated_at),
        ];
    }

    /** Links are rendered as clickable hrefs, so only http(s) passes. */
    /** Null for a link that carries a username or password. */
    protected function withoutCredentials(?string $url): ?string
    {
        // Browsers drop tabs and newlines and read a backslash as a slash.
        $seen = str_replace(["\t", "\r", "\n", '\\'], ['', '', '', '/'], trim((string) $url));

        return preg_match('~^[a-z][a-z0-9+.-]*:/*[^/?#]*@~i', $seen) && ! str_starts_with(strtolower($seen), 'mailto:')
            ? null
            : $url;
    }

    private function webUrl(?string $url): ?string
    {
        return preg_match('#^https?://#i', (string) $url) ? $url : null;
    }

    protected function mediaPayload(ContentMedia $media, string $base): array
    {
        return [
            'id' => $media->id,
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'media_type' => $media->media_type,
            'file_size' => (int) $media->file_size,
            'formatted_size' => $media->formattedFileSize(),
            'caption' => $media->caption,
            'preview_url' => url($base . '/' . $media->id),
            'download_url' => url($base . '/' . $media->id . '/download'),
        ];
    }

    protected function brandPayload(Brand $brand): array
    {
        return [
            'id' => $brand->id,
            'name' => $brand->name,
            'customer_id' => $brand->customer_id,
            'website' => $brand->website,
            'industry' => $brand->industry,
            'color' => $brand->primary_color,
            'is_active' => (bool) $brand->is_active,
        ];
    }

    protected function servicePayload(Service $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'description' => $service->description,
            'rate' => (float) $service->rate,
            'frequency' => $service->frequency,
            'is_active' => (bool) $service->is_active,
        ];
    }
}