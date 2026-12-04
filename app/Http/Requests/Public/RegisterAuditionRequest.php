<?php

namespace App\Http\Requests\Public;

use App\Models\AuditionParticipant;
use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RegisterAuditionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        /** @var Event $event */
        $event = $this->route('event');
        $isLoggedIn = $this->user() !== null;
        $presets = $event->normalizedFormPresets();
        $genderRestriction = $event->effectiveGenderRestriction();
        $allowedGenders = match ($genderRestriction) {
            'male' => ['male'],
            'female' => ['female'],
            default => ['male', 'female'],
        };
        $emergencyContactMode = $event->effectiveEmergencyContactMode();
        $requiredDocuments = collect($event->required_documents ?? []);
        $extraDocumentsRequired = $requiredDocuments->contains(fn (string $document) => ! in_array($document, ['birth_certificate', 'family_card'], true));

        $sourceParticipant = null;
        if ($isLoggedIn && $this->filled('source_participant_id')) {
            $sourceParticipant = AuditionParticipant::query()
                ->where('user_id', $this->user()->id)
                ->find((int) $this->input('source_participant_id'));
        }

        $rules = [
            'source_participant_id' => ['nullable', 'integer'],
            // Data Atlet Anak
            'full_name' => ['required', 'string', 'max:150'],
            'nickname' => ['nullable', 'string', 'max:50'],
            'nik' => [
                'required',
                'string',
                'size:16',
                'regex:/^[0-9]{16}$/',
                Rule::unique('audition_participants', 'nik')
                    ->where('event_id', $event->id)
                    ->whereNull('deleted_at'),
            ],
            'birth_date' => [
                'required',
                'date',
                function ($attribute, $value, $fail) use ($event) {
                    if ($event->min_birth_date && $value < $event->min_birth_date->toDateString()) {
                        $fail("Tanggal lahir melebihi batas usia maksimal kompetisi (cut-off: {$event->min_birth_date->format('d/m/Y')}).");
                    }
                    if ($event->max_birth_date && $value > $event->max_birth_date->toDateString()) {
                        $fail("Tanggal lahir belum memenuhi batas usia minimal kompetisi (cut-off: {$event->max_birth_date->format('d/m/Y')}).");
                    }
                },
            ],
            'gender' => ['required', Rule::in($allowedGenders)],
            'event_session_id' => [
                'nullable',
                Rule::exists('event_sessions', 'id')->where('event_id', $event->id),
            ],

            // Kontak Darurat & Legal
            'emergency_contact_name' => $emergencyContactMode === 'required'
                ? ['required', 'string', 'max:150']
                : ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => $emergencyContactMode === 'required'
                ? ['required', 'string', 'max:30', 'regex:/^[0-9+\s\-()]{8,30}$/']
                : ($emergencyContactMode === 'optional'
                    ? ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s\-()]{8,30}$/']
                    : ['nullable', 'string', 'max:30']),
            'emergency_contact_relation' => ['nullable', 'string', 'max:50'],
            'medical_notes' => ['nullable', 'string', 'max:1000'],
            'liability_waiver' => ['accepted'],
            'tnc_version_id' => ['nullable', 'integer'],

            // Berkas Unggahan
            'photo' => ! empty($presets['photo']) && empty($sourceParticipant?->photo_path)
                ? ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:3072']
                : ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:3072'],
            'birth_certificate' => [
                $requiredDocuments->contains('birth_certificate') && empty($sourceParticipant?->birth_certificate_path) ? 'required' : 'nullable',
                'file', 'mimes:jpeg,png,jpg,pdf', 'max:4096',
            ],
            'family_card' => [
                $requiredDocuments->contains('family_card') && empty($sourceParticipant?->family_card_path) ? 'required' : 'nullable',
                'file', 'mimes:jpeg,png,jpg,pdf', 'max:4096',
            ],
            'additional_doc' => [
                $extraDocumentsRequired ? 'required' : 'nullable',
                'file', 'mimes:jpeg,png,jpg,pdf', 'max:4096',
            ],

            // Dynamic Custom Answers
            'custom_answers' => ['nullable', 'array'],
        ];

        // Conditional Rules Berdasarkan Form Presets Event
        if (! empty($presets['position'])) {
            $rules['preferred_position'] = ['required', 'string', 'max:32'];
            $rules['secondary_position'] = ['nullable', 'string', 'max:32'];
        } else {
            $rules['preferred_position'] = ['nullable', 'string', 'max:32'];
            $rules['secondary_position'] = ['nullable', 'string', 'max:32'];
        }

        if (! empty($presets['foot_dominance'])) {
            $rules['dominant_foot'] = ['required', 'in:right,left,both'];
        } else {
            $rules['dominant_foot'] = ['nullable', 'in:right,left,both'];
        }

        if (! empty($presets['body_measurements'])) {
            $rules['height_cm'] = ['required', 'integer', 'between:80,230'];
            $rules['weight_kg'] = ['required', 'integer', 'between:20,150'];
        } else {
            $rules['height_cm'] = ['nullable', 'integer', 'between:80,230'];
            $rules['weight_kg'] = ['nullable', 'integer', 'between:20,150'];
        }

        if (! empty($presets['team_origin'])) {
            $rules['current_club_ssb'] = ['required', 'string', 'max:150'];
        } else {
            $rules['current_club_ssb'] = ['nullable', 'string', 'max:150'];
        }

        if (! empty($presets['experience'])) {
            $rules['playing_experience'] = ['nullable', 'string', 'max:2000'];
        }

        if (! empty($presets['jersey_size'])) {
            $rules['jersey_size'] = ['required', 'in:S,M,L,XL,XXL'];
        } else {
            $rules['jersey_size'] = ['nullable', 'in:S,M,L,XL,XXL'];
        }

        // Data Wali jika belum login
        if (! $isLoggedIn) {
            $rules['guardian_name'] = ['required', 'string', 'max:150'];
            $rules['guardian_email'] = ['required', 'string', 'email:rfc', 'max:160', 'unique:users,email'];
            $rules['guardian_phone'] = ['required', 'string', 'max:25', 'regex:/^[0-9+\s\-()]{8,25}$/'];
            $rules['guardian_password'] = ['required', 'string', 'min:8'];
        }

        return $rules;
    }

    public function messages(): array
    {
        /** @var Event|null $event */
        $event = $this->route('event');
        $genderRestriction = $event ? $event->effectiveGenderRestriction() : 'all';
        $genderInMessage = match ($genderRestriction) {
            'male' => 'Event ini khusus untuk peserta Laki-laki (Putra).',
            'female' => 'Event ini khusus untuk peserta Perempuan (Putri).',
            default => 'Jenis kelamin tidak valid.',
        };

        return [
            'full_name.required' => 'Nama lengkap atlet wajib diisi.',
            'nik.required' => 'NIK / KIA 16 digit atlet wajib diisi.',
            'nik.size' => 'NIK / KIA harus tepat berjumlah 16 digit angka.',
            'nik.regex' => 'Format NIK / KIA hanya boleh berisi angka.',
            'nik.unique' => 'NIK / KIA ini telah terdaftar pada event ini.',
            'birth_date.required' => 'Tanggal lahir atlet wajib diisi.',
            'gender.required' => 'Jenis kelamin atlet wajib dipilih.',
            'gender.in' => $genderInMessage,
            'preferred_position.required' => 'Posisi utama bermain wajib dipilih.',
            'dominant_foot.required' => 'Kaki dominan wajib dipilih.',
            'height_cm.required' => 'Tinggi badan wajib diisi.',
            'weight_kg.required' => 'Berat badan wajib diisi.',
            'current_club_ssb.required' => 'Asal SSB / Klub / Sekolah wajib diisi.',
            'jersey_size.required' => 'Ukuran jersey / kaos wajib dipilih.',
            'emergency_contact_name.required' => 'Nama kontak darurat kedua wajib diisi.',
            'emergency_contact_phone.required' => 'Nomor WhatsApp kontak darurat kedua wajib diisi.',
            'liability_waiver.accepted' => 'Anda wajib menyetujui pernyataan bebas tanggung jawab medis dan tata tertib audisi.',
            'photo.required' => 'Pas foto resmi atlet wajib diunggah.',
            'photo.image' => 'Berkas pas foto harus berformat gambar (JPG/PNG).',
            'birth_certificate.required' => 'Dokumen Akta Kelahiran yang dipilih panitia wajib diunggah.',
            'family_card.required' => 'Dokumen Kartu Keluarga (KK) yang dipilih panitia wajib diunggah.',
            'additional_doc.required' => 'Dokumen tambahan yang dipilih panitia wajib diunggah.',
            'guardian_name.required' => 'Nama lengkap orang tua / wali wajib diisi.',
            'guardian_email.required' => 'Alamat email orang tua / wali wajib diisi.',
            'guardian_email.unique' => 'Email ini sudah memiliki akun terdaftar. Silakan masukkan kata sandi akun Anda untuk masuk terlebih dahulu.',
            'guardian_phone.required' => 'Nomor WhatsApp orang tua / wali wajib diisi.',
            'guardian_password.required' => 'Kata sandi akun portal wajib diisi.',
            'guardian_password.min' => 'Kata sandi minimal berjumlah 8 karakter.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                /** @var Event $event */
                $event = $this->route('event');
                $answers = $this->input('custom_answers', []);

                foreach ($event->custom_fields_schema ?? [] as $field) {
                    $key = $field['key'] ?? $field['name'] ?? null;
                    if (! $key) {
                        continue;
                    }

                    $value = $answers[$key] ?? null;
                    if (! empty($field['required']) && ($value === null || $value === '')) {
                        $validator->errors()->add("custom_answers.{$key}", ($field['label'] ?? $key).' wajib diisi.');
                        continue;
                    }

                    if ($value === null || $value === '') {
                        continue;
                    }

                    $type = $field['type'] ?? 'text';
                    if ($type === 'url' && $value !== '' && ! filter_var($value, FILTER_VALIDATE_URL)) {
                        $validator->errors()->add("custom_answers.{$key}", 'Nilai harus berupa URL yang valid.');
                    }
                    if (in_array($type, ['select', 'radio'], true) && $value !== '' && ! in_array($value, $field['options'] ?? [], true)) {
                        $validator->errors()->add("custom_answers.{$key}", 'Pilihan yang dikirim tidak tersedia pada event ini.');
                    }
                }

                if ($this->filled('tnc_version_id')) {
                    $activeTnc = $event->resolveTncVersion();
                    if ((int) $this->input('tnc_version_id') !== $activeTnc->id) {
                        $validator->errors()->add(
                            'liability_waiver',
                            'Dokumen Syarat & Ketentuan / Pernyataan Medis telah diperbarui oleh panitia. Silakan baca dan setujui versi terbaru terlebih dahulu.'
                        );
                    }
                }
            },
        ];
    }
}
