<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;

/**
 * The college's programs, used to categorise events. Student profiles hold the program as free text
 * from the student export (English or Arabic), so it is matched by keyword here.
 */
class ProgramCatalog
{
    public const GENERAL = 'general';
    public const ALL = [self::GENERAL, 'medicine', 'dentistry', 'pharmacy', 'nursing'];

    /** Program key for free text such as "Doctor of Medicine" / "طب الأسنان"; null when unknown. */
    public function normalize(?string $text): ?string
    {
        $value = mb_strtolower(trim((string) $text));
        if ($value === '') {
            return null;
        }

        // Dentistry first: "طب الأسنان" also contains the word for medicine.
        $keywords = [
            'dentistry' => ['dent', 'أسنان', 'اسنان'],
            'pharmacy' => ['pharm', 'صيدل'],
            'nursing' => ['nurs', 'تمريض'],
            'medicine' => ['medicine', 'mbbs', 'طب'],
        ];

        foreach ($keywords as $program => $words) {
            foreach ($words as $word) {
                if (str_contains($value, $word)) {
                    return $program;
                }
            }
        }

        return null;
    }

    /**
     * Programs whose events this user sees. Null means everything: staff, and students whose program
     * isn't recognised (better to show them too much than to hide events they may need).
     *
     * @return array<int,string>|null
     */
    public function visibleProgramsFor(User $user): ?array
    {
        if (!$user->isStudent()) {
            return null;
        }

        $program = $this->normalize($user->studentProfile()->value('program'));

        return $program ? [self::GENERAL, $program] : null;
    }
}
