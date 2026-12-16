<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Ticketing\Exceptions\TicketApprovalException;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketApprovalService;
use App\Modules\Ticketing\Services\TicketCreationService;
use App\Modules\Ticketing\Services\TicketInitiationService;
use App\Modules\Ticketing\Services\TicketVisibilityService;
use App\Services\InAppNotificationService;
use App\Services\SpreadsheetReader;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff-to-student forms at scale (e.g. 300 academic warnings), and approving them together.
 *
 * Long lists are sent by the client in small batches (with a progress bar) instead of one huge
 * request: no timeouts, no queue worker to run, and retrying a batch is safe because a student who
 * already has an open ticket of the form is skipped.
 */
class BulkTicketsController extends Controller
{
    private const MAX_STUDENTS = 2000;
    private const MAX_PER_BATCH = 100;

    /**
     * POST /api/admin/tickets/bulk/preview
     * Body: category + (`file` .xlsx/.csv of academic numbers, or `numbers` pasted text).
     */
    public function preview(Request $request, TicketInitiationService $initiation, SpreadsheetReader $reader)
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:255'],
            'file' => ['required_without:numbers', 'nullable', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
            'numbers' => ['required_without:file', 'nullable', 'string', 'max:100000'],
        ]);

        if ($denied = $this->denyUnlessStaffForm($request->user(), $data['category'], $initiation)) {
            return $denied;
        }

        try {
            $numbers = $request->hasFile('file')
                ? $this->numbersFromFile($request, $reader)
                : preg_split('/[\s,;]+/u', trim((string) $data['numbers']), -1, PREG_SPLIT_NO_EMPTY);
        } catch (\RuntimeException) {
            $message = 'The file could not be read. Upload an Excel (.xlsx) or CSV file.';

            return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
        }

        $unique = array_values(array_unique(array_map('trim', $numbers)));
        if (count($unique) > self::MAX_STUDENTS) {
            $message = 'A single upload can include up to ' . self::MAX_STUDENTS . ' students.';

            return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
        }

        $students = User::query()
            ->where('role', 'student')
            ->whereIn('student_id', $unique)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'suspended'))
            ->with('studentProfile')
            ->get()
            ->keyBy(fn (User $s) => (string) $s->student_id);

        $open = $this->openTicketsByStudent($data['category'], $students->pluck('id')->all());

        $eligible = [];
        $alreadyOpen = [];
        foreach ($students as $student) {
            $row = [
                'id' => (string) $student->id,
                'name' => $student->name,
                'studentId' => $student->student_id,
                'program' => $student->studentProfile?->program,
            ];
            if (isset($open[$student->id])) {
                $alreadyOpen[] = $row + ['ticketNumber' => $open[$student->id]];
            } else {
                $eligible[] = $row;
            }
        }

        return response()->json([
            'students' => $eligible,
            'alreadyOpen' => $alreadyOpen,
            'notFound' => array_values(array_filter($unique, fn ($n) => !$students->has($n))),
            'duplicates' => count($numbers) - count($unique),
        ]);
    }

    /**
     * POST /api/admin/tickets/bulk — one batch. Body: category, description, priority, title?,
     * studentIds[], batchId? (returned by the first call), final (true on the last batch).
     */
    public function store(Request $request, TicketInitiationService $initiation, TicketCreationService $creation, InAppNotificationService $notifications)
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'priority' => ['required', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            // Empty is allowed on the last call: stopping early still sends the summary.
            'studentIds' => ['present', 'array', 'max:' . self::MAX_PER_BATCH],
            'studentIds.*' => ['integer'],
            'batchId' => ['sometimes', 'nullable', 'uuid'],
            'final' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();
        if ($denied = $this->denyUnlessStaffForm($actor, $data['category'], $initiation)) {
            return $denied;
        }

        $category = $initiation->findCategory($data['category']);
        $batchId = $data['batchId'] ?? (string) Str::uuid();
        $open = $this->openTicketsByStudent($data['category'], $data['studentIds']);
        $students = User::query()->whereIn('id', $data['studentIds'])->get()->keyBy('id');

        $created = 0;
        $skipped = [];
        foreach ($data['studentIds'] as $id) {
            $student = $students[$id] ?? null;
            if (!$student || !$student->isStudent() || $student->isSuspended()) {
                $skipped[] = ['id' => (string) $id, 'code' => 'invalid_student'];
                continue;
            }
            if (isset($open[$id])) {
                $skipped[] = ['id' => (string) $id, 'code' => 'already_open', 'ticketNumber' => $open[$id]];
                continue;
            }

            $creation->create($actor, $category, $student, [
                'title' => $data['title'] ?? null,
                'description' => $data['description'],
                'category' => $data['category'],
                'priority' => $data['priority'],
            ], $batchId);
            $created++;
        }

        // One summary for the people who must act, instead of hundreds of notifications.
        if (!empty($data['final'])) {
            $sample = Ticket::query()->where('batch_id', $batchId)->first();
            if ($sample) {
                $notifications->notifyBatchCreated($sample, $actor, Ticket::query()->where('batch_id', $batchId)->count());
            }
        }

        return response()->json(['batchId' => $batchId, 'created' => $created, 'skipped' => $skipped], 201);
    }

    /**
     * POST /api/tickets/bulk-approve — approve the current step of several tickets (one batch).
     * Every ticket gets the same checks as approving it individually; anything not allowed is
     * reported and left untouched. Body: ticketIds[], comment?, final? (not needed by the server).
     */
    public function approve(Request $request, TicketApprovalService $approvals, TicketVisibilityService $visibility, InAppNotificationService $notifications)
    {
        $data = $request->validate([
            'ticketIds' => ['required', 'array', 'min:1', 'max:' . self::MAX_PER_BATCH],
            'ticketIds.*' => ['integer'],
            'comment' => ['nullable', 'string', 'max:5000'],
        ]);

        $user = $request->user();
        if ($user->isStudent()) {
            return response()->json(['message' => 'You are not allowed to approve tickets.'], 403);
        }

        $approved = [];
        $skipped = [];
        $tickets = Ticket::query()->whereIn('id', $data['ticketIds'])->with('approvalSteps')->get()->keyBy('id');

        foreach ($data['ticketIds'] as $id) {
            $ticket = $tickets[$id] ?? null;
            if (!$ticket || !$visibility->canView($user, $ticket)) {
                $skipped[] = ['id' => (string) $id, 'code' => 'not_found'];
                continue;
            }

            $step = in_array((string) $ticket->status, ['approved', 'closed', 'cancelled', 'rejected'], true)
                ? null
                : $ticket->approvalSteps->sortBy('step_order')->firstWhere('status', 'pending');
            if (!$step) {
                $skipped[] = ['id' => (string) $id, 'ticketNumber' => $ticket->ticket_number, 'code' => 'not_pending'];
                continue;
            }

            try {
                $result = $approvals->approveStep($step, $user, $data['comment'] ?? null);
                $approved[] = $result['ticket'];
            } catch (TicketApprovalException $e) {
                $skipped[] = ['id' => (string) $id, 'ticketNumber' => $ticket->ticket_number, 'code' => 'not_allowed', 'message' => $e->getMessage()];
            }
        }

        if ($approved !== []) {
            $notifications->notifyBatchApproved($approved, $user);
        }

        return response()->json(['approved' => count($approved), 'skipped' => $skipped]);
    }

    private function denyUnlessStaffForm(User $actor, string $categoryKey, TicketInitiationService $initiation)
    {
        $category = $initiation->findCategory($categoryKey);

        if ($actor->isStudent()) {
            return response()->json(['message' => 'You are not allowed to open tickets.'], 403);
        }
        if ($reason = $initiation->denialReason($actor, $category)) {
            return response()->json(['message' => $reason], 403);
        }
        if (!$initiation->isStaffForm($category)) {
            $message = 'Bulk upload is available for administrative forms only.';

            return response()->json(['message' => $message, 'errors' => ['category' => [$message]]], 422);
        }

        return null;
    }

    /** @return array<int,string> student id => ticket number of their open ticket of this form */
    private function openTicketsByStudent(string $category, array $studentIds): array
    {
        return Ticket::query()
            ->where('category', $category)
            ->whereIn('student_user_id', $studentIds)
            ->whereNotIn('status', ['approved', 'closed', 'cancelled', 'rejected'])
            ->pluck('ticket_number', 'student_user_id')
            ->all();
    }

    /** A column named st_id / academic number if there is one, otherwise the first column. @return array<int,string> */
    private function numbersFromFile(Request $request, SpreadsheetReader $reader): array
    {
        $file = $request->file('file');
        $rows = array_values($reader->readRaw($file->getRealPath(), $file->getClientOriginalExtension()));
        if ($rows === []) {
            return [];
        }

        $column = 0;
        $hasHeader = false;
        foreach ($rows[0] as $i => $cell) {
            $name = mb_strtolower(trim((string) $cell));
            if (in_array($name, ['st_id', 'student_id', 'academic_number', 'academic number', 'الرقم الأكاديمي', 'الرقم الجامعي'], true)) {
                $column = $i;
                $hasHeader = true;
                break;
            }
        }

        $numbers = [];
        foreach (array_slice($rows, $hasHeader ? 1 : 0) as $row) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value !== '') {
                $numbers[] = $value;
            }
        }

        return $numbers;
    }
}
