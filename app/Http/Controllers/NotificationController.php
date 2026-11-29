<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

class NotificationController extends Controller
{
    private const DROPDOWN_LIMIT = 5;

    private const SINCE_OVERLAP_SECONDS = 10;

    public function index(Request $request)
    {
        $query = $request->user()->notifications();

        if ($request->input('filter') === 'unread') {
            $query->whereNull('read_at');
        } elseif ($request->input('filter') === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query->paginate(15)->withQueryString();

        return view('notifications.index', ['notifications' => $notifications]);
    }

    public function feed(Request $request)
    {
        $request->validate([
            'since' => ['nullable', 'date'],
        ]);

        $user = $request->user();

        $serverTime = now()->toIso8601String();

        $latest = $user->notifications()->take(self::DROPDOWN_LIMIT)->get();

        $newNotifications = collect();
        if ($request->filled('since')) {
            $since = Carbon::parse($request->input('since'))->subSeconds(self::SINCE_OVERLAP_SECONDS);
            $newNotifications = $user->unreadNotifications()
                ->where('created_at', '>=', $since)
                ->take(20)
                ->get();
        }

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'notifications' => $latest->map(fn ($notification) => $this->formatNotification($notification)),
            'new_notifications' => $newNotifications->map(fn ($notification) => $this->formatNotification($notification)),
            'server_time' => $serverTime,
        ]);
    }

    public function markAsRead(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'unread_count' => $request->user()->unreadNotifications()->count(),
            ]);
        }

        if ($request->boolean('open_ticket') && isset($notification->data['ticket_id'])) {
            return redirect()->route('tickets.show', $notification->data['ticket_id']);
        }

        return back()->with('success', 'Notification marked as read.');
    }

    public function markAllAsRead(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'unread_count' => 0]);
        }

        return back()->with('success', 'All notifications marked as read.');
    }

    private function formatNotification(DatabaseNotification $notification): array
    {
        $data = $notification->data;

        return [
            'id' => $notification->id,
            'title' => $data['title'] ?? 'Notification',
            'message' => $data['message'] ?? '',
            'ticket_number' => $data['ticket_number'] ?? '',
            'event_type' => $data['event_type'] ?? '',
            'ticket_url' => isset($data['ticket_id']) ? route('tickets.show', $data['ticket_id']) : null,
            'is_read' => $notification->read_at !== null,
            'time_ago' => $notification->created_at->diffForHumans(),
        ];
    }
}
