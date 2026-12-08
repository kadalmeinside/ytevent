<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendEventBlastEmailRequest;
use App\Http\Requests\Admin\StoreEventRequest;
use App\Http\Requests\Admin\UpdateEventRequest;
use App\Models\AuditLog;
use App\Models\AuditionParticipant;
use App\Models\AuditionStage;
use App\Models\Event;
use App\Models\ScoutingEvaluation;
use App\Models\Team;
use App\Models\TncVersion;
use App\Services\EmailNotificationService;
use App\Services\ImageOptimizationService;
use App\Services\QuotaExpirationService;
use App\Support\HtmlSanitizer;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EventController extends Controller
{
    public function __construct(
        protected ImageOptimizationService $imageOptimization
    ) {}

    public function index(): Response
    {
        $this->authorize('viewAny', Event::class);

        $events = Event::query()
            ->withOccupiedSlotsCount()
            ->withCount([
                'teams as total_teams_count',
                'auditionParticipants as total_participants_count',
            ])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Event $event) => [
                'id' => $event->id,
                'name' => $event->name,
                'slug' => $event->slug,
                'city' => $event->city,
                'venue_name' => $event->venue_name,
                'venue_maps_url' => $event->venue_maps_url,
                'format' => $event->format,
                'format_label' => Event::FORMATS[$event->format] ?? $event->format,
                'event_type' => $event->event_type ?? 'tournament',
                'event_type_label' => Event::EVENT_TYPES[$event->event_type ?? 'tournament'] ?? ($event->event_type ?? 'Turnamen'),
                'participant_type' => $event->participant_type ?? 'team',
                'quota_type' => $event->quota_type ?? 'fixed',
                'max_participants' => $event->max_participants,
                'age_category' => $event->age_category,
                'max_teams' => $event->max_teams,
                'occupied_slots' => $event->occupiedSlotsCount(),
                'total_registrants' => $event->isIndividual()
                    ? (int) ($event->total_participants_count ?? 0)
                    : (int) ($event->total_teams_count ?? 0),
                'active_teams' => (int) ($event->active_teams_count ?? 0),
                'registration_fee' => (float) $event->registration_fee,
                'payment_deadline_hours' => $event->payment_deadline_hours,
                'match_start_date' => $event->match_start_date?->toDateString(),
                'status' => $event->status,
            ]);

        return Inertia::render('Admin/Events/Index', [
            'events' => $events,
        ]);
    }

    /**
     * Halaman Detail Manajemen Event (Event Workspace Hub).
     */
    public function show(Request $request, Event $event): Response
    {
        $this->authorize('view', $event);

        $participantType = $event->participant_type ?? 'team';
        $eventType = $event->event_type ?? 'tournament';

        $eventData = [
            'id' => $event->id,
            'name' => $event->name,
            'slug' => $event->slug,
            'city' => $event->city,
            'venue_name' => $event->venue_name,
            'venue_maps_url' => $event->venue_maps_url,
            'format' => $event->format,
            'format_label' => Event::FORMATS[$event->format] ?? $event->format,
            'event_type' => $eventType,
            'event_type_label' => Event::EVENT_TYPES[$eventType] ?? $eventType,
            'participant_type' => $participantType,
            'quota_type' => $event->quota_type ?? 'fixed',
            'max_participants' => $event->max_participants,
            'max_teams' => $event->max_teams,
            'position_quota_caps' => $event->position_quota_caps ?? [],
            'age_category' => $event->age_category,
            'min_birth_date' => $event->min_birth_date?->format('d M Y'),
            'max_birth_date' => $event->max_birth_date?->format('d M Y'),
            'occupied_slots' => $event->occupiedSlotsCount(),
            'registration_fee' => (float) $event->registration_fee,
            'payment_deadline_hours' => $event->payment_deadline_hours,
            'match_start_date' => $event->match_start_date?->toDateString(),
            'match_end_date' => $event->match_end_date?->toDateString(),
            'status' => $event->status,
            'certificates_released' => (bool) $event->certificates_released,
        ];

        $summary = [];
        $participants = [];
        $participantsPagination = null;
        $participantFilters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => (string) $request->query('status', 'all'),
        ];
        $teams = [];
        $sessions = [];
        $stages = [];
        $positionBreakdown = [];

        if ($participantType === 'individual') {
            $baseParticipantsQuery = AuditionParticipant::query()
                ->where('event_id', $event->id);

            $statusCounts = (clone $baseParticipantsQuery)
                ->selectRaw('screening_status, COUNT(*) as aggregate')
                ->groupBy('screening_status')
                ->pluck('aggregate', 'screening_status');

            $totalCount = (int) $statusCounts->sum();
            $submittedCount = (int) ($statusCounts->get('submitted') ?? 0);
            $passedCount = (int) ($statusCounts->get('passed') ?? 0);
            $rejectedCount = (int) ($statusCounts->get('rejected') ?? 0);

            $paidCount = (clone $baseParticipantsQuery)
                ->whereHas('latestPayment', fn ($q) => $q->where('status', 'paid'))
                ->count();

            $digitalPassQuery = (clone $baseParticipantsQuery)
                ->where('screening_status', 'passed')
                ->whereHas('latestPayment', fn ($q) => $q->where('status', 'paid'));

            $summary = [
                'total' => $totalCount,
                'paid' => $paidCount,
                'submitted' => $submittedCount,
                'passed' => $passedCount,
                'rejected' => $rejectedCount,
                'digital_pass_active' => $digitalPassQuery->count(),
            ];

            if (! empty($event->position_quota_caps) && is_array($event->position_quota_caps)) {
                $countsByPos = (clone $baseParticipantsQuery)
                    ->whereNotNull('preferred_position')
                    ->selectRaw('UPPER(preferred_position) as pos, COUNT(*) as aggregate')
                    ->groupByRaw('UPPER(preferred_position)')
                    ->pluck('aggregate', 'pos');

                foreach ($event->position_quota_caps as $pos => $cap) {
                    $posKey = strtoupper((string) $pos);
                    $positionBreakdown[] = [
                        'position' => $posKey,
                        'cap' => (int) $cap,
                        'occupied' => (int) ($countsByPos->get($posKey) ?? 0),
                    ];
                }
            }

            $sessions = $event->eventSessions()
                ->orderBy('session_date')
                ->orderBy('start_time')
                ->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'session_name' => $s->session_name,
                    'session_date' => $s->session_date?->format('d M Y'),
                    'start_time' => $s->start_time,
                    'end_time' => $s->end_time,
                    'max_quota' => $s->max_quota,
                    'occupied_slots' => $s->occupied_slots,
                ])
                ->values();

            $stages = $event->auditionStages()
                ->withCount(['attendances as present_count' => fn ($q) => $q->where('status', 'present')])
                ->orderBy('stage_number')
                ->get()
                ->map(fn ($st) => [
                    'id' => $st->id,
                    'stage_number' => $st->stage_number,
                    'stage_name' => $st->stage_name,
                    'stage_date' => $st->stage_date?->format('d M Y'),
                    'start_time' => $st->start_time ? substr((string) $st->start_time, 0, 5) : null,
                    'end_time' => $st->end_time ? substr((string) $st->end_time, 0, 5) : null,
                    'venue_name' => $st->venue_name,
                    'target_quota' => $st->target_quota,
                    'present_count' => (int) ($st->present_count ?? 0),
                    'is_active' => (bool) $st->is_active,
                    'is_completed' => (bool) $st->is_completed,
                    'instructions' => $st->instructions,
                ])
                ->values();

            $listQuery = (clone $baseParticipantsQuery)
                ->with(['eventSession:id,session_name', 'latestPayment']);

            if (in_array($participantFilters['status'], ['submitted', 'passed', 'rejected', 'draft'], true)) {
                $listQuery->where('screening_status', $participantFilters['status']);
            }

            if ($participantFilters['search'] !== '') {
                $searchTerm = $participantFilters['search'];
                $listQuery->where(function ($q) use ($searchTerm) {
                    $q->where('full_name', 'like', "%{$searchTerm}%")
                        ->orWhere('registration_number', 'like', "%{$searchTerm}%")
                        ->orWhere('nik', 'like', "%{$searchTerm}%")
                        ->orWhere('current_club_ssb', 'like', "%{$searchTerm}%");
                });
            }

            $paginator = $listQuery
                ->orderByRaw("CASE screening_status WHEN 'submitted' THEN 1 WHEN 'rejected' THEN 2 WHEN 'passed' THEN 3 ELSE 4 END")
                ->latest('id')
                ->paginate(25)
                ->withQueryString();

            $participants = collect($paginator->items())->map(function (AuditionParticipant $p) use ($event) {
                $p->setRelation('event', $event);
                $docs = $p->getStructuredDocuments();

                return [
                    'id' => $p->id,
                    'registration_number' => $p->registration_number,
                    'bib_number' => $p->bib_number,
                    'full_name' => $p->full_name,
                    'nickname' => $p->nickname,
                    'nik' => $p->nik,
                    'birth_date' => $p->birth_date?->format('d/m/Y'),
                    'preferred_position' => $p->preferred_position,
                    'current_club_ssb' => $p->current_club_ssb,
                    'session_name' => $p->eventSession?->session_name,
                    'is_paid' => $p->isPaid(),
                    'screening_status' => $p->screening_status,
                    'screening_status_label' => $p->screeningStatusLabel(),
                    'stage_status' => $p->stage_status,
                    'stage_status_label' => $p->stageStatusLabel(),
                    'can_download_bib' => $p->canDownloadBib(),
                    'docs_total' => count($docs),
                    'docs_valid' => collect($docs)->where('validation_status', 'valid')->count(),
                    'photo_url' => $p->photo_path ? Storage::disk('public')->url($p->photo_path) : null,
                ];
            })->values()->all();

            $participantsPagination = [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'links' => $paginator->linkCollection()->toArray(),
            ];
        } else {
            $allTeams = Team::query()
                ->where('event_id', $event->id)
                ->with(['latestPayment'])
                ->withCount([
                    'players',
                    'players as passed_players_count' => fn ($q) => $q->where('screening_status', 'passed'),
                    'players as submitted_players_count' => fn ($q) => $q->where('screening_status', 'submitted'),
                    'players as rejected_players_count' => fn ($q) => $q->where('screening_status', 'rejected'),
                ])
                ->latest('id')
                ->get();

            $summary = [
                'total' => $allTeams->count(),
                'paid' => $allTeams->whereIn('status', ['active', 'locked_roster'])->count(),
                'all_passed' => $allTeams->where('screening_status', 'all_passed')->count(),
                'locked_roster' => $allTeams->where('status', 'locked_roster')->count(),
                'groups_count' => $event->groups()->count(),
                'matches_count' => $event->matches()->count(),
                'completed_matches_count' => $event->matches()->where('status', 'completed')->count(),
            ];

            $teams = $allTeams->map(fn (Team $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'origin_association' => $t->origin_association,
                'manager_name' => $t->manager_name,
                'manager_whatsapp' => $t->manager_whatsapp,
                'status' => $t->status,
                'screening_status' => $t->screening_status,
                'players_count' => (int) ($t->players_count ?? 0),
                'passed_players_count' => (int) ($t->passed_players_count ?? 0),
                'submitted_players_count' => (int) ($t->submitted_players_count ?? 0),
                'rejected_players_count' => (int) ($t->rejected_players_count ?? 0),
                'is_paid' => $t->latestPayment?->status === 'paid' || in_array($t->status, ['active', 'locked_roster'], true),
                'logo_url' => $t->logo_path ? Storage::disk('public')->url($t->logo_path) : null,
            ])->values();
        }

        $eventData['total_registrants'] = (int) ($summary['total'] ?? 0);

        return Inertia::render('Admin/Events/Show', [
            'event' => $eventData,
            'summary' => $summary,
            'positionBreakdown' => $positionBreakdown,
            'sessions' => $sessions,
            'stages' => $stages,
            'participants' => $participants,
            'participantsPagination' => $participantsPagination,
            'participantFilters' => $participantFilters,
            'teams' => $teams,
        ]);
    }

    public function resyncSlots(QuotaExpirationService $quotaExpiration): RedirectResponse
    {
        $this->authorize('viewAny', Event::class);

        $expiredCount = $quotaExpiration->sweepAllEvents();

        Event::query()
            ->withOccupiedSlotsCount()
            ->get()
            ->each(fn (Event $event) => $event->syncQuotaStatus());

        if ($expiredCount > 0) {
            return back()->with('success', "Sinkronisasi selesai. Berhasil melepas {$expiredCount} slot kedaluwarsa & memperbarui status kuota event.");
        }

        return back()->with('info', 'Sinkronisasi selesai. Seluruh slot tim masih aktif atau telah lunas.');
    }

    public function resyncEventSlots(Event $event, QuotaExpirationService $quotaExpiration): RedirectResponse
    {
        $this->authorize('view', $event);

        $expiredCount = DB::transaction(function () use ($event, $quotaExpiration) {
            $lockedEvent = Event::query()->whereKey($event->id)->lockForUpdate()->first();

            return $lockedEvent ? $quotaExpiration->sweepExpiredForEvent($lockedEvent) : 0;
        });

        if ($expiredCount > 0) {
            return back()->with('success', "Sinkronisasi berhasil: {$expiredCount} slot kedaluwarsa pada event {$event->name} telah dilepas.");
        }

        return back()->with('info', "Kapasitas slot event {$event->name} sudah sesuai. Tidak ada pendaftaran kedaluwarsa.");
    }

    public function create(\Illuminate\Http\Request $request): Response
    {
        $this->authorize('create', Event::class);

        $initialParticipantType = $request->query('participant_type');
        if (! in_array($initialParticipantType, ['team', 'individual'], true)) {
            $initialParticipantType = 'team';
        }

        return Inertia::render('Admin/Events/Form', [
            'event' => null,
            'initialParticipantType' => $initialParticipantType,
            'formats' => Event::FORMATS,
            'matchFormats' => Event::MATCH_FORMATS,
            'eventTypes' => Event::EVENT_TYPES,
            'participantTypes' => Event::PARTICIPANT_TYPES,
            'quotaTypes' => Event::QUOTA_TYPES,
            'genderRestrictions' => Event::GENDER_RESTRICTIONS,
            'emergencyContactModes' => Event::EMERGENCY_CONTACT_MODES,
            'defaultFormPresets' => Event::DEFAULT_FORM_PRESETS,
            'statuses' => Event::STATUSES,
            'documentTypes' => Event::DOCUMENT_TYPES,
            'tncVersions' => $this->tncVersionOptions($initialParticipantType),
        ]);
    }

    public function store(StoreEventRequest $request): RedirectResponse
    {
        $this->authorize('create', Event::class);
        $validated = $request->validated();

        $baseSlug = Str::slug($validated['name']);
        $slug = $baseSlug;
        $counter = 2;
        while (Event::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $banner = $request->hasFile('banner_file')
            ? $this->imageOptimization->storeWithOptimizedVariant($request->file('banner_file'), 'events/banners', 'public', 1600, 85)
            : null;

        $pdfPath = $request->hasFile('regulation_pdf')
            ? $request->file('regulation_pdf')->store('events/regulations', 'public')
            : null;

        $positionCaps = null;
        if (($validated['participant_type'] ?? 'team') === 'individual' && ! empty($validated['position_quota_caps']) && is_array($validated['position_quota_caps'])) {
            $filtered = [];
            foreach ($validated['position_quota_caps'] as $pos => $cap) {
                if ($cap !== null && $cap !== '' && is_numeric($cap) && (int) $cap > 0) {
                    $filtered[strtoupper($pos)] = (int) $cap;
                }
            }
            if (! empty($filtered)) {
                $positionCaps = $filtered;
            }
        }

        $event = Event::create([
            'name' => trim($validated['name']),
            'slug' => $slug,
            'banner_path' => $banner['original_path'] ?? null,
            'banner_optimized_path' => $banner['optimized_path'] ?? null,
            'short_description' => $this->sanitizeDescription($validated['short_description'] ?? null),
            'venue_name' => trim($validated['venue_name']),
            'venue_maps_url' => ! empty($validated['venue_maps_url']) ? trim($validated['venue_maps_url']) : null,
            'city' => trim($validated['city']),
            'event_type' => $validated['event_type'] ?? 'tournament',
            'participant_type' => $validated['participant_type'] ?? 'team',
            'quota_type' => $validated['quota_type'] ?? 'fixed',
            'max_participants' => ! empty($validated['max_participants']) ? (int) $validated['max_participants'] : null,
            'position_quota_caps' => $positionCaps,
            'form_presets' => Event::normalizeFormPresetsArray($validated['form_presets'] ?? Event::DEFAULT_FORM_PRESETS),
            'emergency_contact_mode' => $validated['emergency_contact_mode'] ?? 'required',
            'custom_fields_schema' => $validated['custom_fields_schema'] ?? null,
            'format' => $validated['format'],
            'match_format' => $validated['match_format'] ?? '11_vs_11',
            'starting_players_count' => (int) ($validated['starting_players_count'] ?? (Event::MATCH_FORMATS[$validated['match_format'] ?? '11_vs_11']['starting_count'] ?? 11)),
            'dsp_cutoff_minutes' => (int) ($validated['dsp_cutoff_minutes'] ?? 30),
            'age_category' => trim($validated['age_category']),
            'gender_restriction' => $validated['gender_restriction'] ?? 'all',
            'min_birth_date' => $validated['min_birth_date'] ?? null,
            'max_birth_date' => $validated['max_birth_date'] ?? null,
            'min_players_per_team' => (int) $validated['min_players_per_team'],
            'max_players_per_team' => (int) $validated['max_players_per_team'],
            'min_gk_per_team' => (int) ($validated['min_gk_per_team'] ?? 2),
            'max_officials_per_team' => (int) $validated['max_officials_per_team'],
            'show_coach_license' => (bool) ($validated['show_coach_license'] ?? true),
            'require_coach_license' => (bool) (($validated['show_coach_license'] ?? true) && ($validated['require_coach_license'] ?? false)),
            'required_documents' => array_values($validated['required_documents']),
            'max_teams' => ! empty($validated['max_teams']) ? (int) $validated['max_teams'] : null,
            'registration_fee' => $validated['registration_fee'],
            'prize_info' => $validated['prize_info'] ?? null,
            'lock_roster_until_paid' => (bool) $validated['lock_roster_until_paid'],
            'payment_deadline_hours' => (int) $validated['payment_deadline_hours'],
            'reupload_grace_hours' => (int) $validated['reupload_grace_hours'],
            'registration_open_at' => $validated['registration_open_at'] ?? null,
            'registration_close_at' => $validated['registration_close_at'] ?? null,
            'match_start_date' => $validated['match_start_date'] ?? null,
            'match_end_date' => $validated['match_end_date'] ?? null,
            'regulation_pdf_path' => $pdfPath,
            'contact_person' => $validated['contact_person'] ?? null,
            'contact_whatsapp' => $validated['contact_whatsapp'] ?? null,
            'tnc_version_id' => $this->resolveSelectedTncVersionId(
                $validated,
                null,
                $validated['participant_type'] ?? 'team',
                $validated['event_type'] ?? 'tournament',
                $request->user()?->id
            ),
            'status' => $validated['status'],
        ]);

        if (($event->participant_type ?? 'team') === 'individual') {
            $this->syncIndividualStages($event, $validated['stages'] ?? [], true, $request->has('stages'));
        }

        $unitMsg = ($event->participant_type ?? 'team') === 'individual'
            ? (($event->quota_type ?? 'fixed') === 'unlimited' ? 'kuota tanpa batas' : "kuota {$event->max_participants} peserta")
            : (($event->quota_type ?? 'fixed') === 'unlimited' ? 'kuota tim tanpa batas' : "kuota maksimal {$event->max_teams} tim");

        return redirect()->route('admin.events.index')
            ->with('success', "Event {$event->name} ({$unitMsg}) berhasil dibuat.");
    }

    public function edit(Event $event): Response
    {
        $this->authorize('update', $event);
        $event->loadCount([
            'teams as occupied_slots_count' => fn ($q) => $q->occupyingQuotaAt(now()),
        ]);
        $stages = ($event->participant_type ?? 'team') === 'individual'
            ? $event->auditionStages()
                ->orderBy('stage_number')
                ->get()
                ->map(fn (AuditionStage $st) => [
                    'id' => $st->id,
                    'stage_number' => $st->stage_number,
                    'stage_name' => $st->stage_name,
                    'stage_date' => $st->stage_date?->toDateString(),
                    'start_time' => $st->start_time ? substr((string) $st->start_time, 0, 5) : '08:00',
                    'end_time' => $st->end_time ? substr((string) $st->end_time, 0, 5) : '17:00',
                    'venue_name' => $st->venue_name ?: $event->venue_name,
                    'target_quota' => $st->target_quota,
                    'is_active' => (bool) $st->is_active,
                    'instructions' => $st->instructions ?: '',
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('Admin/Events/Form', [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
                'slug' => $event->slug,
                'short_description' => $event->short_description,
                'venue_name' => $event->venue_name,
                'venue_maps_url' => $event->venue_maps_url,
                'city' => $event->city,
                'event_type' => $event->event_type ?? 'tournament',
                'participant_type' => $event->participant_type ?? 'team',
                'quota_type' => $event->quota_type ?? 'fixed',
                'max_participants' => $event->max_participants,
                'position_quota_caps' => $event->position_quota_caps ?? ['GK' => null, 'CB' => null, 'FB' => null, 'MF' => null, 'FW' => null],
                'form_presets' => $event->normalizedFormPresets(),
                'emergency_contact_mode' => $event->effectiveEmergencyContactMode(),
                'custom_fields_schema' => $event->custom_fields_schema ?? [],
                'format' => $event->format,
                'match_format' => $event->match_format ?? '11_vs_11',
                'starting_players_count' => (int) ($event->starting_players_count ?? 11),
                'dsp_cutoff_minutes' => (int) ($event->dsp_cutoff_minutes ?? 30),
                'age_category' => $event->age_category,
                'gender_restriction' => $event->effectiveGenderRestriction(),
                'min_birth_date' => $event->min_birth_date?->toDateString(),
                'max_birth_date' => $event->max_birth_date?->toDateString(),
                'min_players_per_team' => $event->min_players_per_team,
                'max_players_per_team' => $event->max_players_per_team,
                'min_gk_per_team' => (int) ($event->min_gk_per_team ?? 2),
                'max_officials_per_team' => $event->max_officials_per_team,
                'show_coach_license' => (bool) ($event->show_coach_license ?? true),
                'require_coach_license' => (bool) (($event->show_coach_license ?? true) && ($event->require_coach_license ?? false)),
                'required_documents' => $event->required_documents ?? [],
                'max_teams' => $event->max_teams,
                'occupied_slots' => $event->occupiedSlotsCount(),
                'registration_fee' => (float) $event->registration_fee,
                'prize_info' => $event->prize_info,
                'lock_roster_until_paid' => $event->lock_roster_until_paid,
                'payment_deadline_hours' => $event->payment_deadline_hours,
                'reupload_grace_hours' => $event->reupload_grace_hours,
                'registration_open_at' => $event->registration_open_at?->format('Y-m-d\TH:i'),
                'registration_close_at' => $event->registration_close_at?->format('Y-m-d\TH:i'),
                'match_start_date' => $event->match_start_date?->toDateString(),
                'match_end_date' => $event->match_end_date?->toDateString(),
                'contact_person' => $event->contact_person,
                'contact_whatsapp' => $event->contact_whatsapp,
                'tnc_version_id' => $event->tnc_version_id ?: $event->resolveTncVersion()->id,
                'status' => $event->status,
                'banner_url' => $event->banner_path ? Storage::disk('public')->url($event->banner_path) : null,
                'regulation_pdf_url' => $event->regulation_pdf_path ? Storage::disk('public')->url($event->regulation_pdf_path) : null,
                'stages' => $stages,
            ],
            'formats' => Event::FORMATS,
            'matchFormats' => Event::MATCH_FORMATS,
            'eventTypes' => Event::EVENT_TYPES,
            'participantTypes' => Event::PARTICIPANT_TYPES,
            'quotaTypes' => Event::QUOTA_TYPES,
            'genderRestrictions' => Event::GENDER_RESTRICTIONS,
            'emergencyContactModes' => Event::EMERGENCY_CONTACT_MODES,
            'defaultFormPresets' => Event::DEFAULT_FORM_PRESETS,
            'statuses' => Event::STATUSES,
            'documentTypes' => Event::DOCUMENT_TYPES,
            'tncVersions' => $this->tncVersionOptions($event->participant_type ?? 'team', $event->event_type),
        ]);
    }

    public function update(UpdateEventRequest $request, Event $event): RedirectResponse
    {
        $this->authorize('update', $event);
        $validated = $request->validated();

        DB::transaction(function () use ($event, $validated, $request) {
            $lockedEvent = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $occupied = $lockedEvent->teams()->occupyingQuotaAt(now())->count();

            $quotaType = $validated['quota_type'] ?? $lockedEvent->quota_type ?? 'fixed';
            if ($quotaType === 'fixed' && ! empty($validated['max_teams']) && (int) $validated['max_teams'] < $occupied) {
                throw ValidationException::withMessages([
                    'max_teams' => "Kuota maksimal tidak boleh dikurangi di bawah jumlah tim yang saat ini sedang memegang slot ({$occupied} tim).",
                ]);
            }

            $participantType = $validated['participant_type'] ?? $lockedEvent->participant_type ?? 'team';
            $positionCaps = null;
            if ($participantType === 'individual') {
                if (array_key_exists('position_quota_caps', $validated) && is_array($validated['position_quota_caps'])) {
                    $filtered = [];
                    foreach ($validated['position_quota_caps'] as $pos => $cap) {
                        if ($cap !== null && $cap !== '' && is_numeric($cap) && (int) $cap > 0) {
                            $filtered[strtoupper($pos)] = (int) $cap;
                        }
                    }
                    if (! empty($filtered)) {
                        $positionCaps = $filtered;
                    }
                } else {
                    $positionCaps = $lockedEvent->position_quota_caps;
                }
            }

            $updates = [
                'name' => trim($validated['name']),
                'short_description' => $this->sanitizeDescription($validated['short_description'] ?? null),
                'venue_name' => trim($validated['venue_name']),
                'venue_maps_url' => ! empty($validated['venue_maps_url']) ? trim($validated['venue_maps_url']) : null,
                'city' => trim($validated['city']),
                'event_type' => $validated['event_type'] ?? $lockedEvent->event_type ?? 'tournament',
                'participant_type' => $participantType,
                'quota_type' => $validated['quota_type'] ?? $lockedEvent->quota_type ?? 'fixed',
                'max_participants' => ! empty($validated['max_participants']) ? (int) $validated['max_participants'] : null,
                'position_quota_caps' => $positionCaps,
                'form_presets' => Event::normalizeFormPresetsArray($validated['form_presets'] ?? $lockedEvent->form_presets ?? Event::DEFAULT_FORM_PRESETS),
                'emergency_contact_mode' => $validated['emergency_contact_mode'] ?? $lockedEvent->effectiveEmergencyContactMode(),
                'custom_fields_schema' => $validated['custom_fields_schema'] ?? $lockedEvent->custom_fields_schema,
                'format' => $validated['format'],
                'match_format' => $validated['match_format'] ?? $lockedEvent->match_format ?? '11_vs_11',
                'starting_players_count' => (int) ($validated['starting_players_count'] ?? $lockedEvent->starting_players_count ?? (Event::MATCH_FORMATS[$validated['match_format'] ?? '11_vs_11']['starting_count'] ?? 11)),
                'dsp_cutoff_minutes' => (int) ($validated['dsp_cutoff_minutes'] ?? $lockedEvent->dsp_cutoff_minutes ?? 30),
                'age_category' => trim($validated['age_category']),
                'gender_restriction' => $validated['gender_restriction'] ?? $lockedEvent->effectiveGenderRestriction(),
                'min_birth_date' => $validated['min_birth_date'] ?? null,
                'max_birth_date' => $validated['max_birth_date'] ?? null,
                'min_players_per_team' => (int) ($validated['min_players_per_team'] ?? $lockedEvent->min_players_per_team ?? 1),
                'max_players_per_team' => (int) ($validated['max_players_per_team'] ?? $lockedEvent->max_players_per_team ?? 1),
                'min_gk_per_team' => (int) ($validated['min_gk_per_team'] ?? $lockedEvent->min_gk_per_team ?? 1),
                'max_officials_per_team' => (int) ($validated['max_officials_per_team'] ?? $lockedEvent->max_officials_per_team ?? 1),
                'show_coach_license' => (bool) ($validated['show_coach_license'] ?? $lockedEvent->show_coach_license ?? true),
                'require_coach_license' => (bool) (($validated['show_coach_license'] ?? $lockedEvent->show_coach_license ?? true) && ($validated['require_coach_license'] ?? $lockedEvent->require_coach_license ?? false)),
                'required_documents' => array_values($validated['required_documents'] ?? []),
                'max_teams' => ! empty($validated['max_teams']) ? (int) $validated['max_teams'] : null,
                'registration_fee' => $validated['registration_fee'] ?? 0,
                'prize_info' => $validated['prize_info'] ?? null,
                'lock_roster_until_paid' => (bool) ($validated['lock_roster_until_paid'] ?? true),
                'payment_deadline_hours' => (int) $validated['payment_deadline_hours'],
                'reupload_grace_hours' => (int) $validated['reupload_grace_hours'],
                'registration_open_at' => $validated['registration_open_at'] ?? null,
                'registration_close_at' => $validated['registration_close_at'] ?? null,
                'match_start_date' => $validated['match_start_date'] ?? null,
                'match_end_date' => $validated['match_end_date'] ?? null,
                'contact_person' => $validated['contact_person'] ?? null,
                'contact_whatsapp' => $validated['contact_whatsapp'] ?? null,
                'status' => $validated['status'],
            ];

            if ($request->hasFile('banner_file')) {
                $newBanner = $this->imageOptimization->storeWithOptimizedVariant($request->file('banner_file'), 'events/banners', 'public', 1600, 85);
                if ($lockedEvent->banner_path) {
                    Storage::disk('public')->delete($lockedEvent->banner_path);
                }
                if ($lockedEvent->banner_optimized_path && $lockedEvent->banner_optimized_path !== $lockedEvent->banner_path) {
                    Storage::disk('public')->delete($lockedEvent->banner_optimized_path);
                }
                $updates['banner_path'] = $newBanner['original_path'];
                $updates['banner_optimized_path'] = $newBanner['optimized_path'];
            }

            if ($request->hasFile('regulation_pdf')) {
                $newPdf = $request->file('regulation_pdf')->store('events/regulations', 'public');
                if ($lockedEvent->regulation_pdf_path) {
                    Storage::disk('public')->delete($lockedEvent->regulation_pdf_path);
                }
                $updates['regulation_pdf_path'] = $newPdf;
            }

            if ($request->has('tnc_version_id') || ($validated['tnc_mode'] ?? 'existing') === 'new') {
                $updates['tnc_version_id'] = $this->resolveSelectedTncVersionId(
                    $validated,
                    $lockedEvent,
                    $participantType,
                    $validated['event_type'] ?? $lockedEvent->event_type,
                    $request->user()?->id
                );
            }

            $lockedEvent->update($updates);
            $lockedEvent->syncQuotaStatus($occupied);

            if ($participantType === 'individual' && $request->has('stages')) {
                $this->syncIndividualStages($lockedEvent, $validated['stages'] ?? [], false, true);
            }
        });

        return redirect()->route('admin.events.index')
            ->with('success', 'Pengaturan event dan kuota peserta berhasil diperbarui.');
    }

    /**
     * Duplikasi konfigurasi event (termasuk tahapan audisi dan sesi) menjadi Draft baru.
     */
    public function duplicate(Request $request, Event $event): RedirectResponse
    {
        $this->authorize('create', Event::class);

        $clonedEvent = DB::transaction(function () use ($event) {
            $baseName = $event->name . ' (Salinan)';
            $baseSlug = Str::slug($baseName);
            $slug = $baseSlug;
            $counter = 1;

            while (Event::withTrashed()->where('slug', $slug)->exists()) {
                $counter++;
                $slug = $baseSlug . '-' . $counter;
            }

            $copy = $event->replicate([
                'slug',
                'status',
                'is_group_locked',
                'certificates_released',
                'deleted_at',
            ]);
            $copy->name = $baseName;
            $copy->slug = $slug;
            $copy->status = 'draft';
            $copy->is_group_locked = false;
            $copy->certificates_released = false;

            if ($event->banner_path && Storage::disk('public')->exists($event->banner_path)) {
                $ext = pathinfo($event->banner_path, PATHINFO_EXTENSION) ?: 'jpg';
                $newBannerPath = 'events/banners/' . Str::uuid() . '.' . $ext;
                Storage::disk('public')->copy($event->banner_path, $newBannerPath);
                $copy->banner_path = $newBannerPath;
            }

            if ($event->banner_optimized_path && $event->banner_optimized_path !== $event->banner_path && Storage::disk('public')->exists($event->banner_optimized_path)) {
                $ext = pathinfo($event->banner_optimized_path, PATHINFO_EXTENSION) ?: 'webp';
                $newOptPath = 'events/banners/' . Str::uuid() . '.' . $ext;
                Storage::disk('public')->copy($event->banner_optimized_path, $newOptPath);
                $copy->banner_optimized_path = $newOptPath;
            } elseif ($event->banner_optimized_path === $event->banner_path && ! empty($copy->banner_path)) {
                $copy->banner_optimized_path = $copy->banner_path;
            }

            if ($event->regulation_pdf_path && Storage::disk('public')->exists($event->regulation_pdf_path)) {
                $newPdfPath = 'events/regulations/' . Str::uuid() . '.pdf';
                Storage::disk('public')->copy($event->regulation_pdf_path, $newPdfPath);
                $copy->regulation_pdf_path = $newPdfPath;
            }

            $copy->save();

            foreach ($event->auditionStages()->orderBy('stage_number')->get() as $stage) {
                $copy->auditionStages()->create([
                    'stage_number' => $stage->stage_number,
                    'stage_name' => $stage->stage_name,
                    'stage_date' => $stage->stage_date,
                    'start_time' => $stage->start_time,
                    'end_time' => $stage->end_time,
                    'venue_name' => $stage->venue_name,
                    'target_quota' => $stage->target_quota,
                    'is_active' => $stage->is_active,
                    'is_completed' => false,
                    'instructions' => $stage->instructions,
                ]);
            }

            foreach ($event->eventSessions()->orderBy('session_date')->orderBy('start_time')->get() as $session) {
                $copy->eventSessions()->create([
                    'session_name' => $session->session_name,
                    'session_date' => $session->session_date,
                    'start_time' => $session->start_time,
                    'end_time' => $session->end_time,
                    'quota' => $session->quota,
                    'occupied_slots' => 0,
                    'notes' => $session->notes,
                ]);
            }

            return $copy;
        });

        return redirect()->route('admin.events.edit', ['event' => $clonedEvent->id])
            ->with('success', "Event \"{$clonedEvent->name}\" berhasil diduplikasi sebagai Draft. Silakan sesuaikan tanggal dan konfigurasi.");
    }

    /**
     * Hapus event (soft delete) khusus untuk event yang belum memiliki pendaftar.
     */
    public function destroy(Request $request, Event $event): RedirectResponse
    {
        $this->authorize('delete', $event);

        $teamCount = $event->teams()->count();
        $participantCount = $event->auditionParticipants()->count();

        if ($teamCount > 0 || $participantCount > 0 || $event->occupiedSlotsCount() > 0) {
            return back()->with('error', "Event \"{$event->name}\" tidak dapat dihapus karena sudah memiliki pendaftar. Ubah status menjadi Batal (Cancelled) atau Selesai (Completed).");
        }

        $eventName = $event->name;
        $event->delete();

        return redirect()->route('admin.events.index')
            ->with('success', "Draft event \"{$eventName}\" berhasil dihapus.");
    }

    /**
     * Ekspor rekap peserta perorangan/audisi & riwayat presensi gerbang ke format CSV (UTF-8 BOM).
     */
    public function exportParticipantsCsv(Request $request, Event $event): StreamedResponse
    {
        $this->authorize('view', $event);

        $participants = AuditionParticipant::query()
            ->where('event_id', $event->id)
            ->with([
                'user:id,name,email,phone',
                'eventSession:id,session_name',
                'latestPayment',
                'attendances.stage',
            ])
            ->orderBy('registration_number')
            ->orderBy('id')
            ->get();

        $filename = 'rekap-peserta-' . $event->slug . '-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($participants) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'No',
                'No. Registrasi',
                'No. Bib',
                'Nama Lengkap',
                'Panggilan',
                'NIK',
                'Tanggal Lahir',
                'Gender',
                'Posisi Utama',
                'Posisi Kedua',
                'Kaki Dominan',
                'Tinggi (cm)',
                'Berat (kg)',
                'SSB / Klub Asal',
                'Ukuran Jersey',
                'Sesi / Gelombang',
                'Email Akun',
                'WhatsApp Akun',
                'Kontak Darurat',
                'No. HP Darurat',
                'Status Pembayaran',
                'Total Bayar (Rp)',
                'Status Screening',
                'Status Tahapan',
                'Riwayat Presensi Gerbang',
            ]);

            foreach ($participants as $index => $p) {
                $attendanceSummary = $p->attendances
                    ->where('status', 'present')
                    ->map(fn ($att) => trim(($att->stage?->stage_name ?? 'Tahap') . ' (' . ($att->check_in_at?->format('d/m H:i') ?? '-') . ')'))
                    ->implode('; ');

                fputcsv($out, [
                    $index + 1,
                    $p->registration_number ?? '-',
                    $p->bib_number ? '#' . $p->bib_number : '-',
                    $p->full_name,
                    $p->nickname ?? '-',
                    $p->nik ? "'" . $p->nik : '-',
                    $p->birth_date?->format('Y-m-d') ?? '-',
                    $p->gender ?? '-',
                    $p->preferred_position ?? '-',
                    $p->secondary_position ?? '-',
                    $p->dominant_foot ?? '-',
                    $p->height_cm ?? '-',
                    $p->weight_kg ?? '-',
                    $p->current_club_ssb ?? 'Independen',
                    $p->jersey_size ?? '-',
                    $p->eventSession?->session_name ?? 'Utama',
                    $p->user?->email ?? '-',
                    $p->user?->phone ?? '-',
                    $p->emergency_contact_name ?? '-',
                    $p->emergency_contact_phone ? "'" . $p->emergency_contact_phone : '-',
                    $p->latestPayment?->status ?? ($p->status === 'active' || $p->status === 'confirmed' ? 'paid' : 'unpaid'),
                    (float) ($p->latestPayment?->total_amount ?? 0),
                    $p->screeningStatusLabel(),
                    $p->stageStatusLabel(),
                    $attendanceSummary !== '' ? $attendanceSummary : 'Belum Check-in',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Ekspor hasil penilaian & evaluasi Talent Scout ke format CSV (UTF-8 BOM).
     */
    public function exportScoutingCsv(Request $request, Event $event): StreamedResponse
    {
        $this->authorize('view', $event);

        $evaluations = ScoutingEvaluation::query()
            ->whereHas('participant', fn ($q) => $q->where('event_id', $event->id))
            ->with([
                'participant',
                'stage',
                'scout:id,name',
            ])
            ->orderBy('audition_stage_id')
            ->orderBy('audition_participant_id')
            ->get();

        $filename = 'rekap-scouting-' . $event->slug . '-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($evaluations) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'No',
                'Tahap Audisi',
                'No. Registrasi',
                'No. Bib',
                'Nama Peserta',
                'Posisi Utama',
                'SSB / Klub Asal',
                'Status Tahapan Peserta',
                'Nama Scout Penilai',
                'Quick Grade',
                'Rating Bintang',
                'Tag Atribut',
                'Catatan Pelatih',
                'Status Kunci Sesi',
                'Waktu Penilaian',
            ]);

            foreach ($evaluations as $index => $eval) {
                $p = $eval->participant;
                $tags = is_array($eval->tags) ? implode(', ', $eval->tags) : '';

                fputcsv($out, [
                    $index + 1,
                    $eval->stage?->stage_name ?? ('Tahap ' . ($eval->stage?->stage_number ?? '-')),
                    $p?->registration_number ?? '-',
                    $p?->bib_number ? '#' . $p->bib_number : '-',
                    $p?->full_name ?? '-',
                    $p?->preferred_position ?? '-',
                    $p?->current_club_ssb ?? 'Independen',
                    $p ? $p->stageStatusLabel() : '-',
                    $eval->scout?->name ?? 'Scout',
                    $eval->quick_grade ?? '-',
                    $eval->rating_stars ?? '-',
                    $tags !== '' ? $tags : '-',
                    $eval->coach_notes ?? '-',
                    $eval->is_locked ? 'Terkunci' : 'Draft',
                    $eval->updated_at?->format('Y-m-d H:i:s') ?? '-',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function syncIndividualStages(Event $event, array $stagesInput, bool $isCreate, bool $stagesFieldSubmitted): void
    {
        $stages = $stagesInput;

        // Pada pembuatan event baru tanpa input tahap manual, otomatis buatkan jadwal harian dari match_start_date s/d match_end_date
        if ($isCreate && empty($stages)) {
            $start = $event->match_start_date ? Carbon::parse($event->match_start_date) : now()->startOfDay();
            $end = $event->match_end_date ? Carbon::parse($event->match_end_date) : $start->copy();
            if ($end->lt($start)) {
                $end = $start->copy();
            }

            $dayCount = min(14, $start->diffInDays($end) + 1);
            $isClinic = ($event->event_type ?? 'audition') === 'coaching_clinic';

            for ($day = 1; $day <= $dayCount; $day++) {
                $date = $start->copy()->addDays($day - 1)->toDateString();
                $stages[] = [
                    'stage_number' => $day,
                    'stage_name' => $isClinic
                        ? ($dayCount === 1 ? 'Pelaksanaan & Presensi Peserta' : "Hari ke-{$day}: Sesi Pelatihan & Presensi")
                        : ($dayCount === 1 ? 'Pelaksanaan Seleksi & Presensi Gerbang' : "Hari ke-{$day}: Seleksi & Presensi Lapangan"),
                    'stage_date' => $date,
                    'start_time' => '08:00',
                    'end_time' => '17:00',
                    'venue_name' => $event->venue_name,
                    'target_quota' => $event->max_participants,
                    'is_active' => $day === 1,
                    'instructions' => null,
                ];
            }
        }

        if (! $isCreate && ! $stagesFieldSubmitted) {
            return;
        }

        $keptIds = [];
        foreach (array_values($stages) as $index => $row) {
            $payload = [
                'stage_number' => $index + 1,
                'stage_name' => trim((string) ($row['stage_name'] ?? ('Tahap ' . ($index + 1)))),
                'stage_date' => $row['stage_date'],
                'start_time' => ! empty($row['start_time']) ? $row['start_time'] : null,
                'end_time' => ! empty($row['end_time']) ? $row['end_time'] : null,
                'venue_name' => ! empty($row['venue_name']) ? trim((string) $row['venue_name']) : $event->venue_name,
                'target_quota' => ! empty($row['target_quota']) ? (int) $row['target_quota'] : null,
                'is_active' => (bool) ($row['is_active'] ?? ($index === 0)),
                'instructions' => ! empty($row['instructions']) ? trim((string) $row['instructions']) : null,
            ];

            $existing = ! empty($row['id'])
                ? $event->auditionStages()->whereKey((int) $row['id'])->first()
                : null;

            if ($existing) {
                $existing->update($payload);
                $keptIds[] = $existing->id;
            } else {
                $created = $event->auditionStages()->create($payload);
                $keptIds[] = $created->id;
            }
        }

        if (! empty($keptIds)) {
            $event->auditionStages()->whereNotIn('id', $keptIds)->delete();
        } else {
            $event->auditionStages()->delete();
        }
    }

    protected function sanitizeDescription(?string $html): ?string
    {
        return HtmlSanitizer::clean($html);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function tncVersionOptions(string $participantType = 'team', ?string $eventType = null): array
    {
        TncVersion::ensureDefaultsExist();

        return TncVersion::query()
            ->where('is_active', true)
            ->orderBy('title')
            ->orderByDesc('version_number')
            ->get()
            ->map(fn (TncVersion $version) => [
                'id' => $version->id,
                'code' => $version->code,
                'title' => $version->title,
                'scope' => $version->scope,
                'version' => $version->version,
                'summary' => $version->summary,
                'content_html' => TncVersion::formatDisplayHtml($version->content),
                'published_at' => $version->published_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    protected function resolveSelectedTncVersionId(
        array $validated,
        ?Event $existingEvent,
        ?string $participantType,
        ?string $eventType,
        ?int $createdBy
    ): ?int {
        if (($validated['tnc_mode'] ?? 'existing') === 'new' && ! empty($validated['tnc_title']) && ! empty($validated['tnc_content'])) {
            $scope = $participantType === 'individual'
                ? ($eventType === 'coaching_clinic' ? 'coaching_clinic' : 'audition')
                : 'team';

            $created = TncVersion::createNewVersion(
                title: $validated['tnc_title'],
                content: $validated['tnc_content'],
                scope: $scope,
                summary: $validated['tnc_summary'] ?? null,
                code: $validated['tnc_code'] ?? null,
                createdBy: $createdBy,
            );

            return $created->id;
        }

        if (! empty($validated['tnc_version_id'])) {
            return (int) $validated['tnc_version_id'];
        }

        return $existingEvent?->tnc_version_id;
    }

    /**
     * Kirim email blast informasi pendaftaran, regulasi, dan perlengkapan wajib peserta ke antrean (Email Logs).
     */
    public function sendBlastEmail(
        SendEventBlastEmailRequest $request,
        Event $event,
        EmailNotificationService $emailService
    ): RedirectResponse {
        $this->authorize('update', $event);
        $validated = $request->validated();

        $segment = $validated['target_segment'];
        $subject = trim($validated['subject']);
        $additionalInfo = isset($validated['additional_info']) ? trim((string) $validated['additional_info']) : null;
        $checklistItems = collect($validated['checklist_items'] ?? [])
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->values()
            ->all();
        $includeRegulation = (bool) ($validated['include_regulation_link'] ?? true);
        $attachDigitalPass = (bool) ($validated['attach_digital_pass'] ?? false);

        if ($segment === 'test_self') {
            $actor = $request->user();
            if (! $actor?->email) {
                return back()->with('error', 'Akun Anda tidak memiliki alamat email untuk uji coba.');
            }

            $emailService->sendEventAnnouncement(
                event: $event,
                recipientEmail: $actor->email,
                subject: '[UJI COBA] ' . $subject,
                additionalInfo: $additionalInfo,
                checklistItems: $checklistItems,
                includeRegulationLink: $includeRegulation,
                recipientName: $actor->name,
                participantNames: [$event->isIndividual() ? 'Contoh Peserta Uji Coba' : 'Contoh Tim Uji Coba'],
            );

            return back()->with('success', "Email uji coba telah dimasukkan ke antrean untuk {$actor->email}. Cek statusnya di menu Email Logs.");
        }

        $recipients = [];

        if ($event->isIndividual()) {
            $query = AuditionParticipant::query()
                ->where('event_id', $event->id)
                ->with(['user:id,name,email', 'latestPayment'])
                ->where('status', '!=', 'cancelled');

            if ($segment === 'passed') {
                $query->where('screening_status', 'passed');
            }

            $participants = $query->get();

            foreach ($participants as $participant) {
                if ($segment === 'paid' && ! $participant->isPaid()) {
                    continue;
                }
                $email = strtolower(trim((string) $participant->user?->email));
                if (! $email) {
                    continue;
                }
                if (! isset($recipients[$email])) {
                    $recipients[$email] = [
                        'email' => $email,
                        'name' => $participant->user?->name,
                        'team_id' => null,
                        'targets' => [],
                        'participant_ids' => [],
                    ];
                }
                $recipients[$email]['targets'][] = $participant->full_name;
                $recipients[$email]['participant_ids'][] = $participant->id;
            }
        } else {
            $query = Team::query()
                ->where('event_id', $event->id)
                ->with('user:id,name,email')
                ->whereNotIn('status', ['expired', 'cancelled']);

            if ($segment === 'passed') {
                $query->whereIn('screening_status', ['all_passed', 'locked_roster']);
            } elseif ($segment === 'paid') {
                $query->whereIn('status', ['active', 'locked_roster']);
            }

            $teams = $query->get();

            foreach ($teams as $team) {
                $email = strtolower(trim((string) ($team->manager_email ?: $team->user?->email)));
                if (! $email) {
                    continue;
                }
                if (! isset($recipients[$email])) {
                    $recipients[$email] = [
                        'email' => $email,
                        'name' => $team->manager_name ?: $team->user?->name,
                        'team_id' => $team->id,
                        'targets' => [],
                    ];
                }
                $recipients[$email]['targets'][] = $team->name;
            }
        }

        if ($recipients === []) {
            return back()->with('error', 'Tidak ditemukan penerima yang sesuai dengan segmen pilihan Anda pada event ini.');
        }

        $queuedCount = 0;
        $index = 0;
        foreach ($recipients as $recipient) {
            $delaySeconds = $index >= 10 ? ($index - 9) * 2 : null;
            $emailService->sendEventAnnouncement(
                event: $event,
                recipientEmail: $recipient['email'],
                subject: $subject,
                additionalInfo: $additionalInfo,
                checklistItems: $checklistItems,
                includeRegulationLink: $includeRegulation,
                recipientName: $recipient['name'],
                participantNames: array_values(array_unique($recipient['targets'])),
                teamId: $recipient['team_id'],
                delaySeconds: $delaySeconds,
                attachDigitalPass: $attachDigitalPass,
                participantIds: $recipient['participant_ids'] ?? [],
            );
            $queuedCount++;
            $index++;
        }

        AuditLog::record(
            entity: $event,
            action: 'event.blast_email.queued',
            actor: $request->user(),
            metadata: [
                'target_segment' => $segment,
                'recipient_count' => $queuedCount,
                'subject' => $subject,
            ]
        );

        return back()->with('success', "Berhasil memasukkan {$queuedCount} email blast ke antrean background (Email Logs).");
    }
}
