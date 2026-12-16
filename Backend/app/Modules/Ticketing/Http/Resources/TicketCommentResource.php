<?php

namespace App\Modules\Ticketing\Http\Resources;

use App\Modules\Ticketing\Models\TicketComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shape aligned to ticketing_frontend/src/types/index.ts -> Comment
 */
class TicketCommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var TicketComment $comment */
        $comment = $this->resource;

        $author = $comment->author;

        return [
            'id' => (string) $comment->id,
            'author' => [
                'id' => (string) $author->id,
                'name' => $author->name,
                'email' => $author->email,
                'role' => $author->role,
                'department' => $author->department,
                'avatar' => null,
                'studentId' => $author->student_id,
            ],
            'content' => $comment->content,
            'createdAt' => optional($comment->created_at)->toIso8601String(),
            'isInternal' => (bool) $comment->is_internal,
        ];
    }
}
