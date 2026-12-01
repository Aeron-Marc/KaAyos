<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\BookingStateException;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingExtra;
use App\Models\BookingQuote;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Review;
use App\Models\Service;
use App\Models\ServiceExtra;
use App\Models\WorkerProfile;
use App\Models\BookingHistory;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Events\BookingCreated;
use App\Events\BookingStatusUpdated;
use App\Events\JobCompletionStatusUpdated;
use App\Events\MessageSent;
use App\Services\BookingMessageService;
use App\Services\GeoTravelService;
use App\Services\ProfanityFilter;
use App\Support\TuyBarangays;
use Carbon\Carbon;
use App\Notifications\BookingCancelled;
use App\Notifications\NewBooking;
use App\Notifications\NewMessage;
use App\Notifications\NewReview;
use App\Notifications\ReportReceived;
use App\Notifications\RescheduleRequested;
use App\Notifications\JobCompletionRequested;
use App\Notifications\JobCompletionConfirmed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

class ClientController extends Controller
{
    protected string $activeSort = 'desc';
    protected function shared(array $only = []): array
    {
        $all = [
            'categories'    => fn() => $this->getCategories(),
            'workers'       => fn() => $this->getWorkers(),
            'bookings'      => fn() => $this->getBookings(),
            'notifications' => fn() => $this->getNotifications(),
            'conversations' => fn() => $this->getConversations(),
            'reviews'       => fn() => $this->getReviews(),
            'stats'         => fn() => $this->getStats(),
        ];

        $keys = $only ?: array_keys($all);
        $data = [];
        foreach ($keys as $key) {
            if (isset($all[$key])) {
                $data[$key] = $all[$key]();
            }
        }
        return $data;
    }

    private static function previewText(string $message): string
    {
        $decoded = json_decode($message, true);
        if ($decoded && isset($decoded['type']) && $decoded['type'] === 'booking_status') {
            $labels = [
                'new'         => '📋 Booking created',
                'cancelled'   => '❌ Booking cancelled',
                'accepted'    => '✅ Booking accepted',
                'en_route'    => '🚗 Worker on the way',
                'in_progress' => '🔧 Work in progress',
                'completed'   => '✅ Booking completed',
            ];
            return $labels[$decoded['status']] ?? '📋 Booking ' . $decoded['status'];
        }
        return $message;
    }

    protected function getCategories(): array
    {
        return ServiceCategory::orderBy('name')->get()->map(fn ($c) => [
            'id'    => strtolower($c->slug ?? $c->name),
            'name'  => $c->name,
            'icon'  => $c->icon ?? 'fa-wrench',
            'color' => 'ic-b',
        ])->toArray();
    }

    protected function getWorkers(): array
    {
        return User::where('role', 'worker')
            ->with('workerProfile.portfolios')
            ->withCount('reviewsReceived')
            ->active()
            ->orderBy('name')
            ->take(50)
            ->get()
            ->map(fn ($u) => [
                'id'               => $u->id,
                'name'             => $u->name,
                'category'         => $u->service_category ?? 'General',
                'avatar'           => $u->avatar ? \Storage::url($u->avatar) : null,
                'initials'         => strtoupper(substr($u->first_name, 0, 1) . substr($u->last_name, 0, 1)),
                'rating'           => $u->workerProfile?->average_rating ?? 0,
                'reviews'          => $u->reviews_received_count,
                'distance'         => $u->residence,
                'price'            => $u->workerProfile?->hourly_rate ?? 0,
                'verified'         => $u->workerProfile?->government_id_verified ?? false,
                'skills'           => $u->workerProfile?->skills ?? [],
                'profile_complete' => $u->workerProfile && (
                    $u->workerProfile->bio
                    || !empty($u->workerProfile->skills)
                    || !empty($u->workerProfile->spoken_languages)
                    || ($u->workerProfile->portfolios && $u->workerProfile->portfolios->count() > 0)
                ),
            ])->toArray();
    }

    protected function getBookings(): array
    {
        $direction = in_array($this->activeSort, ['asc', 'desc']) ? $this->activeSort : 'desc';

        return auth()->user()->bookingsAsClient()
            ->with('worker', 'history')
            ->orderBy('created_at', $direction)
            ->take(20)
            ->get()
            ->map(function ($b) {
                $statusHistory = [];
                foreach ($b->history as $h) {
                    $statusHistory[$h->new_status] = $h->created_at;
                }
                if (!isset($statusHistory['new'])) {
                    $statusHistory['new'] = $b->created_at;
                }

                return [
                    'id'            => $b->id,
                    'worker'        => $b->worker->name ?? 'Unknown',
                    'worker_id'     => $b->worker_id,
                    'service'       => $b->service_category,
                    'date'          => $b->scheduled_at->format('M d, Y · h:i A'),
                    'month'         => $b->scheduled_at->format('M'),
                    'day'           => $b->scheduled_at->format('d'),
                    'time'          => $b->scheduled_at->format('g:i A'),
                    'status'        => ucfirst($b->status),
                    'raw_status'    => $b->status,
                    'price'         => $b->price ?? 0,
                    'tip_amount'    => (float) ($b->tip_amount ?? 0),
                    'property_type' => $b->property_type ?? 'residential',
                    'pricing_type'  => $b->pricing_type ?? 'fixed',
                    'estimated_duration_hours' => $b->estimated_duration_hours ?? 2.0,
                    'complexity_level' => $b->complexity_level ?? 'standard',
                    'complexity_multiplier' => $b->complexity_multiplier ?? 1.0,
                    'work_started_at' => $b->work_started_at?->format('g:i A'),
                    'work_ended_at'   => $b->work_ended_at?->format('g:i A'),
                    'scope_amendment_status' => $b->scope_amendment_status,
                    'scope_amendment_price'  => $b->scope_amendment_price,
                    'scope_amendment_notes'  => $b->scope_amendment_notes,
                    'scope_amendment_requested_at' => $b->scope_amendment_requested_at?->toIso8601String(),
                    'team_status'    => $b->team_status ?? 'none',
                    'team_justification' => $b->team_justification,
                    'team_suggested_at'  => $b->team_suggested_at?->toIso8601String(),
                    'crew'           => $b->bookingWorkers()->with('worker')->get()->map(fn($bw) => [
                        'id'            => $bw->id,
                        'worker_name'   => $bw->worker->name,
                        'role'          => $bw->role,
                        'payout_amount' => $bw->payout_amount,
                        'status'        => $bw->status,
                    ])->values()->toArray(),
                    'location'      => $b->address,
                    'barangay'      => $b->barangay,
                    'latitude'      => $b->latitude,
                    'longitude'     => $b->longitude,
                    'travel_distance_from_prev_km' => $b->travel_distance_from_prev_km,
                    'estimated_transit_minutes'    => $b->estimated_transit_minutes,
                    'gmaps_nav_url' => $b->google_maps_nav_url,
                    'notes'         => $b->notes,
                    'created'       => $b->created_at->format('M d, Y · h:i A'),
                    'booking_ref'   => $b->booking_ref ?? 'BK-' . str_pad($b->id, 5, '0', STR_PAD_LEFT),
                    'status_history'=> $statusHistory,
                    'cancellation_reason' => $b->cancellation_reason,
                    'cancelled_at'  => $b->cancelled_at?->toIso8601String(),
                    'completion_requested_by' => $b->completion_requested_by,
                    'completion_requested_at' => $b->completion_requested_at?->toIso8601String(),
                    'confirmed_by_worker_at' => $b->confirmed_by_worker_at?->toIso8601String(),
                    'confirmed_by_client_at' => $b->confirmed_by_client_at?->toIso8601String(),
                    'completion_status' => $b->getCompletionStatus(),
                    'payment_status'  => $b->payment_status,
                    'down_payment_amount' => $b->down_payment_amount,
                    'down_payment_paid_at' => $b->down_payment_paid_at?->toIso8601String(),
                    'balance_remaining' => $b->balance_remaining,
                    'has_down_payment' => $b->hasDownPayment(),
                    'down_payment_paid' => $b->isDownPaymentPaid(),
                    'minimum_down_payment' => $b->getMinimumDownPayment(),
                ];
            })->toArray();
    }

    protected function getNotifications(): array
    {
        $user = auth()->user();

        $notifications = $user->notifications()
            ->latest()
            ->get()
            ->map(fn ($notif) => $this->mapNotification($notif))
            ->values();

        if ($notifications->isEmpty()) {
            $notifications = collect([[
                'type'   => 'system',
                'title'  => 'Welcome to KaAyos!',
                'desc'   => 'Browse workers and book a service to get started.',
                'time'   => now()->subDay()->diffForHumans(),
                'unread' => false,
                'url'    => route('client.workers'),
            ]]);
        }

        return $notifications->all();
    }

    protected function mapNotification($notif): array
    {
        $data = $notif->data ?? [];
        $type = $data['type'] ?? 'system';

        return [
            'type'           => $type,
            'title'          => $data['title'] ?? 'Notification',
            'desc'           => $data['message'] ?? $data['desc'] ?? '',
            'time'           => $notif->created_at->diffForHumans(),
            'unread'         => is_null($notif->read_at),
            'url'            => $this->notificationUrl($type, $data),
            'booking_id'     => $data['booking_id'] ?? null,
            'conversation_id'=> $data['conversation_id'] ?? null,
        ];
    }

    protected function notificationUrl(string $type, array $data): string
    {
        return match ($type) {
            'message' => route('client.messages', isset($data['conversation_id']) ? ['conversation' => $data['conversation_id']] : []),
            'review'  => route('client.bookings'),
            'booking' => route('client.bookings'),
            default   => route('client.dashboard'),
        };
    }

    protected function getConversations(): array
    {
        $userId = auth()->id();
        $systemUserId = User::getSystemUserId();

        $conversations = Conversation::where('client_id', $userId)
            ->with('worker', 'latestMessage')
            ->latest('last_message_at')
            ->take(20)
            ->get();

        $result = [];

        foreach ($conversations as $convo) {
            $lastMsg = $convo->latestMessage;
            $other = $convo->worker;

            $result[] = [
                'id'              => $convo->id,
                'conversation_id' => $convo->id,
                'name'            => $other?->name ?? 'Unknown',
                'worker_id'       => $convo->worker_id,
                'initials'        => strtoupper(
                    substr($other?->first_name ?? 'U', 0, 1) .
                    substr($other?->last_name ?? 'N', 0, 1)
                ),
                'preview'         => $lastMsg ? self::previewText($lastMsg->message) : 'No messages yet',
                'time'            => $lastMsg?->created_at?->diffForHumans()
                                    ?? $convo->last_message_at?->diffForHumans()
                                    ?? $convo->created_at->diffForHumans(),
                'active'          => false,
                'messages'        => [],
            ];
        }

        if (!empty($result)) {
            $result[0]['active'] = true;

            $firstMessages = Message::where('conversation_id', $result[0]['conversation_id'])
                ->orderBy('created_at')
                ->get()
                ->map(fn ($m) => [
                    'id'        => $m->id,
                    'from'      => $m->sender_id === $systemUserId ? 'system' : ($m->sender_id === $userId ? 'me' : 'them'),
                    'text'      => $m->message,
                    'time'      => $m->created_at->diffForHumans(),
                    'is_system' => $m->sender_id === $systemUserId,
                    'read_at'   => $m->read_at?->diffForHumans(),
                ])->values()->toArray();
            $result[0]['messages'] = $firstMessages;
        }

        return $result;
    }

    protected function getReviews(): array
    {
        $user = auth()->user();

        $pending = $user->bookingsAsClient()
            ->where('status', Booking::STATUS_COMPLETED)
            ->whereDoesntHave('review')
            ->with('worker')
            ->take(20)
            ->get()
            ->map(fn ($b) => [
                'worker'  => $b->worker->name ?? 'Unknown',
                'worker_id' => $b->worker_id,
                'service' => $b->service_category,
                'date'    => $b->completed_at?->format('M d, Y') ?? $b->scheduled_at->format('M d, Y'),
                'booking_id' => $b->id,
            ])->toArray();

        return [
            'pending' => $pending,
            'past'    => $user->reviews()->with('worker', 'booking')->latest()->take(20)->get()->map(fn ($r) => [
                'worker'    => $r->worker->name ?? 'Unknown',
                'service'   => $r->booking->service_category ?? '',
                'date'      => $r->created_at->format('M d, Y'),
                'rating'    => $r->rating,
                'comment'   => $r->comment,
                'photo_url' => $r->photo_url,
                'is_anonymous' => (bool) $r->is_anonymous,
            ])->toArray(),
        ];
    }

    protected function getStats(): array
    {
        $user = auth()->user();

        $activeBookings = $user->bookingsAsClient()
            ->whereIn('status', [Booking::STATUS_ACCEPTED, Booking::STATUS_EN_ROUTE, Booking::STATUS_IN_PROGRESS])
            ->count();

        $completedBookings = $user->bookingsAsClient()
            ->where('status', Booking::STATUS_COMPLETED)
            ->count();

        $unreadMessages = Message::forUser($user->id)->unread()->count();

        $pendingReviews = $user->bookingsAsClient()
            ->where('status', Booking::STATUS_COMPLETED)
            ->whereDoesntHave('review')
            ->count();

        return [
            ['label' => 'Active Bookings', 'value' => $activeBookings, 'icon' => 'fa-calendar-check', 'accent' => true],
            ['label' => 'Completed Jobs',  'value' => $completedBookings, 'icon' => 'fa-circle-check'],
            ['label' => 'Unread Messages', 'value' => $unreadMessages, 'icon' => 'fa-comment-dots'],
            ['label' => 'Pending Reviews', 'value' => $pendingReviews, 'icon' => 'fa-star'],
        ];
    }

    // ── Page Methods ──────────────────────────────────────────────

    public function dashboard(): View
    {
        return view('client.dashboard.overview', $this->shared([
            'stats', 'categories', 'workers', 'bookings', 'notifications',
        ]));
    }

    public function notifications(): View
    {
        return view('client.dashboard.notifications', $this->shared([
            'notifications',
        ]));
    }

    public function markNotificationRead(Request $request, $id)
    {
        $notif = auth()->user()->notifications()->findOrFail($id);
        $notif->markAsRead();

        return back()->with('success', 'Notification marked as read.');
    }

    public function markAllNotificationsRead(Request $request)
    {
        auth()->user()->unreadNotifications->each->markAsRead();

        return back()->with('success', 'All notifications marked as read.');
    }

    public function bookings(Request $request): View
    {
        $this->activeSort = $request->query('sort', 'desc');
        $data = $this->shared([
            'bookings', 'notifications',
        ]);
        $data['activeSort'] = $this->activeSort;

        return view('client.bookings.index', $data);
    }

    public function messages(): View
    {
        return view('client.messages.index', $this->shared([
            'conversations', 'notifications',
        ]));
    }

    public function reviews(): View
    {
        return view('client.reviews.index', $this->shared([
            'reviews', 'notifications',
        ]));
    }

    public function profile(): View
    {
        return view('client.account.profile', $this->shared([
            'notifications',
        ]));
    }

    public function suggestions(): View
    {
        return view('client.suggestions.index', $this->shared([
            'notifications',
        ]));
    }

    public function rescheduleRequest(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) abort(403);
        if (!$booking->isActive()) {
            return response()->json(['success' => false, 'message' => 'Can only reschedule active bookings.'], 422);
        }

        $validated = $request->validate([
            'proposed_at' => ['required', 'date', 'after:now'],
            'reason'      => ['nullable', 'string', 'max:500'],
        ]);

        $booking->update([
            'reschedule_requested_by'  => auth()->id(),
            'reschedule_proposed_at'   => $validated['proposed_at'],
            'reschedule_reason'        => $validated['reason'] ?? null,
            'reschedule_status'        => 'pending',
        ]);

        $booking->load('rescheduleRequestedBy');
        Notification::send($booking->worker, new RescheduleRequested($booking));

        return response()->json(['success' => true, 'message' => 'Reschedule request sent to worker.']);
    }

    public function respondReschedule(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) abort(403);
        if ($booking->reschedule_status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'No pending reschedule request.'], 422);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,decline'],
        ]);

        if ($validated['action'] === 'approve') {
            $booking->update([
                'scheduled_at'           => $booking->reschedule_proposed_at,
                'reschedule_status'      => 'approved',
                'reschedule_responded_at' => now(),
            ]);
        } else {
            $booking->update([
                'reschedule_status'       => 'declined',
                'reschedule_responded_at' => now(),
            ]);
        }

        $booking->load('worker');
        Notification::send($booking->worker, new \App\Notifications\BookingStatusChanged($booking, $booking->status));

        return response()->json(['success' => true, 'message' => 'Reschedule request ' . $validated['action'] . 'd.']);
    }

    public function pollMessages(Request $request, Conversation $conversation): JsonResponse
    {
        if ($conversation->client_id !== auth()->id()) {
            abort(403);
        }

        $systemUserId = User::getSystemUserId();

        $query = $conversation->messages()->orderBy('created_at');

        if ($afterId = $request->integer('after')) {
            $query->where('id', '>', $afterId);
        }

        $messages = $query->get()->map(fn ($m) => [
            'id'        => $m->id,
            'from'      => $m->sender_id === $systemUserId ? 'system' : ($m->sender_id === auth()->id() ? 'me' : 'them'),
            'text'      => $m->message,
            'time'      => $m->created_at->diffForHumans(),
            'is_system' => $m->sender_id === $systemUserId,
            'read_at'   => $m->read_at?->diffForHumans(),
        ]);

        return response()->json(['messages' => $messages]);
    }

    public function markMessagesRead(Conversation $conversation): JsonResponse
    {
        if ($conversation->client_id !== auth()->id()) {
            abort(403);
        }

        $count = Message::markAllAsReadForConversation($conversation->id, auth()->id());

        return response()->json(['success' => true, 'marked_read' => $count]);
    }

    public function startConversation(Request $request): RedirectResponse
    {
        $request->validate(['worker_id' => ['required', 'exists:users,id']]);

        $worker = User::findOrFail($request->worker_id);

        if ($worker->role !== 'worker') {
            abort(404);
        }

        $conversation = Conversation::findOrCreateForPair(auth()->id(), $worker->id);

        return redirect()->route('client.messages', ['conversation' => $conversation->id]);
    }

    // ── API / Mutation Methods ────────────────────────────────────

    public function sendMessage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'conversation_id' => ['required', 'exists:conversations,id'],
            'message'         => ['required', 'string', 'max:2000'],
        ]);

        $conversation = Conversation::findOrFail($validated['conversation_id']);

        if ($conversation->client_id !== auth()->id()) {
            abort(403);
        }

        $latestBooking = Booking::where('client_id', $conversation->client_id)
            ->where('worker_id', $conversation->worker_id)
            ->latest('created_at')
            ->first();

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'booking_id'      => $latestBooking?->id,
            'sender_id'       => auth()->id(),
            'receiver_id'     => $conversation->worker_id,
            'message'         => app(ProfanityFilter::class)->filter($validated['message']),
        ]);

        $conversation->update(['last_message_at' => now()]);

        $msg->load('sender');

        $recipient = $conversation->worker;
        if ($recipient) {
            Notification::send($recipient, new NewMessage($msg));
        }
        broadcast(new MessageSent($msg))->toOthers();

        return response()->json([
            'success' => true,
            'message' => [
                'id'       => $msg->id,
                'from'     => 'me',
                'text'     => $msg->message,
                'time'     => $msg->created_at->diffForHumans(),
                'read_at'  => null,
            ],
        ]);
    }

    public function cancelBooking(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403);
        }

        $oldStatus = $booking->status;

        try {
            $booking->cancel($request->input('reason', 'Cancelled by client'), auth()->id());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (BookingStateException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }

        $booking->load('worker');

        Notification::send($booking->worker, new BookingCancelled($booking, $booking->worker->name));
        broadcast(new BookingStatusUpdated($booking, $oldStatus))->toOthers();

        BookingMessageService::post($booking, 'cancelled');

        return response()->json(['success' => true]);
    }

    public function reportWorker(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'reason'  => ['required', 'string', 'min:10', 'max:5000'],
            'evidence' => ['nullable', 'array', 'max:5'],
            'evidence.*' => ['file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ]);

        $exists = Dispute::where('type', 'worker_report')
            ->where('booking_id', $booking->id)
            ->where('raised_by', auth()->id())
            ->exists();

        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => 'You have already submitted a report for this booking.',
            ], 422);
        }

        $dispute = Dispute::create([
            'type'              => 'worker_report',
            'booking_id'        => $booking->id,
            'raised_by'         => auth()->id(),
            'reported_worker_id' => $booking->worker_id,
            'status'            => 'open',
            'reason'            => $validated['reason'],
        ]);

        // Store evidence files
        if ($request->hasFile('evidence')) {
            foreach ($request->file('evidence') as $file) {
                $path = $file->store('dispute-evidences', 'public');
                DisputeEvidence::create([
                    'dispute_id'   => $dispute->id,
                    'uploaded_by'  => auth()->id(),
                    'file_path'    => $path,
                    'original_name'=> $file->getClientOriginalName(),
                    'mime_type'    => $file->getMimeType(),
                    'size'         => $file->getSize(),
                ]);
            }
        }

        auth()->user()->notify(new ReportReceived($dispute));

        return response()->json([
            'success' => true,
            'message' => 'Your report has been submitted. An admin will review it shortly.',
            'dispute' => ['id' => $dispute->id],
        ]);
    }

    public function storeBooking(Request $request, GeoTravelService $geoTravel): JsonResponse
    {
        $user = auth()->user();

        if ($user->role !== 'client') {
            abort(403);
        }

        $enforced     = (bool) config('kaayos.client_identity.enforced');
        $enforceFrom  = config('kaayos.client_identity.enforce_from');
        $enforcementActive = $enforced && (!$enforceFrom || now()->gte($enforceFrom));

        if ($enforcementActive && ! $user->isClientIdentityVerified()) {
            return response()->json([
                'success' => false,
                'code' => 'identity_verification_required',
                'message' => 'Verify your identity before creating a booking.',
                'redirect' => route('client.account.identity'),
            ], 422);
        }

        $validated = $request->validate([
            'worker_id'        => ['required', 'exists:users,id'],
            'service_category' => ['required', 'string', 'max:255'],
            'scheduled_at'     => ['required', 'date', 'after:now'],
            'house_no'         => ['required_without:address_id', 'string', 'max:255'],
            'barangay'         => ['required_without:address_id', 'string', 'max:255'],
            'address_id'       => ['nullable', 'integer'],
            'property_type'    => ['nullable', 'string', 'in:residential,apartment,commercial,industrial,tenant,property_manager'],
            'pricing_type'     => ['nullable', 'string', 'in:fixed,hourly'],
            'payment_scheme'   => ['nullable', 'string', 'in:hourly,daily,task'],
            'payment_method'   => ['nullable', 'string', 'max:30'],
            'estimated_duration_hours' => ['nullable', 'numeric', 'min:0.5', 'max:24'],
            'complexity_level' => ['nullable', 'string', 'in:standard,moderate,complex,high_hazard,hazardous'],
            'notes'            => ['nullable', 'string', 'max:2000'],
            'price'            => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'down_payment'     => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'service_id'       => ['nullable', 'integer', 'exists:services,id'],
            'latitude'         => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'        => ['nullable', 'numeric', 'between:-180,180'],
            'extras'           => ['nullable', 'array'],
            'extras.*.service_extra_id' => ['nullable', 'exists:service_extras,id'],
            'extras.*.name'    => ['required_with:extras', 'string', 'max:255'],
            'extras.*.cost'    => ['required_with:extras', 'numeric', 'min:1', 'max:10000'],
            'extras.*.source'  => ['nullable', 'in:catalog,custom'],
        ]);

        // A saved address snapshot overrides the client-sent fields (anti-tamper).
        if (!empty($validated['address_id'])) {
            $addressRecord = auth()->user()->addresses()->find($validated['address_id']);

            if (! $addressRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected address is invalid.',
                ], 422);
            }

            $validated['house_no']  = $addressRecord->house_no;
            $validated['barangay']  = $addressRecord->barangay;
            $validated['latitude']  = $addressRecord->latitude;
            $validated['longitude'] = $addressRecord->longitude;
        }

        $worker = User::findOrFail($validated['worker_id']);
        if ($worker->role !== 'worker') {
            return response()->json(['success' => false, 'message' => 'Invalid worker.'], 422);
        }

        if ($worker->suspended_at) {
            return response()->json(['success' => false, 'message' => 'This worker is currently unavailable.'], 422);
        }

        $hasActiveDay = $worker->workerProfile?->hasActiveAvailability() ?? false;
        if (!$hasActiveDay) {
            return response()->json(['success' => false, 'message' => "This worker hasn't set their availability yet. Booking is currently unavailable."], 422);
        }

        // Resolve service and price from provider_services
        $price = $validated['price'] ?? 0;
        $serviceCategory = $validated['service_category'];
        $selectedServiceId = null;
        $selectedServiceName = null;

        if (!empty($validated['service_id'])) {
            $providerService = \App\Models\ProviderService::where('user_id', $worker->id)
                ->where('service_id', $validated['service_id'])
                ->where('is_available', true)
                ->with('service')
                ->first();

            if (! $providerService || ! $providerService->service) {
                return response()->json([
                    'success' => false,
                    'message' => 'This worker does not offer the selected service right now.',
                ], 422);
            }

            $selectedServiceId = $providerService->service_id;
            $selectedServiceName = $providerService->service->name;
            // General Service (billing_type='either'): keep client-sent price from JS calculation
            // Pre-selected services (billing_type='fixed'): use configured service price
            if ($providerService->service->billing_type !== 'either') {
                $price = $providerService->custom_price ?? $providerService->service->base_price ?? 0;
            }
        }

        // Pricing, Duration, and Complexity Calculations
        // Scheme & Rate Calculations
        $paymentScheme = $validated['payment_scheme'] ?? ((($validated['pricing_type'] ?? null) === 'hourly') ? 'hourly' : ($worker->workerProfile?->preferred_payment_scheme ?? 'task'));
        if ($paymentScheme === 'fixed') {
            $paymentScheme = 'task';
        }
        $pricingType = $paymentScheme === 'hourly' ? 'hourly' : 'fixed';

        // A service's billing type overrides the client-selected mode (anti-tamper).
        // 'either' keeps the client's choice; no service selected keeps today's behavior.
        if ($selectedServiceId !== null) {
            $serviceBilling = $providerService->service->billing_type ?? 'either';
            if (in_array($serviceBilling, ['fixed', 'hourly'], true) && $serviceBilling !== $pricingType) {
                $pricingType = $serviceBilling;
                $paymentScheme = $serviceBilling === 'hourly' ? 'hourly' : 'task';
            }
        }

        $durationHours = (float) ($validated['estimated_duration_hours'] ?? 2.0);
        $complexityLevel = $validated['complexity_level'] ?? 'standard';
        $complexityMultiplier = match($complexityLevel) {
            'moderate', 'complex'      => 1.20,
            'high_hazard', 'hazardous' => 1.50,
            default                    => 1.00,
        };

        $agreedRate = null;
        if ($paymentScheme === 'hourly') {
            $agreedRate = (float) ($worker->workerProfile?->hourly_rate ?? 0);
            $basePrice = $agreedRate * $durationHours;
        } elseif ($paymentScheme === 'daily') {
            $days = ceil($durationHours / 8.0);
            if ($days < 1) $days = 1;
            $agreedRate = (float) ($worker->workerProfile?->daily_rate ?? ($worker->workerProfile?->hourly_rate ? $worker->workerProfile->hourly_rate * 8 : $price));
            $basePrice = $agreedRate * $days;
        } else {
            // Task scheme
            $agreedRate = (float) ($worker->workerProfile?->task_base_rate ?? $price);
            $basePrice = $agreedRate;
        }

        // Calculate Extras Total
        $extrasList = $validated['extras'] ?? [];
        $extrasTotal = 0;
        foreach ($extrasList as $extra) {
            $extrasTotal += (float) ($extra['cost'] ?? 0);
        }

        $finalPrice = round(($basePrice * $complexityMultiplier) + $extrasTotal, 2);

        $newStart = Carbon::parse($validated['scheduled_at']);

        // Check exact overlap
        $overlap = Booking::where('worker_id', $worker->id)
            ->whereNotIn('status', [Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED, Booking::STATUS_DECLINED])
            ->where('scheduled_at', $validated['scheduled_at'])
            ->exists();

        if ($overlap) {
            return response()->json(['success' => false, 'message' => 'This worker already has a booking at the selected time.'], 422);
        }

        // Resolve coordinates
        $clientLat = isset($validated['latitude']) && $validated['latitude'] !== '' ? (float) $validated['latitude'] : null;
        $clientLng = isset($validated['longitude']) && $validated['longitude'] !== '' ? (float) $validated['longitude'] : null;

        if ($clientLat === null || $clientLng === null) {
            [$clientLat, $clientLng] = TuyBarangays::pointForStatic($validated['barangay']);
        }

        // Check worker service radius
        $workerRadius = (int) ($worker->workerProfile?->service_radius_km ?? $worker->workerProfile?->service_radius ?? 0);
        if ($workerRadius > 0) {
            $workerLat = $worker->latitude ? (float) $worker->latitude : null;
            $workerLng = $worker->longitude ? (float) $worker->longitude : null;
            if ($workerLat === null || $workerLng === null) {
                [$workerLat, $workerLng] = TuyBarangays::pointForStatic($worker->barangay ?? 'Luna');
            }
            $distFromWorker = $geoTravel->calculateTravel($workerLat, $workerLng, $clientLat, $clientLng);
            if ($distFromWorker['road_distance_km'] > $workerRadius) {
                return response()->json([
                    'success' => false,
                    'message' => "The selected location in {$validated['barangay']} ({$distFromWorker['road_distance_km']} km) exceeds this worker's maximum service radius of {$workerRadius} km.",
                ], 422);
            }
        }

        // Check schedule feasibility against existing bookings on the same day
        $existingBookings = Booking::where('worker_id', $worker->id)
            ->whereDate('scheduled_at', $newStart->toDateString())
            ->whereNotIn('status', [Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED, Booking::STATUS_DECLINED])
            ->get();

        foreach ($existingBookings as $exist) {
            $feasibility = $geoTravel->evaluateScheduleFeasibility(
                $exist,
                $newStart,
                $clientLat,
                $clientLng
            );

            if ($feasibility['status'] === 'conflict') {
                return response()->json([
                    'success'          => false,
                    'conflict'         => true,
                    'message'          => $feasibility['message'],
                    'recommended_time' => $feasibility['recommended_time'],
                ], 422);
            }
        }

        // Compute travel metrics from preceding job on that date or base
        $prevBooking = Booking::where('worker_id', $worker->id)
            ->whereDate('scheduled_at', $newStart->toDateString())
            ->where('scheduled_at', '<', $newStart)
            ->whereNotIn('status', [Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED, Booking::STATUS_DECLINED])
            ->orderByDesc('scheduled_at')
            ->first();

        $travelMetrics = null;
        if ($prevBooking) {
            [$prevLat, $prevLng] = $geoTravel->resolveBookingCoordinates($prevBooking);
            $travelMetrics = $geoTravel->calculateTravel($prevLat, $prevLng, $clientLat, $clientLng);
        } else {
            $workerLat = $worker->latitude ? (float) $worker->latitude : null;
            $workerLng = $worker->longitude ? (float) $worker->longitude : null;
            if ($workerLat === null || $workerLng === null) {
                [$workerLat, $workerLng] = TuyBarangays::pointForStatic($worker->barangay ?? 'Luna');
            }
            $travelMetrics = $geoTravel->calculateTravel($workerLat, $workerLng, $clientLat, $clientLng);
        }

        $address = $validated['house_no'] . ', ' . $validated['barangay'] . ', ' . config('kaayos.default_location');

        $booking = DB::transaction(function () use ($validated, $address, $worker, $serviceCategory, $selectedServiceId, $selectedServiceName, $finalPrice, $pricingType, $paymentScheme, $agreedRate, $extrasTotal, $extrasList, $durationHours, $complexityLevel, $complexityMultiplier, $clientLat, $clientLng, $travelMetrics) {
            $downPaymentAmount = null;
            $paymentStatus = 'pending';

            if (!empty($validated['down_payment']) && (float) $validated['down_payment'] > 0) {
                $downPaymentAmount = round((float) $validated['down_payment'], 2);

                if ($downPaymentAmount > $finalPrice) {
                    $downPaymentAmount = $finalPrice;
                }

                $paymentStatus = 'down_payment_pending';
            }

            $balanceRemaining = $downPaymentAmount !== null
                ? round($finalPrice - $downPaymentAmount, 2)
                : null;

            $booking = Booking::create([
                'client_id'                    => auth()->id(),
                'worker_id'                    => $validated['worker_id'],
                'service_category'             => $serviceCategory,
                'service_id'                   => $selectedServiceId,
                'service_name'                 => $selectedServiceName,
                'scheduled_at'                 => $validated['scheduled_at'],
                'address'                      => $address,
                'house_no'                     => $validated['house_no'],
                'barangay'                     => $validated['barangay'],
                'property_type'                => $validated['property_type'] ?? 'residential',
                'pricing_type'                 => $pricingType,
                'payment_scheme'               => $paymentScheme,
                'agreed_rate'                  => $agreedRate,
                'extras_total'                 => $extrasTotal,
                'payment_method'               => $validated['payment_method'] ?? 'cash',
                'payment_status'               => $paymentStatus,
                'down_payment_amount'          => $downPaymentAmount,
                'balance_remaining'            => $balanceRemaining,
                'estimated_duration_hours'     => $durationHours,
                'complexity_level'             => $complexityLevel,
                'complexity_multiplier'        => $complexityMultiplier,
                'latitude'                     => $clientLat,
                'longitude'                    => $clientLng,
                'travel_distance_from_prev_km' => $travelMetrics['road_distance_km'] ?? null,
                'estimated_transit_minutes'    => $travelMetrics['estimated_minutes'] ?? null,
                'notes'                        => $validated['notes'] ?? null,
                'price'                        => $finalPrice,
                'status'                       => Booking::STATUS_NEW,
                'agreed_by_client_at'          => now(),
            ]);

            foreach ($extrasList as $extraItem) {
                $booking->extras()->create([
                    'service_extra_id' => $extraItem['service_extra_id'] ?? null,
                    'name'             => $extraItem['name'],
                    'cost'             => $extraItem['cost'],
                    'source'           => $extraItem['source'] ?? 'catalog',
                ]);
            }

            $booking->history()->create([
                'old_status' => null,
                'new_status' => Booking::STATUS_NEW,
                'user_id'    => auth()->id(),
            ]);

            return $booking;
        });

        $booking->load('client', 'worker');

        Notification::send($booking->worker, new NewBooking($booking));
        broadcast(new BookingCreated($booking))->toOthers();

        BookingMessageService::post($booking, 'new');

        return response()->json([
            'success' => true,
            'booking' => $booking,
            'redirect' => route('client.bookings'),
        ]);
    }

    public function checkScheduleConflict(Request $request, User $worker, GeoTravelService $geoTravel): JsonResponse
    {
        $scheduledAtStr = $request->query('scheduled_at');
        $barangay = $request->query('barangay');
        $lat = $request->query('latitude');
        $lng = $request->query('longitude');

        if (!$scheduledAtStr) {
            return response()->json(['success' => true, 'status' => 'ok']);
        }

        try {
            $newStart = Carbon::parse($scheduledAtStr);
        } catch (\Exception $e) {
            return response()->json(['success' => true, 'status' => 'ok']);
        }

        $clientLat = $lat ? (float) $lat : null;
        $clientLng = $lng ? (float) $lng : null;
        if ($clientLat === null || $clientLng === null) {
            [$clientLat, $clientLng] = TuyBarangays::pointForStatic($barangay ?: 'Luna');
        }

        // Service radius check
        $workerRadius = (int) ($worker->workerProfile?->service_radius_km ?? $worker->workerProfile?->service_radius ?? 0);
        if ($workerRadius > 0) {
            $workerLat = $worker->latitude ? (float) $worker->latitude : null;
            $workerLng = $worker->longitude ? (float) $worker->longitude : null;
            if ($workerLat === null || $workerLng === null) {
                [$workerLat, $workerLng] = TuyBarangays::pointForStatic($worker->barangay ?? 'Luna');
            }
            $dist = $geoTravel->calculateTravel($workerLat, $workerLng, $clientLat, $clientLng);
            if ($dist['road_distance_km'] > $workerRadius) {
                return response()->json([
                    'success'     => true,
                    'status'      => 'out_of_radius',
                    'message'     => "This location is {$dist['road_distance_km']} km away, exceeding worker's service radius ({$workerRadius} km).",
                    'distance_km' => $dist['road_distance_km'],
                ]);
            }
        }

        $existingBookings = Booking::where('worker_id', $worker->id)
            ->whereDate('scheduled_at', $newStart->toDateString())
            ->whereNotIn('status', [Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED, Booking::STATUS_DECLINED])
            ->get();

        foreach ($existingBookings as $exist) {
            $res = $geoTravel->evaluateScheduleFeasibility($exist, $newStart, $clientLat, $clientLng);
            if ($res['status'] === 'conflict' || $res['status'] === 'tight') {
                return response()->json([
                    'success'          => true,
                    'status'           => $res['status'],
                    'message'          => $res['message'],
                    'recommended_time' => $res['recommended_time'] ?? null,
                    'required_transit' => $res['required_transit'] ?? null,
                    'distance_km'      => $res['distance_km'] ?? null,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'status'  => 'feasible',
            'message' => 'Schedule buffer is feasible.',
        ]);
    }

    public function submitReview(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403);
        }

        if ($booking->status !== Booking::STATUS_COMPLETED) {
            return response()->json(['success' => false, 'message' => 'Can only review completed bookings.'], 422);
        }

        $validated = $request->validate([
            'rating'  => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'photo'   => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'is_anonymous' => ['nullable', 'boolean'],
        ]);

        $photoPath = $request->hasFile('photo')
            ? $request->file('photo')->store('review-photos', 'public')
            : null;

        $existingReview = Review::where('booking_id', $booking->id)->first();
        if ($existingReview) {
            return response()->json([
                'success' => false,
                'message' => 'You already submitted a review for this booking. Reviews cannot be edited after submission.',
            ], 422);
        }

        $review = Review::create([
            'booking_id'  => $booking->id,
            'client_id'   => auth()->id(),
            'worker_id'   => $booking->worker_id,
            'rating'      => $validated['rating'],
            'comment'     => app(ProfanityFilter::class)->filter($validated['comment'] ?? null),
            'photo_path'  => $photoPath,
            'is_anonymous'=> $request->boolean('is_anonymous'),
        ]);

        $review->load('client');

        $averageRating = (float) Review::where('worker_id', $booking->worker_id)->avg('rating');
        WorkerProfile::updateOrCreate(
            ['user_id' => $booking->worker_id],
            ['average_rating' => round($averageRating, 2)]
        );

        Notification::send($booking->worker, new NewReview($review));

        return response()->json(['success' => true, 'review' => $review]);
    }

    protected function persistTip(Request $request, Booking $booking): void
    {
        if (!$request->filled('tip_amount')) {
            return;
        }

        $validated = $request->validate([
            'tip_amount' => ['nullable', 'numeric', 'min:0', 'max:10000'],
        ]);

        $booking->tip_amount = round((float) $validated['tip_amount'], 2);
        $booking->save();
    }

    public function markJobComplete(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403, 'This booking does not belong to you.');
        }

        if ($booking->status !== Booking::STATUS_IN_PROGRESS) {
            return response()->json([
                'success' => false,
                'message' => 'Can only mark complete jobs that are in progress.',
            ], 422);
        }

        $this->persistTip($request, $booking);

        try {
            $booking->markComplete(auth()->user());
            $booking->fresh();
            
            // Notify worker if this was first request
            if ($booking->completion_requested_by === auth()->id() && $booking->confirmed_by_worker_at === null) {
                Notification::send(
                    $booking->worker,
                    new JobCompletionRequested($booking, auth()->user()->name, 'client')
                );
            } else if ($booking->confirmed_by_worker_at !== null && $booking->status === Booking::STATUS_COMPLETED) {
                // Both confirmed - notify of full completion
                Notification::send(
                    $booking->worker,
                    new JobCompletionConfirmed($booking, auth()->user()->name, 'client')
                );
            }
            
            $booking->load('worker');
            broadcast(new JobCompletionStatusUpdated(
                $booking,
                'client',
                false
            ))->toOthers();

            return response()->json([
                'success' => true,
                'message' => 'Job marked as complete.',
                'booking' => $booking,
                'completion_status' => $booking->getCompletionStatus(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function confirmJobCompletion(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403, 'This booking does not belong to you.');
        }

        if (!$booking->isCompletionPending()) {
            return response()->json([
                'success' => false,
                'message' => 'This job is not awaiting completion confirmation.',
            ], 422);
        }

        $this->persistTip($request, $booking);

        try {
            $afterSave = function (Booking $fresh) {
                if ($fresh->status === Booking::STATUS_COMPLETED) {
                    $total = $fresh->price ?? 0;

                    BookingQuote::updateOrCreate(
                        ['booking_id' => $fresh->id],
                        [
                            'worker_id'    => $fresh->worker_id,
                            'total_amount' => $total,
                            'tip_amount'   => (float) ($fresh->tip_amount ?? 0),
                        ]
                    );
                }
            };

            $booking->markComplete(auth()->user(), $afterSave);
            $booking->fresh();
            $isFullyCompleted = $booking->status === Booking::STATUS_COMPLETED;
            
            $booking->load('worker');
            
            // Notify worker
            Notification::send(
                $booking->worker,
                new JobCompletionConfirmed($booking, auth()->user()->name, 'client')
            );
            
            broadcast(new JobCompletionStatusUpdated(
                $booking,
                'client',
                $isFullyCompleted
            ))->toOthers();

            return response()->json([
                'success' => true,
                'message' => 'Job completion confirmed.' . ($isFullyCompleted ? ' Job is now complete!' : ''),
                'booking' => $booking,
                'completion_status' => $booking->getCompletionStatus(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function payDownPayment(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403, 'This booking does not belong to you.');
        }

        if (! $booking->hasDownPayment()) {
            return response()->json([
                'success' => false,
                'message' => 'This booking has no down payment to settle.',
            ], 422);
        }

        if ($booking->isDownPaymentPaid()) {
            return response()->json([
                'success' => false,
                'message' => 'Down payment has already been marked as paid.',
            ], 422);
        }

        $booking->update([
            'down_payment_paid_at' => now(),
            'payment_status'       => 'down_payment_paid',
        ]);

        $booking->load('worker');

        return response()->json([
            'success' => true,
            'message' => 'Down payment marked as paid. Balance remaining: ₱' . number_format((float) ($booking->balance_remaining ?? 0), 2),
            'booking' => $booking,
        ]);
    }

    public function trackLiveLocation(Booking $booking, GeoTravelService $geoTravel): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403, 'Unauthorized');
        }

        // If job is already in progress or completed, worker has arrived
        if (in_array($booking->status, [Booking::STATUS_IN_PROGRESS, Booking::STATUS_COMPLETED])) {
            return response()->json([
                'success'       => true,
                'status'        => $booking->status,
                'arrived'       => true,
                'worker_name'   => $booking->worker->name ?? 'Worker',
                'worker_phone'  => $booking->worker->phone ?? '',
                'service'       => $booking->service_category,
                'message'       => 'Worker has arrived at your location.',
            ]);
        }

        if ($booking->status !== Booking::STATUS_EN_ROUTE) {
            return response()->json([
                'success' => false,
                'status'  => $booking->status,
                'arrived' => false,
                'message' => 'Live tracking is only available when worker is en route.',
            ]);
        }

        [$destLat, $destLng] = $geoTravel->resolveBookingCoordinates($booking);

        $hasLivePing = !empty($booking->worker_live_latitude) && !empty($booking->worker_live_longitude);
        if ($hasLivePing) {
            $workerLat = (float) $booking->worker_live_latitude;
            $workerLng = (float) $booking->worker_live_longitude;
            $isLive = true;
        } else {
            [$workerLat, $workerLng] = $geoTravel->resolveWorkerCoordinates($booking->worker);
            $isLive = false;
        }

        $roadRoute = $geoTravel->fetchRoadRoute($workerLat, $workerLng, $destLat, $destLng);
        $secondsAgo = $booking->worker_live_updated_at ? (int) abs(now()->diffInSeconds($booking->worker_live_updated_at)) : null;
        $etaTime = now()->addMinutes($roadRoute['estimated_minutes'])->format('g:i A');

        return response()->json([
            'success'           => true,
            'status'            => $booking->status,
            'arrived'           => false,
            'worker_name'       => $booking->worker->name ?? 'Worker',
            'worker_phone'      => $booking->worker->phone ?? '',
            'service'           => $booking->service_category,
            'worker_lat'        => $workerLat,
            'worker_lng'        => $workerLng,
            'worker_heading'    => $booking->worker_live_heading,
            'worker_speed'      => $booking->worker_live_speed,
            'dest_lat'          => $destLat,
            'dest_lng'          => $destLng,
            'dest_address'      => $booking->address . ($booking->barangay ? ', ' . $booking->barangay : ''),
            'remaining_km'      => $roadRoute['road_distance_km'],
            'formatted_dist'    => $roadRoute['formatted_distance'],
            'remaining_minutes' => $roadRoute['estimated_minutes'],
            'formatted_time'    => $roadRoute['formatted_time'],
            'eta_time'          => $etaTime,
            'route_coordinates' => $roadRoute['geometry'],
            'last_ping_seconds' => $secondsAgo,
            'is_live'           => $isLive,
            'is_snapped_road'   => $roadRoute['is_osrm'] ?? false,
            'live_tracked_at'   => $booking->worker_live_updated_at?->toIso8601String(),
        ]);
    }

    public function respondScopeAmendment(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,decline'],
        ]);

        if ($booking->scope_amendment_status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'No pending scope amendment request for this booking.'], 422);
        }

        if ($validated['action'] === 'approve') {
            $booking->update([
                'price' => $booking->scope_amendment_price,
                'scope_amendment_status' => 'approved',
            ]);

            $booking->history()->create([
                'user_id' => auth()->id(),
                'old_status' => $booking->status,
                'new_status' => $booking->status,
                'notes' => 'Approved scope amendment: updated to ₱' . number_format($booking->scope_amendment_price, 2),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Scope amendment approved. Updated price: ₱' . number_format($booking->price, 2),
                'price' => $booking->price,
            ]);
        }

        $booking->update([
            'scope_amendment_status' => 'declined',
        ]);

        $booking->history()->create([
            'user_id' => auth()->id(),
            'old_status' => $booking->status,
            'new_status' => $booking->status,
            'notes' => 'Declined on-site scope amendment proposal',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Scope amendment declined. Original price retained.',
        ]);
    }

    public function respondTeamSuggestion(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->client_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,decline'],
        ]);

        if ($booking->team_status !== 'suggested') {
            return response()->json(['success' => false, 'message' => 'No pending team recommendation for this booking.'], 422);
        }

        if ($validated['action'] === 'approve') {
            $booking->update(['team_status' => 'client_approved']);

            // Update all pending crew members to 'invited'
            $booking->bookingWorkers()->where('status', 'pending_client_approval')->update([
                'status' => 'invited',
                'invited_at' => now(),
            ]);

            $booking->history()->create([
                'user_id' => auth()->id(),
                'old_status' => $booking->status,
                'new_status' => $booking->status,
                'notes' => 'Client approved worker team / peer recommendation',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Team recommendation approved. Team members have been notified!',
            ]);
        }

        $booking->update(['team_status' => 'client_declined']);
        $booking->bookingWorkers()->where('status', 'pending_client_approval')->update([
            'status' => 'declined',
            'responded_at' => now(),
        ]);

        $booking->history()->create([
            'user_id' => auth()->id(),
            'old_status' => $booking->status,
            'new_status' => $booking->status,
            'notes' => 'Client declined team recommendation; proceeding with solo worker',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Team recommendation declined. Proceeding with solo worker.',
        ]);
    }
}


