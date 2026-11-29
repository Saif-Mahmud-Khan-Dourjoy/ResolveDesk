<?php

namespace App\Services;

use App\Jobs\SendTicketEmail;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use App\Models\User;
use App\Notifications\TicketNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class TicketService
{
    public const DASHBOARD_CACHE_KEY = 'dashboard:admin:stats';

    public function createTicket(array $data, User $creator): Ticket
    {
        $ticket = DB::transaction(function () use ($data, $creator) {
            $createdAt = now();

            $ticket = new Ticket;
            $ticket->fill($data);
            $ticket->created_by = $creator->id;
            $ticket->assigned_to = null;
            $ticket->status = Ticket::STATUS_OPEN;
            $ticket->created_at = $createdAt;
            $ticket->due_at = Ticket::calculateDueAt($createdAt, $ticket->priority);
            $ticket->save();

            $ticket->ticket_number = Ticket::makeTicketNumber($ticket->id);
            $ticket->save();

            $this->recordActivity($ticket, $creator, 'created', null, 'Open');

            $admins = User::where('role', User::ROLE_ADMIN)->where('is_active', true)->get();
            foreach ($admins as $admin) {
                $this->notifyUser($admin, $ticket, $creator, 'created',
                    'New ticket created',
                    "{$creator->name} created ticket {$ticket->ticket_number} \"{$ticket->subject}\".",
                    true);
            }

            return $ticket;
        });

        $this->clearDashboardCache();

        return $ticket;
    }

    public function updateTicket(Ticket $ticket, array $data, User $editor): bool
    {
        $ticket->fill($data);

        if (! $ticket->isDirty()) {
            return false;
        }

        $oldPriority = $ticket->getOriginal('priority');
        $oldDueAt = $ticket->due_at;
        $priorityChanged = $ticket->isDirty('priority');

        $changedFields = [];
        if ($ticket->isDirty('subject')) {
            $changedFields[] = 'Subject';
        }
        if ($ticket->isDirty('description')) {
            $changedFields[] = 'Description';
        }
        if ($ticket->isDirty('category_id')) {
            $changedFields[] = 'Category';
        }

        DB::transaction(function () use ($ticket, $editor, $changedFields, $priorityChanged, $oldPriority, $oldDueAt) {
            if ($priorityChanged) {
                $ticket->due_at = Ticket::calculateDueAt($ticket->created_at, $ticket->priority);
            }

            $ticket->save();

            if (count($changedFields) > 0) {
                $this->recordActivity($ticket, $editor, 'updated', null, 'Changed: '.implode(', ', $changedFields));
            }

            if ($priorityChanged) {
                $this->recordActivity($ticket, $editor, 'priority_changed', Ticket::PRIORITIES[$oldPriority], $ticket->priorityLabel());
                $this->recordActivity($ticket, $editor, 'due_date_changed', $this->formatDate($oldDueAt), $this->formatDate($ticket->due_at));
            }
        });

        $this->clearDashboardCache();

        return true;
    }

    public function assignAgent(Ticket $ticket, User $agent, User $admin): bool
    {
        $wasChanged = DB::transaction(function () use ($ticket, $agent, $admin) {
            $lockedTicket = $this->lockTicket($ticket);

            return $this->performAssignment($lockedTicket, $agent, $admin);
        });

        if ($wasChanged) {
            $this->clearDashboardCache();
        }

        return $wasChanged;
    }

    public function autoAssign(Ticket $ticket, User $admin): ?User
    {
        $chosenAgent = DB::transaction(function () use ($ticket, $admin) {
            $lockedTicket = $this->lockTicket($ticket);

            if ($lockedTicket->status !== Ticket::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'ticket' => 'Auto assign is only available for Open tickets. Use Reassign instead.',
                ]);
            }

            $agent = $this->findLeastBusyAgent();

            if ($agent === null) {
                return null;
            }

            $this->performAssignment($lockedTicket, $agent, $admin);

            return $agent;
        });

        if ($chosenAgent !== null) {
            $this->clearDashboardCache();
        }

        return $chosenAgent;
    }

    public function findLeastBusyAgent(): ?User
    {
        return User::where('role', User::ROLE_AGENT)
            ->where('is_active', true)
            ->withCount(['assignedTickets as workload_count' => function ($query) {
                $query->whereIn('status', Ticket::WORKLOAD_STATUSES);
            }])
            ->orderBy('workload_count')
            ->orderBy('id')
            ->first();
    }

    private function performAssignment(Ticket $ticket, User $agent, User $admin): bool
    {
        if (! in_array($ticket->status, Ticket::ACTIVE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'ticket' => 'Only Open, Assigned or In Progress tickets can be assigned.',
            ]);
        }

        $agent = User::find($agent->id);
        if ($agent === null || ! $agent->isAgent() || ! $agent->is_active) {
            throw ValidationException::withMessages([
                'agent_id' => 'Please select an active support agent.',
            ]);
        }

        if ($ticket->assigned_to === $agent->id) {
            return false;
        }

        $previousAgent = $ticket->assignedAgent;
        $previousStatusLabel = $ticket->statusLabel();

        $ticket->assigned_to = $agent->id;
        if ($ticket->status === Ticket::STATUS_OPEN) {
            $ticket->status = Ticket::STATUS_ASSIGNED;
        }
        $ticket->save();
        $ticket->setRelation('assignedAgent', $agent);

        if ($previousAgent === null) {
            $this->recordActivity($ticket, $admin, 'assigned', null, $agent->name);
            $this->recordActivity($ticket, $admin, 'status_changed', $previousStatusLabel, $ticket->statusLabel());

            $this->notifyUser($agent, $ticket, $admin, 'assigned',
                'New ticket assigned',
                "Ticket {$ticket->ticket_number} \"{$ticket->subject}\" has been assigned to you.",
                true);
        } else {
            $this->recordActivity($ticket, $admin, 'reassigned', $previousAgent->name, $agent->name);

            $this->notifyUser($agent, $ticket, $admin, 'reassigned',
                'Ticket reassigned to you',
                "Ticket {$ticket->ticket_number} \"{$ticket->subject}\" has been reassigned to you.",
                true);
        }

        return true;
    }

    public function startWork(Ticket $ticket, User $user): void
    {
        DB::transaction(function () use ($ticket, $user) {
            $lockedTicket = $this->lockTicket($ticket);
            $this->ensureActionAllowed($lockedTicket, 'start');

            $lockedTicket->status = Ticket::STATUS_IN_PROGRESS;
            $lockedTicket->save();

            $this->recordActivity($lockedTicket, $user, 'status_changed', 'Assigned', 'In Progress');
        });

        $this->clearDashboardCache();
    }

    public function resolve(Ticket $ticket, string $resolutionNote, User $user): void
    {
        if (trim($resolutionNote) === '') {
            throw ValidationException::withMessages([
                'resolution_note' => 'A resolution note is required to resolve a ticket.',
            ]);
        }

        DB::transaction(function () use ($ticket, $resolutionNote, $user) {
            $lockedTicket = $this->lockTicket($ticket);
            $this->ensureActionAllowed($lockedTicket, 'resolve');

            $lockedTicket->status = Ticket::STATUS_RESOLVED;
            $lockedTicket->resolved_at = now();
            $lockedTicket->resolution_note = $resolutionNote;
            $lockedTicket->save();

            $this->recordActivity($lockedTicket, $user, 'resolved', 'In Progress', 'Resolved');

            $this->notifyUser($lockedTicket->creator, $lockedTicket, $user, 'resolved',
                'Ticket resolved',
                "Ticket {$lockedTicket->ticket_number} has been resolved. Please review the resolution note.",
                true);
        });

        $this->clearDashboardCache();
    }

    public function reopen(Ticket $ticket, User $user): void
    {
        DB::transaction(function () use ($ticket, $user) {
            $lockedTicket = $this->lockTicket($ticket);
            $this->ensureActionAllowed($lockedTicket, 'reopen');

            $agent = $lockedTicket->assignedAgent;
            if ($agent === null || ! $agent->is_active) {
                throw ValidationException::withMessages([
                    'ticket' => 'This ticket cannot be reopened because its assigned agent is not active. Please contact an administrator.',
                ]);
            }

            $previousNote = $lockedTicket->resolution_note;

            $lockedTicket->status = Ticket::STATUS_IN_PROGRESS;
            $lockedTicket->resolved_at = null;
            $lockedTicket->resolution_note = null;
            $lockedTicket->save();

            $this->recordActivity($lockedTicket, $user, 'reopened', 'Previous resolution: '.$previousNote, 'In Progress');

            $this->notifyUser($agent, $lockedTicket, $user, 'reopened',
                'Ticket reopened',
                "Ticket {$lockedTicket->ticket_number} was reopened and needs more work.",
                true);
        });

        $this->clearDashboardCache();
    }

    public function close(Ticket $ticket, User $user): void
    {
        DB::transaction(function () use ($ticket, $user) {
            $lockedTicket = $this->lockTicket($ticket);
            $this->ensureActionAllowed($lockedTicket, 'close');

            $lockedTicket->status = Ticket::STATUS_CLOSED;
            $lockedTicket->save();

            $this->recordActivity($lockedTicket, $user, 'closed', 'Resolved', 'Closed');

            $this->notifyUser($lockedTicket->assignedAgent, $lockedTicket, $user, 'closed',
                'Ticket closed',
                "Ticket {$lockedTicket->ticket_number} was confirmed and closed.",
                false);
        });

        $this->clearDashboardCache();
    }

    public function addComment(Ticket $ticket, string $message, User $author): TicketComment
    {
        return DB::transaction(function () use ($ticket, $message, $author) {
            $lockedTicket = $this->lockTicket($ticket);

            if ($lockedTicket->isClosed()) {
                throw ValidationException::withMessages([
                    'message' => 'Closed tickets are read-only. Comments are not allowed.',
                ]);
            }

            $comment = new TicketComment;
            $comment->message = $message;
            $comment->ticket_id = $lockedTicket->id;
            $comment->user_id = $author->id;
            $comment->save();

            $recipients = [$lockedTicket->creator, $lockedTicket->assignedAgent];
            $alreadyNotifiedIds = [];

            foreach ($recipients as $recipient) {
                if ($recipient === null || in_array($recipient->id, $alreadyNotifiedIds, true)) {
                    continue;
                }
                $alreadyNotifiedIds[] = $recipient->id;

                $this->notifyUser($recipient, $lockedTicket, $author, 'comment',
                    'New comment from '.$author->name,
                    "New comment on ticket {$lockedTicket->ticket_number}: ".mb_strimwidth($message, 0, 80, '...'),
                    false);
            }

            return $comment;
        });
    }

    private function lockTicket(Ticket $ticket): Ticket
    {
        return Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
    }

    private function ensureActionAllowed(Ticket $ticket, string $action): void
    {
        if (! $ticket->canPerform($action)) {
            throw ValidationException::withMessages([
                'ticket' => "This action is not allowed while the ticket is {$ticket->statusLabel()}.",
            ]);
        }
    }

    private function recordActivity(Ticket $ticket, User $user, string $action, ?string $oldValue, ?string $newValue): void
    {
        TicketActivity::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'action' => $action,
            'old_value' => $oldValue,
            'new_value' => $newValue,
        ]);
    }

    private function notifyUser(?User $recipient, Ticket $ticket, User $actor, string $eventType, string $title, string $message, bool $sendEmail): void
    {
        if ($recipient === null || ! $recipient->is_active) {
            return;
        }

        if ($recipient->id === $actor->id) {
            return;
        }

        $recipient->notify(new TicketNotification($ticket, $eventType, $title, $message));

        if ($sendEmail) {
            $this->queueEmail($recipient, $ticket, $title, $message);
        }
    }

    private function queueEmail(User $recipient, Ticket $ticket, string $title, string $message): void
    {
        $recipientEmail = $recipient->email;
        $recipientName = $recipient->name;
        $emailData = [
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'subject' => $ticket->subject,
            'status' => $ticket->statusLabel(),
            'event_title' => $title,
            'event_message' => $message,
        ];

        DB::afterCommit(function () use ($recipientEmail, $recipientName, $emailData) {
            try {
                SendTicketEmail::dispatch($recipientEmail, $recipientName, $emailData);
            } catch (Throwable $exception) {
                Log::error('Could not queue ticket email', [
                    'recipient' => $recipientEmail,
                    'ticket_number' => $emailData['ticket_number'],
                    'error' => $exception->getMessage(),
                ]);
            }
        });
    }

    public function clearDashboardCache(): void
    {
        Cache::forget(self::DASHBOARD_CACHE_KEY);
    }

    private function formatDate($date): string
    {
        return $date ? $date->format('d M Y, h:i A') : '-';
    }
}
