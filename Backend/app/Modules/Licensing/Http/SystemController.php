<?php

namespace App\Modules\Licensing\Http;

use App\Http\Controllers\Controller;
use App\Modules\Licensing\LicenseService;
use App\Modules\Licensing\Services\RemoteStatus;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemController extends Controller
{
    public function __construct(
        private readonly LicenseService $license,
        private readonly RemoteStatus $remote,
    ) {
    }

    /**
     * Vendor lock/unlock intake (push channel). Public, but only a message
     * signed with the vendor's private key is accepted. Disable, never destroy.
     */
    public function command(Request $request): JsonResponse
    {
        $token = $this->license->token();
        $licenseId = $token?->licenseId() ?? '';

        $result = $this->remote->applyCommand($request->all(), $licenseId);
        $this->license->flush();

        return response()->json(
            ['message' => $result['message']],
            $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * License state for the frontends. Returns the raw signed license token
     * and, if locked, the raw signed lock document — so the client verifies
     * both signatures itself and a tampered backend cannot fake "valid".
     */
    public function license(): JsonResponse
    {
        $status = $this->license->status();
        $token = $status->token;

        // Return lockDoc as a decoded object (not a JSON string) so the
        // frontend can verify its signature directly.
        $lockDoc = $token ? $this->remote->rawLockDoc($token->licenseId()) : null;

        return response()->json([
            'data' => $status->toArray() + [
                'token' => $token?->raw,
                'lockDoc' => $lockDoc !== null ? json_decode($lockDoc, true) : null,
            ],
        ]);
    }

    /**
     * Read-only export of the client's own ticket data, reachable even while
     * locked. Keeps deactivation lawful: the client can always retrieve their
     * records. Admin only.
     */
    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->isAdmin($request), 403);

        $filename = 'tickets-export-' . now()->format('Ymd-His') . '.json';

        return response()->streamJson([
            'exported_at' => now()->toIso8601String(),
            'tickets' => Ticket::query()
                ->with(['student:id,name,email'])
                ->orderBy('id')
                ->get()
                ->map(fn (Ticket $t) => [
                    'id' => $t->id,
                    'ticket_number' => $t->ticket_number,
                    'title' => $t->title,
                    'description' => $t->description,
                    'status' => $t->status,
                    'priority' => $t->priority,
                    'category' => $t->category, // string column
                    'student' => $t->student?->only(['id', 'name', 'email']),
                    'created_at' => optional($t->created_at)->toIso8601String(),
                ]),
        ], 200, [
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }
        if (method_exists($user, 'hasRoleNamed') && $user->hasRoleNamed('admin')) {
            return true;
        }

        return ($user->role ?? null) === 'admin';
    }
}
