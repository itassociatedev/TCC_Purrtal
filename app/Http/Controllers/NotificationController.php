<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;

class NotificationController extends Controller
{
    // Keep portal list/count/read-all/clear operations separate from the ticket feed.
    public static function portalNotifications(\App\Models\User $user)
    {
        return $user->notifications()->where('type', '!=', \App\Notifications\TicketNotification::class);
    }

    public const GROUPS = ['tickets', 'assets', 'tasks', 'others'];

    /** The tab of the notification panel that a notification belongs to. Same rule as groupOf in notices.mjs. */
    public static function groupOf(string $type, ?string $module): string
    {
        if ($type === \App\Notifications\TicketNotification::class) return 'tickets';

        return match (strtolower(trim($module ?? ''))) {
            'assets' => 'assets',
            'tasks', 'task module' => 'tasks',
            default => 'others',
        };
    }

    /** Unread and total per tab, in one query. Not sorted: MariaDB refuses a sorted total. */
    public static function groupCounts(\App\Models\User $user): array
    {
        $counts = array_fill_keys(self::GROUPS, ['unread' => 0, 'total' => 0]);
        $query = $user->notifications()->reorder()->toBase();
        $module = $query->getGrammar()->wrap('data->module');
        foreach ($query->selectRaw("type, $module AS module, COUNT(*) AS total, COUNT(*) - COUNT(read_at) AS unread")->groupByRaw("type, $module")->get() as $row) {
            $group = self::groupOf($row->type, $row->module);
            $counts[$group]['unread'] += (int) $row->unread;
            $counts[$group]['total'] += (int) $row->total;
        }

        return $counts;
    }

    /** One tab's notifications. Without a tab, only the regular ones, as the bell had before. */
    private static function inGroup(Request $request)
    {
        $group = $request->validate(['group' => ['nullable', \Illuminate\Validation\Rule::in(['all', ...self::GROUPS])]])['group'] ?? null;
        $user = $request->user();
        if (!$group) return self::portalNotifications($user);
        if ($group === 'all') return $user->notifications();
        if ($group === 'tickets') return $user->notifications()->where('type', \App\Notifications\TicketNotification::class);
        $modules = ['assets' => ['assets'], 'tasks' => ['tasks', 'Task Module']];
        $query = self::portalNotifications($user);
        if ($group !== 'others') return $query->whereIn('data->module', $modules[$group]);

        return $query->where(fn ($rest) => $rest->whereNull('data->module')->orWhereNotIn('data->module', array_merge(...array_values($modules))));
    }

    public static function ticketRecipient(Request $request): \App\Models\User
    {
        $user = $request->user();
        // Reject legacy impersonation parameters even in local/testing environments.
        abort_if($request->filled('preview_person'), 403);
        return $user;
    }

    /** Clear only the signed-in user's portal notification history. */
    public function clear(Request $request)
    {
        // The panel clears one tab at a time and keeps what was not read yet.
        $request->filled('group')
            ? self::inGroup($request)->whereNotNull('read_at')->delete()
            : self::portalNotifications($request->user())->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Display regular portal notifications; ticket alerts have a separate feed.
     */
    public function index(Request $request)
    {
        // Fetches 15 notifications per page
        $notifications = self::portalNotifications($request->user())->paginate(15);

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
        ]);
    }

    /**
     * Mark a single notification as read (Called via Axios in the background).
     */
    public function markAsRead(Request $request, $id)
    {
        // findOrFail is great here so it safely 404s if the ID doesn't exist
        $notification = $request->user()->notifications()->findOrFail($id);

        if (!$notification->read_at) {
            $notification->markAsRead();
        }

        // 🟢 Grab the specific URL we saved in the notification payload
        // If for some reason it doesn't exist, fallback to the dashboard
        $url = $notification->data['action_url'] ?? route('dashboard');

        // 🟢 Perform the Inertia redirect
        return redirect($url);
    }

    /**
     * Mark regular unread notifications as read without changing ticket alerts.
     */
    public function markAllAsRead(Request $request)
    {
        self::inGroup($request)->whereNull('read_at')->update(['read_at' => now()]);

        // If called via Axios, return JSON. If called via normal Inertia visit, redirect back.
        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'All notifications marked as read.');
    }

    public function loadMore(Request $request)
    {
        $limit = 20;
        $query = self::inGroup($request)->orderByDesc('id');
        // "Older than this one" stays right when new notifications arrive in between; a page number does not.
        if ($before = $request->filled('before') ? $request->user()->notifications()->find($request->query('before')) : null) {
            $query->where(fn ($older) => $older->where('created_at', '<', $before->created_at)
                ->orWhere(fn ($same) => $same->where('created_at', $before->created_at)->where('id', '<', $before->id)));
        } else {
            $query->skip((int) $request->query('offset', 20));
        }
        $notifications = $query->take($limit)->get();

        return response()->json([
            'notifications' => $notifications,
            'has_more' => $notifications->count() === $limit // If it fetched 20, there might be more
        ]);
    }
}
