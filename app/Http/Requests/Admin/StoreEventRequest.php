<?php

namespace App\Http\Requests\Admin;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Event::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('event_type')) {
            $this->merge(['event_type' => 'tournament']);
        }
        if (! $this->has('participant_type')) {
            $this->merge(['participant_type' => 'team']);
        }
        if (! $this->has('quota_type')) {
            $this->merge(['quota_type' => 'fixed']);
        }
        if (! $this->has('form_presets') || ! is_array($this->input('form_presets')) || empty($this->input('form_presets'))) {
            $this->merge(['form_presets' => Event::DEFAULT_FORM_PRESETS]);
        } else {
            $this->merge([
                'form_presets' => Event::normalizeFormPresetsArray($this->input('form_presets')),
            ]);
        }

        // Jika event individual (Audisi/Seleksi/Clinic), berikan nilai default yang aman untuk parameter teknis skuad tim
        if ($this->input('participant_type') === 'individual') {
            $defaultFormat = match ($this->input('event_type')) {
                'coaching_clinic' => 'coaching_clinic',
                'festival' => 'festival',
                default => 'audition',
            };

            $chosenFormat = $this->input('format');
            if (empty($chosenFormat) || ! in_array($chosenFormat, array_keys(Event::FORMATS), true)) {
                $chosenFormat = $defaultFormat;
            }

            $this->merge([
                'format' => $chosenFormat,
                'match_format' => $this->input('match_format', '11_vs_11'),
                'starting_players_count' => 11,
                'dsp_cutoff_minutes' => 30,
                'min_players_per_team' => 1,
                'max_players_per_team' => 1,
                'min_gk_per_team' => 1,
                'max_officials_per_team' => 1,
                'lock_roster_until_paid' => true,
            ]);
        } else {
            if (! $this->has('match_format')) {
                $this->merge(['match_format' => '11_vs_11']);
            }
            if (! $this->has('starting_players_count')) {
                $format = $this->input('match_format', '11_vs_11');
                $this->merge([
                    'starting_players_count' => Event::MATCH_FORMATS[$format]['starting_count'] ?? 11,
                ]);
            }
            if (! $this->has('dsp_cutoff_minutes')) {
                $this->merge(['dsp_cutoff_minutes' => 30]);
            }
        }
    }

    public function rules(): array
    {
        $isTeam = $this->input('participant_type', 'team') === 'team';

        return [
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'short_description' => ['nullable', 'string', 'max:20000'],
            'venue_name' => ['required', 'string', 'min:3', 'max:160'],
            'venue_maps_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:500'],
            'city' => ['required', 'string', 'min:2', 'max:120'],
            'event_type' => ['sometimes', 'required', Rule::in(array_keys(Event::EVENT_TYPES))],
            'participant_type' => ['sometimes', 'required', Rule::in(array_keys(Event::PARTICIPANT_TYPES))],
            'quota_type' => ['sometimes', 'required', Rule::in(array_keys(Event::QUOTA_TYPES))],
            'max_participants' => [
                Rule::requiredIf(fn () => ($this->input('quota_type', 'fixed') === 'fixed') && ($this->input('participant_type') === 'individual')),
                'nullable',
                'integer',
                'min:2',
                'max:10000',
            ],
            'position_quota_caps' => ['nullable', 'array'],
            'form_presets' => ['nullable', 'array'],
            'form_presets.*' => ['boolean'],
            'emergency_contact_mode' => ['sometimes', 'required', Rule::in(array_keys(Event::EMERGENCY_CONTACT_MODES))],
            'custom_fields_schema' => ['nullable', 'array'],
            'custom_fields_schema.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*$/', 'max:50'],
            'custom_fields_schema.*.label' => ['required', 'string', 'max:160'],
            'custom_fields_schema.*.type' => ['required', Rule::in(['text', 'textarea', 'number', 'select', 'radio', 'url'])],
            'custom_fields_schema.*.options' => ['nullable', 'array'],
            'custom_fields_schema.*.options.*' => ['string', 'max:160'],
            'custom_fields_schema.*.required' => ['sometimes', 'boolean'],
            'format' => ['required', Rule::in(array_keys(Event::FORMATS))],
            'match_format' => ['sometimes', 'required', Rule::in(array_keys(Event::MATCH_FORMATS))],
            'starting_players_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:11'],
            'dsp_cutoff_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:180'],
            'age_category' => ['required', 'string', 'max:32'],
            'gender_restriction' => ['sometimes', 'required', Rule::in(array_keys(Event::GENDER_RESTRICTIONS))],
            'min_birth_date' => ['nullable', 'date'],
            'max_birth_date' => [
                'nullable',
                'date',
                Rule::when($this->filled('min_birth_date'), ['after_or_equal:min_birth_date']),
            ],
            'stages' => ['nullable', 'array', 'max:20'],
            'stages.*.id' => ['nullable', 'integer'],
            'stages.*.stage_number' => ['nullable', 'integer', 'min:1', 'max:30'],
            'stages.*.stage_name' => ['required', 'string', 'max:150'],
            'stages.*.stage_date' => ['required', 'date'],
            'stages.*.start_time' => ['nullable', 'string', 'max:10'],
            'stages.*.end_time' => ['nullable', 'string', 'max:10'],
            'stages.*.venue_name' => ['nullable', 'string', 'max:150'],
            'stages.*.target_quota' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'stages.*.is_active' => ['sometimes', 'boolean'],
            'stages.*.instructions' => ['nullable', 'string', 'max:1000'],
            'min_players_per_team' => [
                Rule::requiredIf(fn () => $isTeam),
                'nullable',
                'integer',
                'min:1',
                'max:50',
            ],
            'max_players_per_team' => [
                Rule::requiredIf(fn () => $isTeam),
                'nullable',
                'integer',
                'max:60',
            ],
            'min_gk_per_team' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'max_officials_per_team' => [
                Rule::requiredIf(fn () => $isTeam),
                'nullable',
                'integer',
                'min:1',
                'max:15',
            ],
            'show_coach_license' => ['sometimes', 'nullable', 'boolean'],
            'require_coach_license' => ['sometimes', 'nullable', 'boolean'],
            'required_documents' => ['required', 'array', 'min:1'],
            'required_documents.*' => ['required', Rule::in(array_keys(Event::DOCUMENT_TYPES))],
            'max_teams' => [
                Rule::requiredIf(fn () => ($this->input('quota_type', 'fixed') === 'fixed') && $isTeam),
                'nullable',
                'integer',
                'min:2',
                'max:512',
            ],
            'registration_fee' => ['required', 'numeric', 'min:0'],
            'prize_info' => ['nullable', 'string', 'max:255'],
            'lock_roster_until_paid' => ['sometimes', 'nullable', 'boolean'],
            'payment_deadline_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'reupload_grace_hours' => ['required', 'integer', 'min:1', 'max:72'],
            'registration_open_at' => ['nullable', 'date'],
            'registration_close_at' => ['nullable', 'date', 'after_or_equal:registration_open_at'],
            'match_start_date' => ['nullable', 'date'],
            'match_end_date' => ['nullable', 'date', 'after_or_equal:match_start_date'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'contact_whatsapp' => ['nullable', 'string', 'max:30'],
            'status' => ['required', Rule::in(array_keys(Event::STATUSES))],
            'tnc_mode' => ['sometimes', 'nullable', Rule::in(['existing', 'new'])],
            'tnc_version_id' => ['nullable', 'integer', 'exists:tnc_versions,id'],
            'tnc_code' => ['nullable', 'string', 'max:64'],
            'tnc_title' => ['required_if:tnc_mode,new', 'nullable', 'string', 'max:180'],
            'tnc_summary' => ['nullable', 'string', 'max:500'],
            'tnc_content' => ['required_if:tnc_mode,new', 'nullable', 'string', 'max:50000'],
            'banner_file' => ['nullable', File::image()->max(5120), 'mimes:png,jpg,jpeg,webp'],
            'regulation_pdf' => ['nullable', File::types(['pdf'])->max(5120)],
        ];
    }

    public function messages(): array
    {
        return [
            'tnc_version_id.exists' => 'Versi Syarat & Ketentuan yang dipilih tidak ditemukan.',
            'tnc_title.required_if' => 'Judul dokumen Syarat & Ketentuan wajib diisi saat membuat versi baru.',
            'tnc_content.required_if' => 'Isi dokumen Syarat & Ketentuan wajib diisi saat membuat versi baru.',
            'name.required' => 'Nama kompetisi wajib diisi.',
            'name.min' => 'Nama kompetisi minimal terdiri dari 3 karakter.',
            'venue_name.required' => 'Lokasi atau nama stadion utama wajib diisi.',
            'city.required' => 'Kota penyelenggaraan wajib diisi.',
            'format.required' => 'Format kompetisi wajib dipilih.',
            'age_category.required' => 'Label kategori usia wajib diisi (contoh: U-15, Senior).',
            'max_birth_date.after_or_equal' => 'Batas tanggal lahir maksimal tidak boleh lebih awal dari tanggal lahir minimal.',
            'min_players_per_team.required' => 'Batas minimal pemain per tim wajib diisi.',
            'max_players_per_team.required' => 'Batas maksimal pemain per tim wajib diisi.',
            'max_players_per_team.gte' => 'Batas maksimal pemain tidak boleh lebih kecil dari batas minimal pemain.',
            'min_gk_per_team.required' => 'Syarat minimal Penjaga Gawang (GK) per tim wajib dipilih.',
            'min_gk_per_team.in' => 'Syarat minimal Penjaga Gawang (GK) per tim harus bernilai 1 atau 2 kiper.',
            'required_documents.required' => 'Pilih minimal satu jenis dokumen kelengkapan wajib untuk pemain.',
            'required_documents.min' => 'Pilih minimal satu jenis dokumen kelengkapan wajib untuk pemain.',
            'max_teams.required' => 'Kuota maksimal tim wajib diisi.',
            'max_teams.min' => 'Kuota maksimal tim wajib berupa angka minimal 2 tim.',
            'registration_fee.required' => 'Biaya pendaftaran wajib diisi (isi 0 jika gratis).',
            'registration_fee.min' => 'Biaya pendaftaran tidak boleh bernilai negatif.',
            'payment_deadline_hours.required' => 'Batas waktu pembayaran reservasi slot wajib diisi (dalam jam).',
            'registration_close_at.after_or_equal' => 'Tanggal tutup pendaftaran harus setelah atau sama dengan tanggal buka pendaftaran.',
            'match_end_date.after_or_equal' => 'Tanggal selesai pertandingan harus setelah atau sama dengan tanggal mulai.',
            'banner_file.mimes' => 'Poster/banner event harus berformat JPG, PNG, atau WebP.',
            'banner_file.max' => 'Ukuran poster/banner tidak boleh melebihi 5 MB.',
            'regulation_pdf.mimes' => 'Berkas regulasi teknis harus berformat PDF.',
            'regulation_pdf.max' => 'Ukuran berkas PDF regulasi maksimal 5 MB.',
        ];
    }
}
