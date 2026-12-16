<?php

namespace App\Modules\Ticketing\Exceptions;

use RuntimeException;

class TicketApprovalException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 422,
    ) {
        parent::__construct($message);
    }
}
