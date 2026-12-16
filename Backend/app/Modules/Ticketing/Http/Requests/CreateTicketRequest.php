<?php

namespace App\Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class CreateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $category = (string) $this->input('category', '');
        $hasCodeColumn = Schema::hasColumn('ticket_categories', 'code');
        $hasPeriodFlagColumn = Schema::hasColumn('ticket_categories', 'has_period_fields');

        $categoryHasPeriodFields = false;
        if ($hasPeriodFlagColumn) {
            $categoryHasPeriodFields = (bool) \App\Modules\Ticketing\Models\TicketCategory::query()
                ->where(function ($q) use ($category, $hasCodeColumn) {
                    if ($hasCodeColumn) {
                        $q->where('code', $category)
                            ->orWhere('name', $category);
                    } else {
                        $q->where('name', $category);
                    }
                })
                ->value('has_period_fields');
        }

        return [
            // Optional: when empty the ticket is titled after its service (see TicketsController).
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'category' => ['required', 'string', 'max:255'],
            'status' => ['sometimes', 'string', 'max:255'],
            // Students don't choose a priority (their tickets are "medium"); staff do.
            'priority' => $this->user()?->isStudent()
                ? ['sometimes', 'nullable', 'string']
                : ['required', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            // Optional: backend can derive department from category approval templates.
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'due_date' => ['sometimes', 'date'],
            'period_start_date' => [
                'nullable',
                'date',
                Rule::requiredIf((bool) $categoryHasPeriodFields),
            ],
            'period_end_date' => [
                'nullable',
                'date',
                Rule::requiredIf((bool) $categoryHasPeriodFields),
                'after_or_equal:period_start_date',
            ],
            // File attachments — each up to 10 MB
            // Staff opening a ticket about a student (ignored for students).
            'studentId' => ['sometimes', 'nullable', 'integer'],
            'attachments' => ['sometimes', 'array', 'max:10'],
            'attachments.*' => [
                'file',
                'mimes:pdf,jpg,jpeg,png,doc,docx',
                'max:10240', // 10 MB in KB
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'attachments.*.mimes' => 'Attachments must be PDF, JPG, PNG, or DOC/DOCX files.',
            'attachments.*.max' => 'Each attachment must be under 10 MB.',
            'attachments.max' => 'You can attach up to 10 files at once.',
        ];
    }

    protected function prepareForValidation(): void
    {
        // Ensure optional status defaults to "open" for students/staff.
        if (!$this->filled('status')) {
            $this->merge(['status' => 'open']);
        }
    }
}
