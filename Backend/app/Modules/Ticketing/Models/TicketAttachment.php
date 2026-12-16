<?php

namespace App\Modules\Ticketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class TicketAttachment extends Model
{
    protected $fillable = [
        'ticket_id',
        'uploaded_by',
        'original_name',
        'mime_type',
        'size',
        'storage_disk',
        'storage_path',
    ];

    protected $appends = ['url'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'uploaded_by');
    }

    /**
     * Link for downloading this attachment.
     *
     * SECURITY: for S3 this is a short-lived signed URL, so a leaked link stops working after a
     * few minutes and the bucket doesn't need to be public. The link is only ever included in
     * ticket responses, which are already permission-checked. Disks that can't sign URLs
     * (e.g. local "public") fall back to their normal URL.
     */
    public function getUrlAttribute(): ?string
    {
        if (!$this->storage_path) {
            return null;
        }

        $disk = Storage::disk($this->storage_disk ?? 's3');

        try {
            return $disk->temporaryUrl($this->storage_path, now()->addMinutes(15));
        } catch (\Throwable) {
            return $disk->url($this->storage_path);
        }
    }
}
