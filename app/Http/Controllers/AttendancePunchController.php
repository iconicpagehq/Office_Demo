<?php

namespace App\Http\Controllers;

use App\Services\AttendancePunchService;
use Illuminate\Http\Request;

class AttendancePunchController extends Controller
{
    public function __construct(private readonly AttendancePunchService $punchService) {}

    /**
     * Handle manual punch in.
     */
    public function punchIn(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin accounts do not require attendance punching.',
                ], 422);
            }

            return back()->with('info', 'Admin accounts do not require attendance punching.');
        }

        $notes = $request->string('notes')->trim()->value() ?: 'Manual punch-in';

        try {
            $record = $this->punchService->punchIn($user, $notes);
        } catch (\DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($record && $record->wasRecentlyCreated) {
            $message = 'Clocked in successfully at ' . \Carbon\Carbon::parse($record->check_in)->format('h:i A') . '.';

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => ['shift' => $this->shiftPayload($record)],
                ]);
            }

            return back()->with('success', $message);
        }

        $message = 'You are already clocked in today (at ' . \Carbon\Carbon::parse($record->check_in)->format('h:i A') . ').';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['shift' => $this->shiftPayload($record)],
            ]);
        }

        return back()->with('info', $message);
    }

    /**
     * Handle manual punch out.
     */
    public function punchOut(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin accounts do not require attendance punching.',
                ], 422);
            }

            return back()->with('info', 'Admin accounts do not require attendance punching.');
        }

        $notes = $request->string('notes')->trim()->value() ?: 'Manual punch-out';
        $workedTaskIds = (array) $request->input('worked_task_ids', []);
        $completedTaskIds = (array) $request->input('completed_task_ids', []);
        $workNotes = $request->string('work_notes')->trim()->value();

        $record = $this->punchService->punchOut(
            $user,
            $notes,
            $workedTaskIds,
            $completedTaskIds,
            $workNotes ?: null
        );

        if ($record && $record->check_out) {
            $formattedTime = \Carbon\Carbon::parse($record->check_out)->format('h:i A');
            $hours = floor($record->total_minutes / 60);
            $mins = $record->total_minutes % 60;
            $taskCount = count($workedTaskIds);
            $taskMsg = $taskCount > 0 ? " ({$taskCount} task" . ($taskCount > 1 ? 's' : '') . " logged)" : '';
            $message = "Clocked out successfully at {$formattedTime}. Total time: {$hours}h {$mins}m{$taskMsg}.";

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => ['shift' => $this->shiftPayload($record)],
                ]);
            }

            return back()->with('success', $message);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to clock out. You must be clocked in first today.',
            ], 422);
        }

        return back()->with('error', 'Unable to clock out. You must be clocked in first today.');
    }

    /**
     * Return today's shift state for the logged-in employee.
     */
    public function status(Request $request)
    {
        $user = $request->user();

        if (! $user || $user->isAdmin()) {
            return response()->json(['success' => true, 'data' => ['shift' => null]]);
        }

        $record = \App\Models\Attendance::where('user_id', $user->id)
            ->whereDate('date', \Carbon\Carbon::today()->toDateString())
            ->first();

        return response()->json([
            'success' => true,
            'data' => ['shift' => $record ? $this->shiftPayload($record) : null],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shiftPayload(\App\Models\Attendance $record): array
    {
        $workedMinutes = (int) $record->total_minutes;
        if ($workedMinutes === 0 && $record->check_in && ! $record->check_out) {
            $workedMinutes = max(0, \Carbon\Carbon::parse($record->check_in)->diffInMinutes(now()));
        }

        return [
            'state' => $record->check_out ? 'out' : ($record->check_in ? 'in' : 'none'),
            'status' => $record->status,
            'check_in' => $record->check_in ? \Carbon\Carbon::parse($record->check_in)->format('h:i A') : null,
            'check_out' => $record->check_out ? \Carbon\Carbon::parse($record->check_out)->format('h:i A') : null,
            'worked' => intdiv($workedMinutes, 60) . 'h ' . ($workedMinutes % 60) . 'm',
        ];
    }

    /**
     * Handle automatic logout and punch-out when user closes the browser tab.
     */
    /**
     * Tab closure lifecycle handler: keeps attendance active without auto-punching out.
     */
    public function tabCloseLogout(Request $request)
    {
        // Closing a tab or browser does not punch out the user.
        // The punch-in remains active so the user can return in the evening and punch out with task logs.
        return response()->json(['status' => 'session_kept_active']);
    }

    /**
     * Lightweight heartbeat to keep session active while tab is open or waking from sleep,
     * and cancel any pending tab closure if the page was reloaded.
     */
    public function heartbeat(Request $request)
    {
        $user = $request->user();
        $tabId = (string) $request->input('tab_id', '');

        if ($user) {
            \Illuminate\Support\Facades\Cache::put("user_last_heartbeat_{$user->id}", now()->timestamp, 60);

            if ($tabId !== '') {
                \Illuminate\Support\Facades\Cache::put("tab_reloaded_{$tabId}", true, 15);
            }
        }

        return response()->json([
            'status' => 'active',
            'user_id' => $user?->id,
            'time' => now()->toISOString(),
        ]);
    }
}
