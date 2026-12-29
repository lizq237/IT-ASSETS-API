<?php

namespace App\Events;

use App\Models\Ticket;
use Illuminate\Foundation\Events\Dispatchable;

class TicketStatusUpdated
{
    use Dispatchable;

    public function __construct(
        public readonly Ticket $ticket,
        public readonly string $previousStatus,
        public readonly string $newStatus,
    ) {}
}
