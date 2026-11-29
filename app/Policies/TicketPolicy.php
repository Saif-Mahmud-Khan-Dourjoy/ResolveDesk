<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

class TicketPolicy
{
    public function view(User $user, Ticket $ticket): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $this->isCreator($user, $ticket) || $this->isAssignedAgent($user, $ticket);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Ticket $ticket): bool
    {
        if ($ticket->isClosed()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $this->isCreator($user, $ticket)
            && $ticket->status === Ticket::STATUS_OPEN
            && $ticket->assigned_to === null;
    }

    public function assign(User $user, Ticket $ticket): bool
    {
        return $user->isAdmin() && in_array($ticket->status, Ticket::ACTIVE_STATUSES, true);
    }

    public function start(User $user, Ticket $ticket): bool
    {
        return ($user->isAdmin() || $this->isAssignedAgent($user, $ticket))
            && $ticket->canPerform('start');
    }

    public function resolve(User $user, Ticket $ticket): bool
    {
        return ($user->isAdmin() || $this->isAssignedAgent($user, $ticket))
            && $ticket->canPerform('resolve');
    }

    public function close(User $user, Ticket $ticket): bool
    {
        return ($user->isAdmin() || $this->isCreator($user, $ticket))
            && $ticket->canPerform('close');
    }

    public function reopen(User $user, Ticket $ticket): bool
    {
        return ($user->isAdmin() || $this->isCreator($user, $ticket))
            && $ticket->canPerform('reopen');
    }

    public function comment(User $user, Ticket $ticket): bool
    {
        return $this->view($user, $ticket) && ! $ticket->isClosed();
    }

    private function isCreator(User $user, Ticket $ticket): bool
    {
        return $ticket->created_by === $user->id;
    }

    private function isAssignedAgent(User $user, Ticket $ticket): bool
    {
        return $ticket->assigned_to !== null && $ticket->assigned_to === $user->id;
    }
}
