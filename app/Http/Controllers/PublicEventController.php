<?php

namespace App\Http\Controllers;

use App\Http\Requests\Public\CheckAccountEmailRequest;
use App\Http\Requests\Public\InlineLoginRequest;
use App\Http\Requests\Public\RegisterAuditionRequest;
use App\Http\Requests\Public\RegisterTeamRequest;
use App\Models\AuditionParticipant;
use App\Models\AuditionStage;
use App\Models\Event;
use App\Models\Player;
use App\Models\SystemSetting;
use App\Models\Team;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Services\AuditionRegistrationService;
use App\Services\StandingsCalculatorService;
use App\Services\TeamRegistrationService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PublicEventController extends Controller
{
    public function index(Request $request): Response
    {
        $query = Event::query()
            ->where('status', '!=', 'draft')
            ->withOccupiedSlotsCount()
            ->withCount([
                'auditionParticipants as verified_participants_count' => fn ($q) => $q->where('screening_status', 'passed'),
            ]);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('venue_name', 'like', "%{$search}%");
            });
        }

        if ($format = $request->query('format')) {
            $query->where('format', $format);
        }

        if ($participantType = $request->query('participant_type')) {
            $query->where('participant_type', $participantType);
        }

        if ($ageCategory = $request->query('age_category')) {
            $query->where('age_category', $ageCategory);
        }

        if ($status = $request->query('status')) {
            if ($status === 'open') {
                $query->where('status', 'open');
            } elseif ($status === 'quota_full') {
                $query->where('status', 'quota_full');
            } else {
                $query->where('status', $status);
            }
        } else {
            $query->where('status', '!=', 'cancelled');
        }

        $user = $request->user();
        $userTeamsByEvent = collect();
        $activeTeamsForConflict = collect();
        $userParticipantCountsByEvent = collect();
        $teamService = $user ? app(TeamRegistrationService::class) : null;

        if ($user) {
            $userTeams = Team::query()
                ->with('event:id,name,status,match_start_date,match_end_date')
                ->where('user_id', $user->id)
                ->whereIn('status', ['pending_payment', 'active', 'locked_roster', 'expired'])
                ->latest('id')
                ->get();

            $userTeamsByEvent = $userTeams->unique('event_id')->keyBy('event_id');
            $activeTeamsForConflict = $userTeams
                ->whereIn('status', ['pending_payment', 'active', 'locked_roster'])
                ->filter(fn ($t) => $t->event && ! in_array($t->event->status, ['completed', 'cancelled'], true))
                ->values();

            $userParticipantCountsByEvent = AuditionParticipant::query()
                ->where('user_id', $user->id)
                ->selectRaw('event_id, COUNT(*) as total')
                ->groupBy('event_id')
                ->pluck('total', 'event_id');
        }

        $events = $query
            ->orderByRaw("CASE WHEN status = 'open' THEN 1 WHEN status = 'quota_full' THEN 2 WHEN status = 'ongoing' THEN 3 ELSE 4 END")
            ->orderBy('match_start_date')
            ->paginate(9)
            ->withQueryString()
            ->through(function (Event $event) use ($user, $userTeamsByEvent, $activeTeamsForConflict, $userParticipantCountsByEvent, $teamService) {
                $payload = $this->transformPublicEvent($event);

                if ($user) {
                    if ($event->isIndividual()) {
                        $registeredCount = (int) ($userParticipantCountsByEvent->get($event->id) ?? 0);
                        $payload['user_context'] = $registeredCount > 0 ? [
                            'registered_participants_count' => $registeredCount,
                        ] : null;
                    } else {
                        /** @var Team|null $sameEventTeam */
                        $sameEventTeam = $userTeamsByEvent->get($event->id);
                        $conflictTeam = (! $sameEventTeam && $teamService)
                            ? $teamService->findConflictingTeamInCollection($activeTeamsForConflict, $event)
                            : null;

                        $payload['user_context'] = ($sameEventTeam || $conflictTeam) ? [
                            'registered_team' => $sameEventTeam ? [
                                'id' => $sameEventTeam->id,
                                'name' => $sameEventTeam->name,
                                'status' => $sameEventTeam->status,
                            ] : null,
                            'conflicting_team' => $conflictTeam ? [
                                'team_name' => $conflictTeam->name,
                                'event_name' => $conflictTeam->event?->name,
                            ] : null,
                        ] : null;
                    }
                } else {
                    $payload['user_context'] = null;
                }

                return $payload;
            });

        $ageCategories = Event::query()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->select('age_category')
            ->distinct()
            ->orderBy('age_category')
            ->pluck('age_category')
            ->values();

        return Inertia::render('Public/Home', [
            'events' => $events,
            'filters' => [
                'search' => (string) $request->query('search', ''),
                'format' => (string) $request->query('format', ''),
                'participant_type' => (string) $request->query('participant_type', ''),
                'age_category' => (string) $request->query('age_category', ''),
                'status' => (string) $request->query('status', ''),
            ],
            'formats' => Event::FORMATS,
            'participantTypes' => Event::PARTICIPANT_TYPES,
            'ageCategories' => $ageCategories,
            'stats' => [
                'total_events' => Event::query()->whereNotIn('status', ['draft', 'cancelled'])->count(),
                'open_events' => Event::query()->where('status', 'open')->count(),
                'age_categories_count' => Event::query()->whereNotIn('status', ['draft', 'cancelled'])->distinct('age_category')->count('age_category'),
                'cities_count' => Event::query()->whereNotIn('status', ['draft', 'cancelled'])->whereNotNull('city')->where('city', '!=', '')->distinct('city')->count('city'),
                'total_teams' => Team::query()->occupyingQuotaAt(now())->count(),
                'total_verified_players' => Player::query()->where('screening_status', 'passed')->count(),
            ],
        ]);
    }

    public function show(Request $request, Event $event): Response
    {
        if ($event->status === 'draft') {
            abort(404);
        }

        $stages = [];
        $registeredParticipants = [];
        $registeredTeams = [];
        $groups = [];
        $matches = [];
        $leaderboard = ['top_scorers' => [], 'fair_play' => []];

        if ($event->isIndividual()) {
            $stages = $event->auditionStages()
                ->orderBy('stage_number')
                ->get()
                ->map(fn (AuditionStage $s) => [
                    'id' => $s->id,
                    'stage_number' => $s->stage_number,
                    'stage_name' => $s->stage_name,
                    'stage_date' => $s->stage_date?->toDateString(),
                    'stage_date_formatted' => $s->stage_date?->translatedFormat('d M Y'),
                    'start_time' => $s->start_time ? substr((string) $s->start_time, 0, 5) : null,
                    'end_time' => $s->end_time ? substr((string) $s->end_time, 0, 5) : null,
                    'venue_name' => $s->venue_name ?: $event->venue_name,
                    'target_quota' => $s->target_quota,
                    'is_active' => (bool) $s->is_active,
                    'is_completed' => (bool) $s->is_completed,
                    'instructions' => $s->instructions,
                ])
                ->values();

            $registeredParticipants = $event->auditionParticipants()
                ->whereIn('status', ['active', 'confirmed', 'passed', 'registered'])
                ->where('screening_status', 'passed')
                ->orderByRaw('COALESCE(screening_verified_at, created_at) ASC, id ASC')
                ->get()
                ->map(fn (AuditionParticipant $p) => [
                    'id' => $p->id,
                    'registration_number' => $p->registration_number,
                    'bib_number' => $p->bib_number,
                    'public_label' => 'Pass ' . ($p->registration_number ?: ('#' . $p->id)),
                    'preferred_position' => $p->preferred_position,
                    'stage_status' => $p->stage_status,
                    'stage_status_label' => AuditionParticipant::STAGE_STATUSES[$p->stage_status] ?? $p->stage_status,
                ])
                ->values();
        } else {
            $event->loadCount([
                'teams as occupied_slots_count' => fn ($q) => $q->occupyingQuotaAt(now()),
                'teams as active_teams_count' => fn ($q) => $q->whereIn('status', ['active', 'locked_roster']),
            ]);

            $event->load([
                'groups.groupTeams.team',
                'matches.homeTeam',
                'matches.awayTeam',
                'matches.group',
            ]);

            $registeredTeams = $event->teams()
                ->whereIn('status', ['active', 'locked_roster'])
                ->orderBy('created_at')
                ->get()
                ->map(fn (Team $team) => [
                    'id' => $team->id,
                    'name' => $team->name,
                    'origin_association' => $team->origin_association,
                    'status' => $team->status,
                    'home_jersey_color' => $team->home_jersey_color,
                    'logo_url' => $this->publicStorageUrl($team->logo_optimized_path ?: $team->logo_path),
                ]);

            $groups = $event->groups->map(fn ($g) => [
                'id' => $g->id,
                'name' => $g->name,
                'standings' => $g->groupTeams->map(fn ($gt) => [
                    'team_id' => $gt->team_id,
                    'team_name' => $gt->team?->name ?? '-',
                    'played' => $gt->played,
                    'won' => $gt->won,
                    'drawn' => $gt->drawn,
                    'lost' => $gt->lost,
                    'goals_for' => $gt->goals_for,
                    'goals_against' => $gt->goals_against,
                    'goal_difference' => $gt->goal_difference,
                    'points' => $gt->points,
                ])->values(),
            ])->values();

            $matches = $event->matches->map(fn ($m) => [
                'id' => $m->id,
                'match_number' => $m->match_number,
                'stage' => $m->stage,
                'stage_label' => TournamentMatch::stageLabel($m->stage),
                'group_name' => $m->group?->name,
                'home_team_name' => $m->homeTeam?->name ?? 'TBD',
                'away_team_name' => $m->awayTeam?->name ?? 'TBD',
                'kickoff_formatted' => $m->kickoff_at?->translatedFormat('d M Y, H:i').($m->kickoff_at ? ' WIB' : ''),
                'pitch_name' => $m->pitch_name ?: 'Lapangan Utama',
                'status' => $m->status,
                'status_label' => TournamentMatch::STATUSES[$m->status] ?? $m->status,
                'home_score' => $m->home_score,
                'away_score' => $m->away_score,
            ])->values();

            $leaderboard = app(StandingsCalculatorService::class)->getEventLeaderboard($event);
        }

        $userRegistrationContext = null;
        if ($user = $request->user()) {
            if ($event->isIndividual()) {
                $myParticipants = $event->auditionParticipants()
                    ->where('user_id', $user->id)
                    ->get(['id', 'full_name', 'registration_number', 'status'])
                    ->map(fn (AuditionParticipant $p) => [
                        'id' => $p->id,
                        'full_name' => $p->full_name,
                        'registration_number' => $p->registration_number,
                        'status' => $p->status,
                    ])
                    ->values();

                $userRegistrationContext = [
                    'registered_participants' => $myParticipants,
                ];
            } else {
                $teamService = app(TeamRegistrationService::class);
                $sameEventTeam = $event->teams()
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['pending_payment', 'active', 'locked_roster', 'expired'])
                    ->latest('id')
                    ->first();
                $conflictTeam = $sameEventTeam ? null : $teamService->findConflictingActiveRegistration($user, $event);
                $primaryTeam = $teamService->resolvePrimaryTeamForUser($user);

                $userRegistrationContext = [
                    'already_registered_team' => $sameEventTeam ? [
                        'id' => $sameEventTeam->id,
                        'name' => $sameEventTeam->name,
                        'status' => $sameEventTeam->status,
                    ] : null,
                    'conflicting_team' => $conflictTeam ? [
                        'team_name' => $conflictTeam->name,
                        'event_name' => $conflictTeam->event?->name,
                        'date_range' => $conflictTeam->event ? $teamService->formatEventDateRange($conflictTeam->event) : '-',
                    ] : null,
                    'existing_team' => $primaryTeam ? [
                        'id' => $primaryTeam->id,
                        'name' => $primaryTeam->name,
                    ] : null,
                ];
            }
        }

        return Inertia::render('Public/EventDetail', [
            'event' => $this->transformPublicEvent($event, detailed: true),
            'registeredTeams' => $registeredTeams,
            'groups' => $groups,
            'matches' => $matches,
            'leaderboard' => $leaderboard,
            'stages' => $stages,
            'registeredParticipants' => $registeredParticipants,
            'userRegistrationContext' => $userRegistrationContext,
        ])->withViewData([
            'seoMeta' => $this->buildEventSeoMeta($event, isRegisterPage: false),
        ]);
    }

    public function showRegister(Request $request, Event $event): Response|RedirectResponse
    {
        if ($event->status === 'draft') {
            abort(404);
        }

        if ($event->status === 'cancelled') {
            return redirect()->route('events.show', ['event' => $event->slug])
                ->with('error', 'Pendaftaran tidak tersedia karena event ini telah dibatalkan.');
        }

        if ($event->isIndividual()) {
            return redirect()->route('events.register-audition', ['event' => $event->slug]);
        }

        $user = $request->user();
        $existingTeamPayload = null;

        if ($user) {
            $teamService = app(TeamRegistrationService::class);
            $sameEventTeam = $event->teams()
                ->where('user_id', $user->id)
                ->whereIn('status', ['pending_payment', 'active', 'locked_roster'])
                ->latest('id')
                ->first();

            if ($sameEventTeam) {
                return redirect()->route('manager.dashboard', ['team_id' => $sameEventTeam->id])
                    ->with('info', "Tim Anda ({$sameEventTeam->name}) sudah terdaftar pada kompetisi ini.");
            }

            $conflictTeam = $teamService->findConflictingActiveRegistration($user, $event);
            if ($conflictTeam && $conflictTeam->event) {
                return redirect()->route('events.show', ['event' => $event->slug])
                    ->with('warning', "Tim Anda ({$conflictTeam->name}) sudah terdaftar pada kompetisi {$conflictTeam->event->name} ({$teamService->formatEventDateRange($conflictTeam->event)}) yang jadwal penyelenggaraannya bertabrakan.");
            }

            $primaryTeam = $teamService->resolvePrimaryTeamForUser($user);
            if ($primaryTeam) {
                $existingTeamPayload = [
                    'id' => $primaryTeam->id,
                    'name' => $primaryTeam->name,
                    'origin_association' => $primaryTeam->origin_association,
                    'secretariat_address' => $primaryTeam->secretariat_address,
                    'manager_name' => $primaryTeam->manager_name,
                    'manager_whatsapp' => $primaryTeam->manager_whatsapp,
                    'head_coach_name' => $primaryTeam->head_coach_name,
                    'head_coach_license' => $primaryTeam->head_coach_license,
                    'logo_url' => $this->publicStorageUrl($primaryTeam->logo_optimized_path ?: $primaryTeam->logo_path),
                ];
            }
        }

        $event->loadCount([
            'teams as occupied_slots_count' => fn ($q) => $q->occupyingQuotaAt(now()),
        ]);

        return Inertia::render('Public/RegisterTeam', [
            'event' => $this->transformPublicEvent($event, detailed: true),
            'prefillUser' => $user ? [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
            ] : null,
            'existingTeam' => $existingTeamPayload,
        ])->withViewData([
            'seoMeta' => $this->buildEventSeoMeta($event, isRegisterPage: true),
        ]);
    }

    public function checkAccountEmail(CheckAccountEmailRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->validated('email')));
        $user = User::query()->where('email', $email)->first();

        return response()->json([
            'exists' => (bool) $user,
            'name' => $user?->name,
        ]);
    }

    public function inlineLogin(InlineLoginRequest $request, Event $event): RedirectResponse
    {
        if ($event->status === 'draft') {
            abort(404);
        }

        $validated = $request->validated();
        $email = strtolower(trim((string) $validated['email']));

        if (! Auth::attempt([
            'email' => $email,
            'password' => (string) $validated['password'],
            'is_active' => true,
        ])) {
            throw ValidationException::withMessages([
                'login_password' => 'Kata sandi yang Anda masukkan tidak sesuai dengan akun email tersebut.',
            ]);
        }

        $request->session()->regenerate();

        $targetRoute = ($validated['redirect_to'] ?? null) === 'register-audition' || $event->isIndividual()
            ? 'events.register-audition'
            : 'events.register';

        return redirect()
            ->route($targetRoute, ['event' => $event->slug])
            ->with('success', 'Berhasil masuk ke akun Anda. Data pendaftaran telah dimuat otomatis.');
    }

    public function showRegisterAudition(Request $request, Event $event): Response|RedirectResponse
    {
        if ($event->status === 'draft') {
            abort(404);
        }

        if ($event->status === 'cancelled') {
            return redirect()->route('events.show', ['event' => $event->slug])
                ->with('error', 'Pendaftaran tidak tersedia karena event ini telah dibatalkan.');
        }

        if (! $event->isIndividual()) {
            return redirect()->route('events.register', ['event' => $event->slug]);
        }

        $event->load(['eventSessions' => fn ($q) => $q->orderBy('session_date')->orderBy('start_time')]);

        $user = $request->user();
        $existingChildren = [];

        if ($user) {
            $registeredNiksInEvent = AuditionParticipant::query()
                ->where('event_id', $event->id)
                ->pluck('registration_number', 'nik');

            $existingChildren = AuditionParticipant::query()
                ->where('user_id', $user->id)
                ->latest('id')
                ->get()
                ->unique('nik')
                ->values()
                ->map(function (AuditionParticipant $child) use ($event, $registeredNiksInEvent) {
                    $birthDateStr = $child->birth_date?->format('Y-m-d');
                    $ageEligible = true;
                    $ageIneligibleReason = null;

                    if ($birthDateStr && $event->min_birth_date && $birthDateStr < $event->min_birth_date->toDateString()) {
                        $ageEligible = false;
                        $ageIneligibleReason = 'Kelahiran sebelum batas minimal ' . $event->min_birth_date->format('d/m/Y');
                    } elseif ($birthDateStr && $event->max_birth_date && $birthDateStr > $event->max_birth_date->toDateString()) {
                        $ageEligible = false;
                        $ageIneligibleReason = 'Kelahiran melewati batas maksimal ' . $event->max_birth_date->format('d/m/Y');
                    }

                    $genderRestriction = $event->effectiveGenderRestriction();
                    if ($ageEligible && $genderRestriction !== 'all' && $child->gender !== $genderRestriction) {
                        $ageEligible = false;
                        $ageIneligibleReason = $genderRestriction === 'male'
                            ? 'Event ini khusus untuk peserta Laki-laki (Putra)'
                            : 'Event ini khusus untuk peserta Perempuan (Putri)';
                    }

                    $alreadyInEvent = $registeredNiksInEvent->has($child->nik);

                    return [
                        'id' => $child->id,
                        'full_name' => $child->full_name,
                        'nickname' => $child->nickname,
                        'nik' => $child->nik,
                        'birth_date' => $birthDateStr,
                        'birth_date_formatted' => $child->birth_date?->format('d/m/Y'),
                        'gender' => $child->gender,
                        'preferred_position' => $child->preferred_position,
                        'secondary_position' => $child->secondary_position,
                        'dominant_foot' => $child->dominant_foot,
                        'height_cm' => $child->height_cm,
                        'weight_kg' => $child->weight_kg,
                        'current_club_ssb' => $child->current_club_ssb,
                        'playing_experience' => $child->playing_experience,
                        'jersey_size' => $child->jersey_size,
                        'emergency_contact_name' => $child->emergency_contact_name,
                        'emergency_contact_phone' => $child->emergency_contact_phone,
                        'emergency_contact_relation' => $child->emergency_contact_relation,
                        'medical_notes' => $child->medical_notes,
                        'photo_url' => $this->publicStorageUrl($child->photo_path),
                        'has_photo' => ! empty($child->photo_path),
                        'has_birth_certificate' => ! empty($child->birth_certificate_path),
                        'has_family_card' => ! empty($child->family_card_path),
                        'already_in_this_event' => $alreadyInEvent,
                        'this_event_registration_number' => $alreadyInEvent ? $registeredNiksInEvent->get($child->nik) : null,
                        'age_eligible' => $ageEligible,
                        'age_ineligible_reason' => $ageIneligibleReason,
                    ];
                })
                ->values()
                ->all();
        }

        return Inertia::render('Public/RegisterAudition', [
            'event' => array_merge($this->transformPublicEvent($event, detailed: true), [
                'sessions' => $event->eventSessions->map(fn ($s) => [
                    'id' => $s->id,
                    'session_name' => $s->session_name,
                    'session_date' => $s->session_date?->format('d/m/Y'),
                    'start_time' => $s->start_time,
                    'end_time' => $s->end_time,
                    'quota' => $s->quota,
                    'is_full' => $s->isFull(),
                ])->values(),
            ]),
            'prefillUser' => $user ? [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
            ] : null,
            'existingChildren' => $existingChildren,
        ])->withViewData([
            'seoMeta' => $this->buildEventSeoMeta($event, isRegisterPage: true),
        ]);
    }

    public function registerAudition(
        RegisterAuditionRequest $request,
        Event $event,
        AuditionRegistrationService $registrationService
    ): RedirectResponse {
        if ($event->status === 'draft') {
            abort(404);
        }

        $result = $registrationService->registerAuditionParticipant(
            event: $event,
            validated: $request->validated(),
            photoFile: $request->file('photo'),
            birthCertFile: $request->file('birth_certificate'),
            familyCardFile: $request->file('family_card'),
            additionalDocFile: $request->file('additional_doc'),
            authenticatedUser: $request->user(),
            acceptedIp: $request->ip(),
            acceptedUserAgent: $request->userAgent()
        );

        $user = $result['user'];
        $participant = $result['participant'];
        $latestPayment = $result['payment'] ?? $participant->latestPayment;

        if (! $request->user()) {
            Auth::login($user);
            $request->session()->regenerate();
        }

        if ($latestPayment && $latestPayment->status === 'unpaid') {
            $request->session()->put('active_payment_context', 'participant');
            $request->session()->put('active_manager_participant_id', $participant->id);

            $autoSnap = false;
            if (\App\Services\PaymentService::isGatewayMode()
                && ! config('payment.sandbox_simulator')
            ) {
                $defaultProvider = \App\Services\PaymentService::activeGatewayProvider();
                if (\App\Services\PaymentService::isProviderEnabled($defaultProvider)) {
                    try {
                        app(\App\Services\PaymentService::class)->initiateGatewayPayment(
                            payment: $latestPayment,
                            provider: $defaultProvider
                        );
                        $autoSnap = $defaultProvider === 'midtrans';
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Auto initiate gateway on audition registration failed: '.$e->getMessage());
                    }
                }
            }

            if ($autoSnap) {
                $request->session()->flash('auto_open_snap', true);
            }

            return redirect()->route('manager.payments', array_filter([
                'participant_id' => $participant->id,
                'auto_pay' => $autoSnap ? 1 : null,
            ]))
                ->with('success', "Pendaftaran atlet {$participant->full_name} berhasil dicatat (No. Reg: {$participant->registration_number})! Silakan selesaikan pembayaran sebelum batas waktu reservasi berakhir.");
        }

        $request->session()->flash('highlight_participant_id', $participant->id);

        return redirect()->route('manager.dashboard')
            ->with('success', "Pendaftaran atlet {$participant->full_name} berhasil dicatat (No. Reg: {$participant->registration_number})! Silakan pantau tahapan verifikasi berkas di akun Anda.");
    }

    public function register(
        RegisterTeamRequest $request,
        Event $event,
        TeamRegistrationService $registrationService
    ): RedirectResponse {
        if ($event->status === 'draft') {
            abort(404);
        }

        $team = $registrationService->registerNewTeam(
            event: $event,
            validated: $request->validated(),
            logoFile: $request->file('logo'),
            authenticatedUser: $request->user(),
            acceptedIp: $request->ip(),
            acceptedUserAgent: $request->userAgent()
        );

        if (! $request->user()) {
            Auth::login($team->manager);
            $request->session()->regenerate();
        }

        $request->session()->put('active_manager_team_id', $team->id);
        $request->session()->put('active_payment_context', 'team');

        $latestPayment = $team->latestPayment;
        $autoSnap = false;

        if ($latestPayment
            && $latestPayment->status === 'unpaid'
            && \App\Services\PaymentService::isGatewayMode()
            && ! config('payment.sandbox_simulator')
        ) {
            $defaultProvider = \App\Services\PaymentService::activeGatewayProvider();
            if (\App\Services\PaymentService::isProviderEnabled($defaultProvider)) {
                try {
                    $paymentService = app(\App\Services\PaymentService::class);
                    $paymentService->initiateGatewayPayment(
                        payment: $latestPayment,
                        provider: $defaultProvider
                    );
                    $autoSnap = $defaultProvider === 'midtrans';
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Auto initiate gateway on registration failed: ' . $e->getMessage());
                }
            }
        }

        if ($autoSnap) {
            $request->session()->flash('auto_open_snap', true);
        }

        return redirect()->route('manager.payments')
            ->with('success', "Pendaftaran tim {$team->name} berhasil diamankan! Silakan selesaikan pembayaran sebelum batas waktu reservasi berakhir.");
    }

    protected function transformPublicEvent(Event $event, bool $detailed = false): array
    {
        $occupied = $event->occupiedSlotsCount();
        $isUnlimited = $event->isUnlimitedQuota();
        $available = $isUnlimited ? null : $event->availableSlotsCount();

        $effectiveStatus = $isUnlimited
            ? ($event->status === 'open' && $event->isWithinRegistrationWindow() ? 'open' : $event->status)
            : (($event->status === 'open' && $available === 0)
                ? 'quota_full'
                : (($event->status === 'quota_full' && ($available ?? 0) > 0 && $event->isWithinRegistrationWindow()) ? 'open' : $event->status));

        $data = [
            'id' => $event->id,
            'name' => $event->name,
            'slug' => $event->slug,
            'short_description' => HtmlSanitizer::clean($event->short_description),
            'venue_name' => $event->venue_name,
            'venue_maps_url' => $event->venue_maps_url,
            'city' => $event->city,
            'format' => $event->format,
            'format_label' => Event::FORMATS[$event->format] ?? $event->format,
            'event_type' => $event->event_type ?? 'tournament',
            'event_type_label' => Event::EVENT_TYPES[$event->event_type ?? 'tournament'] ?? ($event->event_type ?? 'Turnamen'),
            'participant_type' => $event->participant_type ?? 'team',
            'participant_type_label' => Event::PARTICIPANT_TYPES[$event->participant_type ?? 'team'] ?? 'TIM',
            'registration_label' => ($event->participant_type ?? 'team') === 'individual'
                ? 'Daftar Perorangan'
                : 'Daftar Tim',
            'quota_type' => $event->quota_type ?? 'fixed',
            'is_unlimited_quota' => $isUnlimited,
            'max_participants' => $event->max_participants,
            'age_category' => $event->age_category,
            'gender_restriction' => $event->effectiveGenderRestriction(),
            'gender_restriction_label' => Event::GENDER_RESTRICTIONS[$event->effectiveGenderRestriction()] ?? 'Campuran (Putra & Putri)',
            'min_birth_date' => $event->min_birth_date?->toDateString(),
            'max_birth_date' => $event->max_birth_date?->toDateString(),
            'max_teams' => $event->max_teams,
            'occupied_slots' => $occupied,
            'verified_participants' => (int) ($event->verified_participants_count ?? 0),
            'available_slots' => $available,
            'registration_fee' => (float) $event->registration_fee,
            'prize_info' => $event->prize_info,
            'payment_deadline_hours' => $event->payment_deadline_hours,
            'registration_open_at' => $event->registration_open_at?->toIso8601String(),
            'registration_close_at' => $event->registration_close_at?->toIso8601String(),
            'match_start_date' => $event->match_start_date?->toDateString(),
            'match_end_date' => $event->match_end_date?->toDateString(),
            'status' => $effectiveStatus,
            'can_register' => $event->canAcceptRegistration(),
            'banner_url' => $this->publicStorageUrl($event->banner_optimized_path ?: $event->banner_path),
            'regulation_pdf_url' => $this->publicStorageUrl($event->regulation_pdf_path),
        ];

        if ($detailed) {
            $data['form_presets'] = $event->normalizedFormPresets();
            $data['emergency_contact_mode'] = $event->effectiveEmergencyContactMode();
            $data['custom_fields_schema'] = $event->custom_fields_schema ?? [];
            $data['position_quota_caps'] = $event->position_quota_caps ?? null;
            $data['min_players_per_team'] = $event->min_players_per_team;
            $data['max_players_per_team'] = $event->max_players_per_team;
            $data['min_gk_per_team'] = (int) ($event->min_gk_per_team ?? 2);
            $data['max_officials_per_team'] = $event->max_officials_per_team;
            $data['show_coach_license'] = (bool) ($event->show_coach_license ?? true);
            $data['require_coach_license'] = (bool) (($event->show_coach_license ?? true) && ($event->require_coach_license ?? false));
            $data['lock_roster_until_paid'] = $event->lock_roster_until_paid;
            $data['contact_person'] = $event->contact_person;
            $data['contact_whatsapp'] = $event->contact_whatsapp;
            $data['required_documents'] = collect($event->required_documents ?? [])
                ->map(fn (string $type) => [
                    'type' => $type,
                    'label' => Event::documentLabel($type),
                ])
                ->values();
            $data['tnc'] = $event->resolveTncVersion()->toPublicPayload($event);
            $data['payment_config'] = [
                'mode' => \App\Services\PaymentService::activeMode(),
                'provider' => \App\Services\PaymentService::activeGatewayProvider(),
                'fee_borne_by' => (string) SystemSetting::get('fee_borne_by', 'team'),
                'va_fee' => (int) SystemSetting::get('midtrans_va_fee', 4000),
                'qris_fee_percent' => (float) SystemSetting::get('midtrans_qris_fee_percent', 0.7),
            ];
        }

        return $data;
    }

    protected function publicStorageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $path)) {
            return $path;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $path)) {
            return null;
        }

        $cleanPath = ltrim($path, '/');
        if (str_starts_with($cleanPath, 'storage/')) {
            return url('/'.$cleanPath);
        }

        return url('/storage/'.$cleanPath);
    }

    protected function cleanPlainDescription(Event $event, bool $isRegisterPage = false): string
    {
        $isIndividual = $event->isIndividual();
        $capacity = $isIndividual ? ($event->max_participants ?? $event->max_teams ?? 0) : ($event->max_teams ?? 0);
        $unit = $isIndividual ? 'peserta' : 'tim';

        if ($isRegisterPage) {
            if ($event->isUnlimitedQuota()) {
                return "Formulir pendaftaran resmi untuk kegiatan {$event->name} ({$event->age_category}) di {$event->venue_name}, {$event->city}. Pendaftaran terbuka hingga batas waktu penutupan.";
            }

            $occupied = $event->occupiedSlotsCount();
            $available = max(0, $capacity - $occupied);

            return "Formulir pendaftaran resmi untuk {$event->name} ({$event->age_category}) di {$event->venue_name}, {$event->city}. Sisa slot tersedia: {$available} dari {$capacity} {$unit}.";
        }

        $raw = (string) ($event->short_description ?? '');
        if ($raw !== '') {
            $decoded = html_entity_decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $stripped = preg_replace('/\s+/u', ' ', trim(strip_tags($decoded))) ?? '';
            if ($stripped !== '') {
                return Str::limit($stripped, 160);
            }
        }

        if ($event->isUnlimitedQuota()) {
            return "Pendaftaran resmi {$event->name} ({$event->age_category}) di {$event->venue_name}, {$event->city}. Pendaftaran terbuka.";
        }

        return "Pendaftaran resmi {$event->name} ({$event->age_category}) di {$event->venue_name}, {$event->city}. Kuota maksimal {$capacity} {$unit}.";
    }

    protected function buildEventSeoMeta(Event $event, bool $isRegisterPage = false): array
    {
        $appName = (string) SystemSetting::get('app_name', config('app.name', 'Persija Development'));
        $occupied = $event->occupiedSlotsCount();
        $isUnlimited = $event->isUnlimitedQuota();
        $isIndividual = $event->isIndividual();
        $capacity = $isIndividual ? ($event->max_participants ?? $event->max_teams ?? 0) : ($event->max_teams ?? 0);
        $available = $isUnlimited ? null : max(0, $capacity - $occupied);
        $bannerUrl = $this->publicStorageUrl($event->banner_optimized_path ?: $event->banner_path);
        $description = $this->cleanPlainDescription($event, $isRegisterPage);
        $detailUrl = route('events.show', ['event' => $event->slug]);
        $registerUrl = $isIndividual
            ? route('events.register-audition', ['event' => $event->slug])
            : route('events.register', ['event' => $event->slug]);

        $ogTitle = $isRegisterPage
            ? ($isIndividual ? "Daftar Audisi — {$event->name} ({$event->age_category})" : "Daftar Tim — {$event->name} ({$event->age_category})")
            : "{$event->name} ({$event->age_category})";

        $pageTitle = "{$ogTitle} - {$appName}";

        $sportsEventSchema = array_filter([
            '@type' => 'SportsEvent',
            '@id' => $detailUrl.'#event',
            'name' => "{$event->name} ({$event->age_category})",
            'description' => $this->cleanPlainDescription($event, false),
            'sport' => 'Soccer',
            'startDate' => $event->match_start_date?->toDateString(),
            'endDate' => ($event->match_end_date ?? $event->match_start_date)?->toDateString(),
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'maximumAttendeeCapacity' => $isIndividual
                ? ($event->max_participants ? (int) $event->max_participants : null)
                : ($event->max_teams ? (int) $event->max_teams : null),
            'remainingAttendeeCapacity' => $available !== null ? (int) $available : null,
            'image' => $bannerUrl ? [$bannerUrl] : null,
            'url' => $detailUrl,
            'location' => [
                '@type' => 'Place',
                'name' => $event->venue_name,
                'hasMap' => $event->venue_maps_url ?: null,
                'address' => [
                    '@type' => 'PostalAddress',
                    'addressLocality' => $event->city,
                    'addressCountry' => 'ID',
                ],
            ],
            'offers' => array_filter([
                '@type' => 'Offer',
                'url' => $registerUrl,
                'price' => (float) $event->registration_fee,
                'priceCurrency' => 'IDR',
                'availability' => $event->canAcceptRegistration()
                    ? 'https://schema.org/InStock'
                    : 'https://schema.org/SoldOut',
                'validFrom' => $event->registration_open_at?->toIso8601String(),
                'validThrough' => $event->registration_close_at?->toIso8601String(),
            ], fn ($v) => $v !== null),
        ], fn ($v) => $v !== null);

        $breadcrumbSchema = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'Katalog Kompetisi',
                    'item' => url('/'),
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => "{$event->name} ({$event->age_category})",
                    'item' => $detailUrl,
                ],
            ],
        ];

        return [
            'title' => $pageTitle,
            'og_title' => $ogTitle,
            'description' => $description,
            'image' => $bannerUrl,
            'image_alt' => "{$event->name} ({$event->age_category})",
            'type' => 'article',
            'url' => $isRegisterPage ? $registerUrl : $detailUrl,
            'json_ld' => [$breadcrumbSchema, $sportsEventSchema],
        ];
    }
}
