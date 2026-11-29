<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private const ADMIN_STATS_TTL_SECONDS = 60;

    private const TREND_DAYS = 14;

    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return $this->adminDashboard();
        }

        if ($user->isAgent()) {
            return $this->agentDashboard($user);
        }

        return $this->customerDashboard($user);
    }

    private function adminDashboard()
    {
        $stats = Cache::remember(TicketService::DASHBOARD_CACHE_KEY, self::ADMIN_STATS_TTL_SECONDS, function () {
            return $this->buildAdminStatistics();
        });

        $overdueCount = Ticket::overdue()->count();

        $recentTickets = Ticket::with(['category', 'creator', 'assignedAgent'])
            ->latest()
            ->take(8)
            ->get();

        $agentWorkload = User::where('role', User::ROLE_AGENT)
            ->withCount([
                'assignedTickets as active_count' => function ($query) {
                    $query->whereIn('status', Ticket::WORKLOAD_STATUSES);
                },
                'assignedTickets as overdue_count' => function ($query) {
                    $query->overdue();
                },
                'assignedTickets as resolved_count' => function ($query) {
                    $query->whereIn('status', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED]);
                },
            ])
            ->orderBy('name')
            ->get();

        return view('dashboard.admin', [
            'stats' => $stats,
            'overdueCount' => $overdueCount,
            'recentTickets' => $recentTickets,
            'agentWorkload' => $agentWorkload,
        ]);
    }

    private function buildAdminStatistics(): array
    {
        $countsByStatus = Ticket::select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusCounts = [];
        foreach (Ticket::STATUSES as $status => $label) {
            $statusCounts[$status] = (int) ($countsByStatus[$status] ?? 0);
        }

        $countsByPriority = Ticket::select('priority', DB::raw('COUNT(*) AS total'))
            ->groupBy('priority')
            ->pluck('total', 'priority');

        $priorityCounts = [];
        foreach (Ticket::PRIORITIES as $priority => $label) {
            $priorityCounts[$label] = (int) ($countsByPriority[$priority] ?? 0);
        }

        $categoryCounts = Category::withCount('tickets')
            ->orderBy('name')
            ->pluck('tickets_count', 'name')
            ->toArray();

        $trendStart = now()->subDays(self::TREND_DAYS - 1)->startOfDay();
        $countsByDay = Ticket::where('created_at', '>=', $trendStart)
            ->select(DB::raw('DATE(created_at) AS day'), DB::raw('COUNT(*) AS total'))
            ->groupBy('day')
            ->pluck('total', 'day');

        $trend = [];
        for ($i = 0; $i < self::TREND_DAYS; $i++) {
            $date = $trendStart->copy()->addDays($i);
            $trend[$date->format('d M')] = (int) ($countsByDay[$date->format('Y-m-d')] ?? 0);
        }

        $averageMinutes = Ticket::whereIn('status', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED])
            ->whereNotNull('resolved_at')
            ->value(DB::raw('AVG(TIMESTAMPDIFF(MINUTE, created_at, resolved_at))'));

        $averageResolutionHours = $averageMinutes !== null ? round($averageMinutes / 60, 1) : null;

        return [
            'total' => array_sum($statusCounts),
            'status_counts' => $statusCounts,
            'priority_counts' => $priorityCounts,
            'category_counts' => $categoryCounts,
            'trend' => $trend,
            'average_resolution_hours' => $averageResolutionHours,
            'generated_at' => now()->format('h:i:s A'),
        ];
    }

    private function agentDashboard(User $agent)
    {
        $counts = [
            'assigned_total' => Ticket::where('assigned_to', $agent->id)->count(),
            'pending' => Ticket::where('assigned_to', $agent->id)->where('status', Ticket::STATUS_ASSIGNED)->count(),
            'in_progress' => Ticket::where('assigned_to', $agent->id)->where('status', Ticket::STATUS_IN_PROGRESS)->count(),
            'resolved' => Ticket::where('assigned_to', $agent->id)
                ->whereIn('status', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED])->count(),
            'overdue' => Ticket::where('assigned_to', $agent->id)->overdue()->count(),
        ];

        $recentTickets = Ticket::with(['category', 'creator'])
            ->where('assigned_to', $agent->id)
            ->latest('updated_at')
            ->take(8)
            ->get();

        $overdueTickets = Ticket::with(['category', 'creator'])
            ->where('assigned_to', $agent->id)
            ->overdue()
            ->orderBy('due_at')
            ->take(5)
            ->get();

        return view('dashboard.agent', [
            'counts' => $counts,
            'recentTickets' => $recentTickets,
            'overdueTickets' => $overdueTickets,
        ]);
    }

    private function customerDashboard(User $customer)
    {
        $counts = [
            'total' => Ticket::where('created_by', $customer->id)->count(),
            'active' => Ticket::where('created_by', $customer->id)->whereIn('status', Ticket::ACTIVE_STATUSES)->count(),
            'resolved' => Ticket::where('created_by', $customer->id)->where('status', Ticket::STATUS_RESOLVED)->count(),
            'closed' => Ticket::where('created_by', $customer->id)->where('status', Ticket::STATUS_CLOSED)->count(),
        ];

        $recentTickets = Ticket::with(['category', 'assignedAgent'])
            ->where('created_by', $customer->id)
            ->latest('updated_at')
            ->take(8)
            ->get();

        return view('dashboard.customer', [
            'counts' => $counts,
            'recentTickets' => $recentTickets,
        ]);
    }
}
