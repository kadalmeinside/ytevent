<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminPasswordRequest;
use App\Models\EmailNotificationLog;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Player;
use App\Models\Team;
use App\Models\WebhookLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(): Response
    {
        $events = Event::query()
            ->withOccupiedSlotsCount()
            ->withCount([
                'teams as active_teams_count' => fn ($q) => $q->whereIn('status', ['active', 'locked_roster']),
                'auditionParticipants as active_participants_count' => fn ($q) => $q->where('status', 'active'),
            ])
            ->withSum(['payments as revenue_paid' => function ($q) {
                $q->where('status', 'paid');
            }], 'total_amount')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Event $event) {
                $isIndividual = $event->isIndividual();

                return [
                    'id' => $event->id,
                    'name' => $event->name,
                    'slug' => $event->slug,
                    'participant_type' => $event->participant_type ?? 'team',
                    'format_label' => Event::FORMATS[$event->format] ?? $event->format,
                    'age_category' => $event->age_category,
                    'status' => $event->status,
                    'quota_type' => $event->quota_type ?? 'fixed',
                    'is_unlimited_quota' => $event->isUnlimitedQuota(),
                    'max_teams' => $event->max_teams,
                    'max_participants' => $event->max_participants,
                    'occupied_slots' => $event->occupiedSlotsCount(),
                    'active_teams' => $isIndividual
                        ? (int) ($event->active_participants_count ?? 0)
                        : (int) ($event->active_teams_count ?? 0),
                    'registration_fee' => (float) $event->registration_fee,
                    'revenue_paid' => (float) ($event->revenue_paid ?? 0),
                ];
            });

        return Inertia::render('Admin/Dashboard', [
            'metrics' => [
                'total_events' => Event::count(),
                'occupied_slots_total' => Team::query()->occupyingQuotaAt(now())->count(),
                'active_teams_total' => Team::query()->whereIn('status', ['active', 'locked_roster'])->count(),
                'waiting_verification_count' => Payment::query()->where('status', 'waiting_verification')->count(),
                'refund_required_count' => Payment::query()->where('status', 'refund_required')->count(),
                'total_paid_revenue' => (float) Payment::query()->where('status', 'paid')->sum('total_amount'),
                'players_submitted_count' => Player::query()->where('screening_status', 'submitted')->count(),
                'ready_to_lock_teams_count' => Team::query()->where('status', 'active')->where('screening_status', 'all_passed')->count(),
                'locked_teams_count' => Team::query()->where('status', 'locked_roster')->count(),
                'failed_emails_count' => EmailNotificationLog::query()->where('status', 'failed')->count(),
                'failed_webhooks_count' => WebhookLog::query()->where('status', 'failed')->count(),
                'failed_jobs_count' => DB::table('failed_jobs')->count(),
            ],
            'eventsOverview' => $events,
        ]);
    }

    /**
     * Memperbarui kata sandi akun panitia / admin secara mandiri.
     */
    public function updatePassword(UpdateAdminPasswordRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $user = $request->user();

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);
        $user->setRememberToken(null);
        $user->save();

        $request->session()->regenerate();

        return redirect()->back()->with('success', 'Kata sandi akun panitia Anda berhasil diperbarui. Sesi perangkat lain telah keluar.');
    }
}
