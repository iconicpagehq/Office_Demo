<?php

namespace App\Services\Assistant\Tools;

use App\Models\Lead;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use App\Services\LeadHierarchyService;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

/**
 * Prepares a change to a lead. Nothing is saved here: the admin reads the card
 * and presses Confirm, and the screen then calls the same API the Leads pages
 * use, so permissions, validation, logs and automations stay as they are.
 */
class ChangeLead extends Tool
{
    private const ACTIONS = ['status', 'note', 'followup', 'create', 'reassign'];

    /** Meetings are left out: booking one emails the lead. */
    private const FOLLOWUP_TYPES = ['call', 'email', 'whatsapp', 'visit', 'other'];

    public function name(): string
    {
        return 'change_lead';
    }

    protected function description(): string
    {
        return 'Prepare one change to a lead for the admin to confirm. action: status (lead_id, status), note (lead_id, note), '
            .'followup (lead_id, followup_date, followup_type, optional note), create (name, email, optional phone, company, source, employee_id), '
            .'reassign (lead_id, employee_id). Find lead_id with get_leads search and employee_id with find_records. '
            .'Status values: new, contacted = Called, follow_up = Called not picked, interested = Zoom meet done, qualified = Quotation proposal sent, won, lost = Dead.';
    }

    protected function properties(): array
    {
        return [
            'action' => ['type' => 'string', 'enum' => self::ACTIONS],
            'lead_id' => ['type' => 'integer'],
            'status' => ['type' => 'string', 'enum' => array_keys(GetLeads::STATUSES)],
            'note' => ['type' => 'string'],
            'followup_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM. Ask if the time was not given.'],
            'followup_type' => ['type' => 'string', 'enum' => self::FOLLOWUP_TYPES],
            'name' => ['type' => 'string'],
            'email' => ['type' => 'string'],
            'phone' => ['type' => 'string'],
            'company' => ['type' => 'string'],
            'source' => ['type' => 'string'],
            'employee_id' => ['type' => 'integer'],
        ];
    }

    protected function required(): array
    {
        return ['action'];
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(self::ACTIONS)],
            'lead_id' => ['required_unless:action,create', 'integer'],
            'status' => ['required_if:action,status', Rule::in(array_keys(GetLeads::STATUSES))],
            'note' => ['required_if:action,note', 'string', 'max:1000'],
            'followup_date' => ['required_if:action,followup', 'date_format:Y-m-d H:i'],
            'followup_type' => ['required_if:action,followup', Rule::in(self::FOLLOWUP_TYPES)],
            'name' => ['required_if:action,create', 'string', 'max:255'],
            'email' => ['required_if:action,create', 'email', 'max:255'],
            'phone' => ['string', 'max:30'],
            'company' => ['string', 'max:255'],
            'source' => ['string', 'max:255'],
            'employee_id' => ['required_if:action,reassign', 'integer'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $action = $args['action'];
        $lead = null;
        $employee = null;

        if ($action !== 'create' && ! ($lead = Lead::find($args['lead_id']))) {
            return new ToolResult(['error' => 'No lead with that id.']);
        }

        if (isset($args['employee_id']) && ! ($employee = $this->employees()->find($args['employee_id']))) {
            return new ToolResult(['error' => 'No active employee with that id.']);
        }

        // The same Admin → Manager → Employee rule the Leads screens enforce.
        $hierarchy = app(LeadHierarchyService::class);

        if ($employee && ! $hierarchy->canAssignTarget($user, $employee, allowManagerSelf: true)) {
            return new ToolResult(['error' => $hierarchy->hierarchyRejectionMessage($user)]);
        }

        if ($action === 'followup' && Carbon::createFromFormat('Y-m-d H:i', $args['followup_date'])->isPast()) {
            return new ToolResult(['error' => 'That follow-up time has already passed. Ask for a future time.']);
        }

        $warning = null;

        switch ($action) {
            case 'status':
                $title = 'Change lead status';
                $lines = [
                    'Lead' => $lead->name,
                    'From' => GetLeads::STATUSES[$lead->status] ?? $lead->status,
                    'To' => GetLeads::STATUSES[$args['status']],
                ];
                $request = ['method' => 'patch', 'url' => "/leads/{$lead->id}/status", 'body' => ['status' => $args['status']]];
                if ($args['status'] === 'won') {
                    $warning = 'Marking a lead Won also adds it to Customers.';
                }
                break;

            case 'note':
                $title = 'Add a note';
                $lines = ['Lead' => $lead->name, 'Note' => $args['note']];
                $request = ['method' => 'post', 'url' => "/leads/{$lead->id}/notes", 'body' => ['note' => $args['note']]];
                break;

            case 'followup':
                $title = 'Schedule a follow-up';
                $when = Carbon::createFromFormat('Y-m-d H:i', $args['followup_date']);
                $lines = ['Lead' => $lead->name, 'Type' => ucfirst($args['followup_type']), 'When' => $when->format('d M Y, h:i A')];
                $body = ['followup_date' => $args['followup_date'], 'followup_type' => $args['followup_type']];
                if (! empty($args['note'])) {
                    $lines['Note'] = $args['note'];
                    $body['description'] = $args['note'];
                }
                $request = ['method' => 'post', 'url' => "/leads/{$lead->id}/followups", 'body' => $body];
                break;

            case 'create':
                $title = 'Add a new lead';
                $body = array_filter(array_intersect_key($args, array_flip(['name', 'email', 'phone', 'company', 'source'])));
                $lines = [];
                foreach ($body as $key => $value) {
                    $lines[ucfirst($key)] = $value;
                }
                if ($employee) {
                    $body['assigned_to'] = $employee->id;
                    $lines['Assignee'] = $employee->name;
                }
                $request = ['method' => 'post', 'url' => '/leads', 'body' => $body];
                break;

            default:
                $title = 'Reassign lead';
                $lines = [
                    'Lead' => $lead->name,
                    'From' => $lead->assignedUser?->name ?? 'Unassigned',
                    'To' => $employee->name,
                ];
                $request = ['method' => 'post', 'url' => "/leads/{$lead->id}/reassign", 'body' => ['assigned_to' => $employee->id]];
        }

        $block = [
            'type' => 'confirm',
            'title' => $title,
            'lines' => array_map(fn (string $label, string $value) => compact('label', 'value'), array_keys($lines), array_values($lines)),
            'warning' => $warning,
            'state' => 'pending',
            'request' => $request,
        ];

        return new ToolResult([
            'saved' => false,
            'next' => 'A card with a Confirm button is on screen. Ask the admin to check it and confirm. Do not say it is done.',
        ], [$block], 1);
    }
}
