<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketAttachment;
use Illuminate\Http\UploadedFile;

/** Stores uploaded files for a ticket (on the configured attachments disk, S3 by default). */
class TicketAttachmentStorage
{
    /** Validation rules shared by ticket creation and adding files later. */
    public const FILE_RULES = ['file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'];
    public const MAX_FILES = 10;

    /**
     * @param array<int,UploadedFile> $files
     * @return array<int,TicketAttachment>
     */
    public function storeMany(Ticket $ticket, array $files, ?User $uploader): array
    {
        $disk = (string) config('filesystems.attachments_disk', 's3');
        $stored = [];

        foreach ($files as $file) {
            $path = $file->store('tickets/' . $ticket->id, ['disk' => $disk]);
            if ($path === false) {
                continue;
            }

            $stored[] = TicketAttachment::query()->create([
                'ticket_id' => $ticket->id,
                'uploaded_by' => $uploader?->id,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'storage_disk' => $disk,
                'storage_path' => $path,
            ]);
        }

        return $stored;
    }
}
