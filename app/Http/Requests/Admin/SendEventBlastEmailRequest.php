<?php

namespace App\Http\Requests\Admin;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendEventBlastEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Event|null $event */
        $event = $this->route('event');

        return $event && ($this->user()?->can('update', $event) ?? false);
    }

    public function rules(): array
    {
        return [
            'target_segment' => ['required', Rule::in(['passed', 'paid', 'all_active', 'test_self'])],
            'subject' => ['required', 'string', 'min:5', 'max:180'],
            'additional_info' => ['nullable', 'string', 'max:5000'],
            'checklist_items' => ['nullable', 'array', 'max:25'],
            'checklist_items.*' => ['nullable', 'string', 'max:200'],
            'include_regulation_link' => ['sometimes', 'boolean'],
            'attach_digital_pass' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'target_segment.required' => 'Pilih target penerima email blast.',
            'target_segment.in' => 'Target penerima email blast tidak valid.',
            'subject.required' => 'Subjek email wajib diisi.',
            'subject.min' => 'Subjek email minimal 5 karakter.',
        ];
    }
}
