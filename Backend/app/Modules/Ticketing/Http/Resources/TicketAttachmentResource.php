<?php

namespace App\Modules\Ticketing\Http\Resources;

use App\Modules\Ticketing\Models\TicketAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shape aligned to ticketing_frontend/src/types/index.ts -> Attachment
 */
class TicketAttachmentResource extends JsonResource
{
    public function __construct($resource)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var TicketAttachment $attachment */
        $attachment = $this->resource;

return [
    'id' => (string) $attachment->id,
    'name' => $attachment->original_name,
    'size' => $attachment->size !== null ? (string) $attachment->size : null,
    'type' => $attachment->mime_type,
    'uploadedAt' => optional($attachment->created_at)->toIso8601String(),
    'url' => $attachment->url,
];
    }
}
