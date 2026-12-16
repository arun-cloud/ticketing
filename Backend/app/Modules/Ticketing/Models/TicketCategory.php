<?php

namespace App\Modules\Ticketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TicketCategory extends Model
{
    protected $table = 'ticket_categories';

    protected $attributes = ['approval_chain_active' => true];

    protected $casts = ['approval_chain_active' => 'boolean'];

    protected $fillable = [
        'name',
        'name_ar',
        'code',
        'has_period_fields',
        'student_instruction',
        'student_instruction_ar',
        'initiator',
        'initiator_department_id',
        'approval_chain_active',
    ];

    public const INITIATOR_STUDENT = 'student';
    public const INITIATOR_STAFF = 'staff';

    protected static function booted(): void
    {
        static::creating(function (TicketCategory $category): void {
            if (!Schema::hasColumn('ticket_categories', 'code')) {
                return;
            }

            if (!filled($category->code) && filled($category->name)) {
                $category->code = static::nextAvailableCode((string) $category->name);
            }
        });
    }

    private static function nextAvailableCode(string $name): string
    {
        if (!Schema::hasColumn('ticket_categories', 'code')) {
            return (string) $name;
        }

        $base = Str::of($name)->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->value();
        if ($base === '') {
            $base = 'category';
        }

        $candidate = $base;
        $suffix = 2;
        while (static::query()->where('code', $candidate)->exists()) {
            $candidate = $base . '_' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    public function approvalTemplates(): HasMany
    {
        return $this->hasMany(TicketCategoryApprovalTemplate::class, 'category_id')
            ->orderBy('step_order');
    }
}
