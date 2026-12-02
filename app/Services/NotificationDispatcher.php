<?php

namespace App\Services;

use App\Models\Department;
use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;
use App\Models\LeadFollowup;
use App\Models\LeaveRequest;
use App\Models\Task;
use App\Models\User;
use App\Models\WaCampaign;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaSession;
use App\Notifications\EmployeeKycNotification;
use App\Notifications\LeaveApprovedNotification;
use App\Notifications\LeaveRequestNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskCompletedNotification;
use App\Notifications\WaHubNotification;
use App\Rbac\Rbac;
use Illuminate\Support\Str;

/**
 * Decides who gets notified when something happens, and sends it.
 *
 * Keeping the recipient resolution here (rather than inline in the
 * controllers) means the same rule applies no matter which screen the event
 * was triggered from: a leave can be applied for by the employee themselves
 * or recorded on their behalf by an admin, and both must reach the same
 * approvers.
 */
class NotificationDispatcher
{
    /**
     * A task was assigned to somebody.
     */
    public function taskAssigned(Task $task, ?User $assigner = null): void
    {
        $assignee = $task->assignee;

        if (! $assignee || ($assigner && $assignee->id === $assigner->id)) {
            return;
        }

        $assignee->notify(new TaskAssignedNotification($task, $assigner?->name));
    }

    /**
     * The person a task was assigned to completed it.
     *
     * Reaches:
     *  - the assignee's direct manager (users.manager_id),
     *  - the assignee's department manager (departments.manager_id),
     *  - the assigner/creator who created the task, if different.
     */
    public function taskCompleted(Task $task, ?User $completedBy = null): void
    {
        $task->loadMissing(['assignee', 'creator']);
        $assignee = $task->assignee;

        $recipients = [];

        // 1. The manager/user who created or assigned the task
        if ($task->creator && (! $completedBy || $task->creator->id !== $completedBy->id)) {
            $recipients[$task->creator->id] = $task->creator;
        }

        // 2. The direct manager of the assignee
        if ($assignee?->manager_id && (! $completedBy || $assignee->manager_id !== $completedBy->id)) {
            $directManager = User::find($assignee->manager_id);
            if ($directManager && $directManager->is_active) {
                $recipients[$directManager->id] = $directManager;
            }
        }

        // 3. The manager of the assignee's department
        if ($assignee?->department) {
            $dept = Department::where('name', $assignee->department)->first();
            if ($dept?->manager_id && (! $completedBy || $dept->manager_id !== $completedBy->id)) {
                $deptManager = User::find($dept->manager_id);
                if ($deptManager && $deptManager->is_active) {
                    $recipients[$deptManager->id] = $deptManager;
                }
            }
        }

        foreach ($recipients as $recipient) {
            $recipient->notify(new TaskCompletedNotification($task, $completedBy?->name));
        }
    }

    /**
     * A leave request was submitted and needs approval.
     *
     * Reaches:
     *  - the applicant's own manager (direct report, or the manager of the
     *    applicant's department),
     *  - every HR user, because HR approves for the whole company.
     */
    public function leaveRequested(LeaveRequest $leave): void
    {
        $applicant = $leave->user;

        if (! $applicant) {
            return;
        }

        $recipients = $this->approversFor($applicant);

        foreach ($recipients as $recipient) {
            $recipient->notify(new LeaveRequestNotification($leave, $applicant->name));
        }
    }

    /**
     * A leave request was approved.
     */
    public function leaveApproved(LeaveRequest $leave, ?User $approver = null): void
    {
        $applicant = $leave->user;

        if (! $applicant || ($approver && $applicant->id === $approver->id)) {
            return;
        }

        $applicant->notify(new LeaveApprovedNotification($leave, $approver?->name));
    }

    /**
     * An employee put their KYC in front of HR.
     */
    public function kycSubmitted(EmployeeKyc $kyc, bool $resubmitted = false): void
    {
        $name = $kyc->user?->name ?? 'An employee';

        $message = $resubmitted
            ? "{$name} resubmitted their KYC corrections and is waiting for review."
            : "{$name} submitted their KYC for verification.";

        foreach ($this->kycReviewers() as $reviewer) {
            if ($reviewer->id === $kyc->user_id) {
                continue;
            }

            $reviewer->notify(new EmployeeKycNotification(
                $kyc,
                $resubmitted ? 'kyc_resubmitted' : 'kyc_submitted',
                $message,
                url('/admin/kyc/'.$kyc->id),
            ));
        }
    }

    /**
     * HR moved the record along, so the employee hears about it.
     *
     * `$type` carries the HR action (review started, correction requested,
     * verified, rejected) and `$message` is written for the employee.
     */
    public function kycStatusChanged(EmployeeKyc $kyc, string $type, string $message): void
    {
        $employee = $kyc->user;

        if (! $employee) {
            return;
        }

        $employee->notify(new EmployeeKycNotification($kyc, $type, $message, url('/my-kyc')));
    }

    /**
     * A single document came back. The employee sees which slot needs work, so
     * only that upload has to be replaced.
     */
    public function kycDocumentReturned(EmployeeKyc $kyc, EmployeeKycDocument $document, string $remarks): void
    {
        $message = "{$document->label} needs attention: {$remarks}";

        $this->kycStatusChanged($kyc, 'kyc_document_returned', $message);
    }

    /**
     * The people who work the WhatsApp hub.
     *
     * 'manage' rather than 'view' on purpose: an inbound ping goes to whoever is
     * responsible for the number being answered at all, and with view here every
     * salesperson in the office would be told about every stranger's message.
     *
     * @return list<User>
     */
    protected function waManagers(): array
    {
        $users = User::permission('whatsapp.manage')->get()
            ->concat(User::role(Rbac::ADMIN_ROLE)->get());

        $byId = [];

        foreach ($users as $user) {
            if ($user->is_active) {
                $byId[$user->id] = $user;
            }
        }

        return array_values($byId);
    }

    /**
     * A customer wrote in.
     *
     * One ping per "somebody is waiting" transition, not per message: the thread
     * is read once and the bell should fire once, the same way every shared inbox
     * behaves. A reply while the counter is already at three is not news.
     */
    public function waMessageReceived(WaConversation $conversation, WaMessage $message, bool $unknown): void
    {
        $recipients = [];
        $assignee = $conversation->assignee_id ? User::find($conversation->assignee_id) : null;

        if ($assignee !== null && $assignee->is_active) {
            $recipients[$assignee->id] = $assignee;
        } elseif ($unknown) {
            foreach ($this->waManagers() as $manager) {
                $recipients[$manager->id] = $manager;
            }
        }

        if ($recipients === []) {
            return;
        }

        $who = $conversation->displayName();
        $excerpt = Str::limit(trim((string) $message->body), 70, '');

        foreach ($recipients as $recipient) {
            $recipient->notify(new WaHubNotification(
                $unknown ? WaHubNotification::UNKNOWN_CONTACT : WaHubNotification::MESSAGE_RECEIVED,
                $unknown
                    ? "New WhatsApp number {$who} ({$conversation->phone}) is waiting — no lead matches it yet."
                    : "{$who} replied on WhatsApp".($excerpt === '' ? '.' : ": {$excerpt}"),
                url('/whatsapp/inbox?c='.$conversation->id),
                [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'lead_id' => $conversation->lead_id,
                ],
            ));
        }
    }

    /**
     * A chat changed hands. The new owner is told, and only the new owner.
     */
    public function waChatAssigned(WaConversation $conversation, ?User $from, User $to, bool $reassign = false): void
    {
        if (! $to->is_active || ($from !== null && $from->id === $to->id)) {
            return;
        }

        $who = $conversation->displayName();

        $to->notify(new WaHubNotification(
            $reassign ? WaHubNotification::CHAT_REASSIGNED : WaHubNotification::CHAT_ASSIGNED,
            $reassign
                ? "The WhatsApp chat with {$who} was reassigned to you".($from ? " (from {$from->name})" : '').'.'
                : "You are now handling the WhatsApp chat with {$who}.",
            url('/whatsapp/inbox?c='.$conversation->id),
            [
                'conversation_id' => $conversation->id,
                'lead_id' => $conversation->lead_id,
            ],
        ));
    }

    /**
     * A WhatsApp follow-up reached its time.
     */
    public function waFollowupDue(LeadFollowup $followup, WaConversation $conversation): void
    {
        $user = $followup->user;

        if ($user === null || ! $user->is_active) {
            return;
        }

        $user->notify(new WaHubNotification(
            WaHubNotification::FOLLOWUP_DUE,
            'Follow-up due on WhatsApp with '.$conversation->displayName().
                (trim((string) $followup->description) !== '' ? ': '.Str::limit($followup->description, 70) : '.'),
            url('/whatsapp/inbox?c='.$conversation->id),
            [
                'conversation_id' => $conversation->id,
                'followup_id' => $followup->id,
                'lead_id' => $followup->lead_id,
            ],
        ));
    }

    /**
     * A message the office tried to send was refused.
     *
     * Goes to the person who pressed send. Nobody else can act on it, and a
     * failure that only appears in the thread would be found by accident.
     */
    public function waSendFailed(WaMessage $message): void
    {
        if ($message->sent_by === null) {
            return;
        }

        $user = User::find($message->sent_by);

        if ($user === null || ! $user->is_active) {
            return;
        }

        $user->notify(new WaHubNotification(
            WaHubNotification::SEND_FAILED,
            'WhatsApp message to '.$message->phone.' could not be sent: '.
                Str::limit(trim((string) $message->error) !== '' ? $message->error : 'rejected by WhatsApp.', 120),
            $message->conversation_id
                ? url('/whatsapp/inbox?c='.$message->conversation_id)
                : url('/whatsapp/inbox'),
            [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'lead_id' => $message->lead_id,
            ],
        ));
    }

    /**
     * The paired number went away.
     */
    public function waDisconnected(WaSession $session): void
    {
        foreach ($this->waManagers() as $manager) {
            $manager->notify(new WaHubNotification(
                WaHubNotification::DISCONNECTED,
                'WhatsApp is no longer connected'.($session->phone ? " ({$session->phone})" : '').
                    '. Incoming messages are not being received until the number is paired again.',
                url('/whatsapp/settings'),
                ['session_id' => $session->id],
            ));
        }
    }

    /**
     * A campaign finished, or stopped before it could.
     */
    public function waCampaignFinished(WaCampaign $campaign, bool $failed = false): void
    {
        $recipients = [];

        if ($campaign->created_by !== null) {
            $creator = User::find($campaign->created_by);

            if ($creator !== null && $creator->is_active) {
                $recipients[$creator->id] = $creator;
            }
        }

        if ($failed) {
            foreach ($this->waManagers() as $manager) {
                $recipients[$manager->id] = $manager;
            }
        }

        if ($recipients === []) {
            return;
        }

        foreach ($recipients as $recipient) {
            $recipient->notify(new WaHubNotification(
                $failed ? WaHubNotification::CAMPAIGN_FAILED : WaHubNotification::CAMPAIGN_COMPLETED,
                $failed
                    ? "WhatsApp campaign \"{$campaign->name}\" stopped: ".Str::limit((string) $campaign->notes, 100, '')
                    : "WhatsApp campaign \"{$campaign->name}\" finished — {$campaign->sent_count} sent, {$campaign->failed_count} failed, {$campaign->skipped_count} skipped.",
                url('/whatsapp/campaigns/'.$campaign->id),
                ['campaign_id' => $campaign->id],
            ));
        }
    }

    /**
     * The people who work the KYC queue: HR and admin.
     *
     * Admin holds every permission through Gate::before but is seeded without
     * explicit grants, so the role has to be added by name.
     *
     * @return list<User>
     */
    protected function kycReviewers(): array
    {
        $reviewers = User::permission('kyc.verify')->get()
            ->concat(User::role(Rbac::ADMIN_ROLE)->get());

        $byId = [];

        foreach ($reviewers as $user) {
            if ($user->is_active) {
                $byId[$user->id] = $user;
            }
        }

        return array_values($byId);
    }

    /**
     * Everyone who should be told about a leave request from this applicant.
     *
     * @return list<User>
     */
    protected function approversFor(User $applicant): array    {
        // A manager's leave is approved by HR only, so HR is the only party
        // that is told about it. Notifying a peer manager would only set up
        // an approval they are not allowed to give.
        if ($applicant->isManager()) {
            return $this->hrUsers();
        }

        $recipients = [];

        // The applicant's own manager.
        if ($applicant->manager_id) {
            $direct = User::find($applicant->manager_id);

            if ($direct) {
                $recipients[$direct->id] = $direct;
            }
        }

        // The manager of the applicant's department. Not everyone has their
        // manager_id populated, so the department is the reliable link.
        if ($applicant->department) {
            $department = Department::where('name', $applicant->department)->first();

            if ($department?->manager_id && $department->manager_id !== $applicant->id) {
                $deptManager = User::find($department->manager_id);

                if ($deptManager) {
                    $recipients[$deptManager->id] = $deptManager;
                }
            }
        }

        // HR approves on behalf of the whole company.
        foreach ($this->hrUsers() as $hr) {
            if ($hr->id !== $applicant->id) {
                $recipients[$hr->id] = $hr;
            }
        }

        return array_values($recipients);
    }

    /**
     * Every user who counts as HR.
     *
     * @return list<User>
     */
    protected function hrUsers(): array
    {
        $users = User::role('hr')->get();

        // The hr role is not the only way to be HR: the HR department and an
        // HR designation count too, the same way User::isHr() treats them.
        $extra = User::where('department', 'hr')
            ->orWhere('designation', 'like', '%hr%')
            ->get();

        $byId = [];

        foreach ($users->concat($extra) as $user) {
            if ($user->is_active) {
                $byId[$user->id] = $user;
            }
        }

        return array_values($byId);
    }
}
