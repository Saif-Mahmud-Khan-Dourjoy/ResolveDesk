<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    private const PER_PAGE = 15;

    public function __construct(private TicketService $ticketService) {}

    public function index(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(Ticket::STATUSES))],
            'priority' => ['nullable', Rule::in(array_keys(Ticket::PRIORITIES))],
            'category_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $query = Ticket::with(['category', 'creator', 'assignedAgent'])
            ->visibleTo($user);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($subQuery) use ($search) {
                $subQuery->where('ticket_number', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->input('priority'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        if ($user->isAdmin() && $request->filled('assigned_to')) {
            if ($request->input('assigned_to') === 'unassigned') {
                $query->whereNull('assigned_to');
            } else {
                $query->where('assigned_to', $request->input('assigned_to'));
            }
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }

        if ($request->boolean('overdue')) {
            $query->overdue();
        }

        $tickets = $query->latest()->paginate(self::PER_PAGE)->withQueryString();

        return view('tickets.index', [
            'tickets' => $tickets,
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'agents' => $user->isAdmin() ? $this->agentList() : collect(),
        ]);
    }

    public function create()
    {
        Gate::authorize('create', Ticket::class);

        return view('tickets.create', [
            'categories' => Category::activeForDropdown(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Ticket::class);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'priority' => ['required', Rule::in(array_keys(Ticket::PRIORITIES))],
        ], [
            'category_id.exists' => 'Please choose an active category.',
        ]);

        $ticket = $this->ticketService->createTicket($validated, $request->user());

        return redirect()->route('tickets.show', $ticket)
            ->with('success', "Ticket {$ticket->ticket_number} was created successfully.");
    }

    public function show(Request $request, Ticket $ticket)
    {
        Gate::authorize('view', $ticket);

        $ticket->load(['category', 'creator', 'assignedAgent', 'comments.user', 'activities.user']);

        return view('tickets.show', [
            'ticket' => $ticket,
            'agents' => $request->user()->isAdmin() ? $this->agentList() : collect(),
        ]);
    }

    public function edit(Ticket $ticket)
    {
        Gate::authorize('update', $ticket);

        $categories = Category::activeForDropdown();

        if (! $categories->contains('id', $ticket->category_id)) {
            $categories = $categories->concat([$ticket->category])->sortBy('name');
        }

        return view('tickets.edit', [
            'ticket' => $ticket,
            'categories' => $categories,
        ]);
    }

    public function update(Request $request, Ticket $ticket)
    {
        Gate::authorize('update', $ticket);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'priority' => ['required', Rule::in(array_keys(Ticket::PRIORITIES))],
        ]);

        $newCategoryId = (int) $validated['category_id'];
        if ($newCategoryId !== $ticket->category_id) {
            $isActive = Category::where('id', $newCategoryId)->where('is_active', true)->exists();
            if (! $isActive) {
                throw ValidationException::withMessages(['category_id' => 'Please choose an active category.']);
            }
        }

        $changed = $this->ticketService->updateTicket($ticket, $validated, $request->user());

        $message = $changed ? 'Ticket updated successfully.' : 'No changes were made.';

        return redirect()->route('tickets.show', $ticket)->with('success', $message);
    }

    public function assign(Request $request, Ticket $ticket)
    {
        Gate::authorize('assign', $ticket);

        $validated = $request->validate([
            'agent_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $agent = User::findOrFail($validated['agent_id']);

        $changed = $this->ticketService->assignAgent($ticket, $agent, $request->user());

        if (! $changed) {
            return back()->with('info', "The ticket is already assigned to {$agent->name}. Nothing was changed.");
        }

        return back()->with('success', "Ticket assigned to {$agent->name}.");
    }

    public function autoAssign(Request $request, Ticket $ticket)
    {
        Gate::authorize('assign', $ticket);

        $agent = $this->ticketService->autoAssign($ticket, $request->user());

        if ($agent === null) {
            return back()->with('error', 'No active support agent is available. The ticket remains Open.');
        }

        return back()->with('success', "Ticket automatically assigned to {$agent->name} (lowest current workload).");
    }

    public function start(Request $request, Ticket $ticket)
    {
        Gate::authorize('start', $ticket);

        $this->ticketService->startWork($ticket, $request->user());

        return back()->with('success', 'Ticket is now In Progress.');
    }

    public function resolve(Request $request, Ticket $ticket)
    {
        Gate::authorize('resolve', $ticket);

        $validated = $request->validate([
            'resolution_note' => ['required', 'string', 'max:5000'],
        ]);

        $this->ticketService->resolve($ticket, $validated['resolution_note'], $request->user());

        return back()->with('success', 'Ticket marked as Resolved.');
    }

    public function reopen(Request $request, Ticket $ticket)
    {
        Gate::authorize('reopen', $ticket);

        $this->ticketService->reopen($ticket, $request->user());

        return back()->with('success', 'Ticket reopened and moved back to In Progress.');
    }

    public function close(Request $request, Ticket $ticket)
    {
        Gate::authorize('close', $ticket);

        $this->ticketService->close($ticket, $request->user());

        return back()->with('success', 'Ticket closed. Thank you for confirming the resolution.');
    }

    private function agentList()
    {
        return User::where('role', User::ROLE_AGENT)
            ->where('is_active', true)
            ->withCount(['assignedTickets as workload_count' => function ($query) {
                $query->whereIn('status', Ticket::WORKLOAD_STATUSES);
            }])
            ->orderBy('name')
            ->get();
    }
}
