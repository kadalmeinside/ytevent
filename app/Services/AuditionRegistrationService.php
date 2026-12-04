<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\AuditionParticipant;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuditionRegistrationService
{
    public function __construct(
        protected ImageOptimizationService $imageOptimization,
        protected InvoiceService $invoiceService
    ) {}

    public function registerAuditionParticipant(
        Event $event,
        array $validated,
        ?UploadedFile $photoFile,
        ?UploadedFile $birthCertFile = null,
        ?UploadedFile $familyCardFile = null,
        ?UploadedFile $additionalDocFile = null,
        ?User $authenticatedUser = null,
        ?string $acceptedIp = null,
        ?string $acceptedUserAgent = null
    ): array {
        return DB::transaction(function () use (
            $event,
            $validated,
            $photoFile,
            $birthCertFile,
            $familyCardFile,
            $additionalDocFile,
            $authenticatedUser,
            $acceptedIp,
            $acceptedUserAgent
        ) {
            /** @var Event $lockedEvent */
            $lockedEvent = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if (! $lockedEvent->canAcceptRegistration()) {
                throw ValidationException::withMessages([
                    'event' => 'Pendaftaran untuk event ini sedang ditutup atau kuota telah terpenuhi.',
                ]);
            }

            $tncVersion = $lockedEvent->resolveTncVersion();

            // Quota Check untuk mode fixed
            if (! $lockedEvent->isUnlimitedQuota() && $lockedEvent->max_participants) {
                $occupied = AuditionParticipant::query()
                    ->where('event_id', $lockedEvent->id)
                    ->whereIn('status', ['pending_payment', 'in_review', 'active'])
                    ->count();

                if ($occupied >= $lockedEvent->max_participants) {
                    $lockedEvent->update(['status' => 'quota_full']);
                    throw ValidationException::withMessages([
                        'quota' => 'Mohon maaf, kuota peserta untuk audisi ini telah penuh.',
                    ]);
                }
            }

            // Session Quota Check (jika memilih gelombang/sesi waktu)
            $sessionId = $validated['event_session_id'] ?? null;
            if ($sessionId) {
                /** @var EventSession|null $session */
                $session = EventSession::query()
                    ->where('id', $sessionId)
                    ->where('event_id', $lockedEvent->id)
                    ->lockForUpdate()
                    ->first();

                if ($session && $session->isFull()) {
                    throw ValidationException::withMessages([
                        'event_session_id' => 'Sesi waktu / gelombang yang dipilih telah penuh. Silakan pilih sesi lainnya.',
                    ]);
                }
            }

            // Position Soft-Cap Check
            $posCaps = $lockedEvent->position_quota_caps;
            $prefPos = $validated['preferred_position'] ?? null;
            if (! empty($posCaps) && ! empty($prefPos)) {
                $cap = null;
                $matchingPositions = [$prefPos];
                $group = null;

                if (isset($posCaps[$prefPos])) {
                    $cap = (int) $posCaps[$prefPos];
                    $group = $prefPos;
                } else {
                    $normalized = strtoupper(trim($prefPos));
                    if (preg_match('/\(([A-Z]{2,3})\)/', $normalized, $matches)) {
                        $normalized = $matches[1];
                    }

                    $group = match ($normalized) {
                        'GK' => 'GK',
                        'CB' => 'CB',
                        'LB', 'RB', 'FB' => 'FB',
                        'DMF', 'CMF', 'AMF', 'MF' => 'MF',
                        'LW', 'RW', 'CF', 'ST', 'FW' => 'FW',
                        default => null,
                    };

                    if ($group && isset($posCaps[$group])) {
                        $cap = (int) $posCaps[$group];
                    }
                }

                if ($group && isset($posCaps[$group])) {
                    $cap = (int) $posCaps[$group];
                    $matchingPositions = match ($group) {
                        'GK' => ['GK', 'Goalkeeper (GK)', 'Penjaga Gawang (Goalkeeper)'],
                        'CB' => ['CB', 'Center Back (CB)', 'Bek Tengah (Center Back)'],
                        'FB' => ['FB', 'LB', 'RB', 'Left Back (LB)', 'Right Back (RB)', 'Bek Kiri (Left Back)', 'Bek Kanan (Right Back)'],
                        'MF' => ['MF', 'DMF', 'CMF', 'AMF', 'Central Midfielder (CMF)', 'Attacking Midfielder (AMF)', 'Defensive Midfielder (DMF)', 'Gelandang Bertahan (Defensive Midfielder)', 'Gelandang Tengah (Central Midfielder)', 'Gelandang Serang (Attacking Midfielder)'],
                        'FW' => ['FW', 'LW', 'RW', 'CF', 'ST', 'Center Forward (CF)', 'Left Winger (LWF)', 'Right Winger (RWF)', 'Second Striker (SS)', 'Penyerang Sayap Kiri (Left Winger)', 'Penyerang Sayap Kanan (Right Winger)', 'Penyerang Tengah / Striker (Center Forward)'],
                        default => [$prefPos],
                    };
                }

                if ($cap !== null && $cap > 0) {
                    $posCount = AuditionParticipant::query()
                        ->where('event_id', $lockedEvent->id)
                        ->where(function ($q) use ($matchingPositions, $prefPos) {
                            $q->whereIn('preferred_position', $matchingPositions)
                              ->orWhere('preferred_position', 'like', "%{$prefPos}%");
                        })
                        ->whereIn('status', ['pending_payment', 'in_review', 'active'])
                        ->count();

                    if ($posCount >= $cap) {
                        throw ValidationException::withMessages([
                            'preferred_position' => "Mohon maaf, kuota untuk posisi {$prefPos} pada audisi ini telah penuh (maks. {$cap} atlet). Anda dapat memilih posisi alternatif.",
                        ]);
                    }
                }
            }

            // Resolve / Create Parent / Guardian User Account
            $user = $authenticatedUser;
            if (! $user) {
                $user = User::firstOrCreate(
                    ['email' => $validated['guardian_email']],
                    [
                        'name' => $validated['guardian_name'],
                        'phone' => $validated['guardian_phone'],
                        'password' => Hash::make($validated['guardian_password']),
                        'is_active' => true,
                    ]
                );

                if (! $user->hasRole('participant_parent') && ! $user->hasRole('team_manager')) {
                    $user->assignRole('participant_parent');
                }
            } else {
                if (! $user->hasRole('participant_parent') && ! $user->hasRole('team_manager')) {
                    $user->assignRole('participant_parent');
                }
            }

            // Resolve source participant for document reuse (when parent registers existing child)
            $sourceParticipant = null;
            if ($authenticatedUser && ! empty($validated['source_participant_id'])) {
                $sourceParticipant = AuditionParticipant::query()
                    ->where('user_id', $authenticatedUser->id)
                    ->find((int) $validated['source_participant_id']);
            }

            // Upload Files
            // Pas Foto (Public Storage dengan WebP/JPEG optimization jika ada)
            $photoPath = $sourceParticipant?->photo_path;
            if ($photoFile) {
                $photoStored = $this->imageOptimization->storeWithOptimizedVariant(
                    $photoFile,
                    'auditions/photos',
                    disk: 'public',
                    maxDimension: 800,
                    quality: 85
                );
                $photoPath = $photoStored['optimized_path'] ?: $photoStored['original_path'];
            }

            // Dokumen Keabsahan (Private Storage)
            $birthCertPath = $sourceParticipant?->birth_certificate_path;
            if ($birthCertFile) {
                $birthCertExt = $birthCertFile->getClientOriginalExtension() ?: 'pdf';
                $birthCertPath = $birthCertFile->storeAs(
                    'auditions/documents/birth_cert',
                    Str::random(40) . '.' . $birthCertExt,
                    'private'
                );
            }

            $familyCardPath = $sourceParticipant?->family_card_path;
            if ($familyCardFile) {
                $familyCardExt = $familyCardFile->getClientOriginalExtension() ?: 'pdf';
                $familyCardPath = $familyCardFile->storeAs(
                    'auditions/documents/family_card',
                    Str::random(40) . '.' . $familyCardExt,
                    'private'
                );
            }

            $additionalDocPath = null;
            if ($additionalDocFile) {
                $addExt = $additionalDocFile->getClientOriginalExtension() ?: 'pdf';
                $additionalDocPath = $additionalDocFile->storeAs(
                    'auditions/documents/additional',
                    Str::random(40) . '.' . $addExt,
                    'private'
                );
            }

            // Generate Registration Number: AUD-{YEAR}-{EVENT_ID_PADDED}-{SEQUENCE_PADDED}
            $year = now()->format('Y');
            $nextSeq = AuditionParticipant::query()->where('event_id', $lockedEvent->id)->count() + 1;
            $regNumber = sprintf('AUD-%s-%03d-%04d', $year, $lockedEvent->id, $nextSeq);

            $deadlineHours = max(1, (int) ($lockedEvent->payment_deadline_hours ?: 24));
            $slotExpiresAt = now()->addHours($deadlineHours);

            $fee = (float) $lockedEvent->registration_fee;
            $status = $fee > 0 ? 'pending_payment' : 'active';

            // Create AuditionParticipant
            /** @var AuditionParticipant $participant */
            $participant = AuditionParticipant::create([
                'event_id' => $lockedEvent->id,
                'user_id' => $user->id,
                'event_session_id' => $sessionId,
                'registration_number' => $regNumber,
                'bib_number' => null, // Diterbitkan setelah lolos screening & lunas
                'full_name' => $validated['full_name'],
                'nickname' => $validated['nickname'] ?? null,
                'nik' => $validated['nik'],
                'birth_date' => $validated['birth_date'],
                'gender' => $validated['gender'],
                'preferred_position' => $validated['preferred_position'] ?? null,
                'secondary_position' => $validated['secondary_position'] ?? null,
                'dominant_foot' => $validated['dominant_foot'] ?? null,
                'height_cm' => isset($validated['height_cm']) ? (int) $validated['height_cm'] : null,
                'weight_kg' => isset($validated['weight_kg']) ? (int) $validated['weight_kg'] : null,
                'current_club_ssb' => $validated['current_club_ssb'] ?? null,
                'playing_experience' => $validated['playing_experience'] ?? null,
                'jersey_size' => $validated['jersey_size'] ?? null,
                'emergency_contact_name' => $validated['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $validated['emergency_contact_phone'] ?? null,
                'emergency_contact_relation' => $validated['emergency_contact_relation'] ?? null,
                'medical_notes' => $validated['medical_notes'] ?? null,
                'custom_answers' => $validated['custom_answers'] ?? null,
                'liability_accepted_at' => now(),
                'accepted_tnc_version_id' => $tncVersion->id,
                'accepted_tnc_version' => $tncVersion->version,
                'accepted_tnc_hash' => $tncVersion->contentHashForEvent($lockedEvent),
                'accepted_ip' => $acceptedIp,
                'accepted_user_agent' => $acceptedUserAgent ? Str::limit($acceptedUserAgent, 500, '') : null,
                'photo_path' => $photoPath,
                'birth_certificate_path' => $birthCertPath,
                'family_card_path' => $familyCardPath,
                'additional_doc_path' => $additionalDocPath,
                'screening_status' => 'submitted',
                'stage_status' => 'registered',
                'status' => $status,
                'slot_reserved_at' => now(),
                'slot_expires_at' => $slotExpiresAt,
            ]);

            // Increment session occupied slots jika ada
            if ($sessionId) {
                EventSession::where('id', $sessionId)->increment('occupied_slots');
            }

            // Terbitkan Invoice / Kwitansi Resmi secara konsisten (termasuk pendaftaran gratis Rp 0)
            $issuedAt = now();
            $isFree = $fee <= 0;
            $invoiceNumber = $this->invoiceService->generateNumber($lockedEvent);

            $payment = Payment::create([
                'invoice_number' => $invoiceNumber,
                'audition_participant_id' => $participant->id,
                'event_id' => $lockedEvent->id,
                'billing_snapshot' => $this->invoiceService->buildSnapshot($lockedEvent, null, $participant, $user),
                'amount' => $fee,
                'gateway_fee' => 0,
                'total_amount' => $fee,
                'method' => $isFree ? 'manual' : null,
                'payment_channel' => $isFree ? 'Pendaftaran Gratis' : null,
                'status' => $isFree ? 'paid' : 'unpaid',
                'expires_at' => $isFree ? null : $slotExpiresAt,
                'issued_at' => $issuedAt,
                'paid_at' => $isFree ? $issuedAt : null,
            ]);

            AuditLog::record(
                entity: $participant,
                action: 'audition.participant.registered',
                actor: $user,
                metadata: [
                    'registration_number' => $regNumber,
                    'fee' => $fee,
                    'invoice_number' => $payment?->invoice_number,
                ]
            );

            return [
                'participant' => $participant,
                'payment' => $payment,
                'user' => $user,
            ];
        });
    }
}
