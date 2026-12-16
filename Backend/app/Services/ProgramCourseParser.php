<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;

class ProgramCourseParser
{
    /**
     * Parse WordPress programs HTML table(s) into a list of course offerings.
     *
     * Output rows:
     * [
     *   ['code' => 'ENGL 101', 'title' => '...', 'credit_hours' => '7 (6+1+1)',
     *    'contact_hours' => null, 'year' => 1, 'semester' => 1],
     *   ...
     * ]
     *
     * FIX (see analysis): Year headings for some programs (Medicine, Dentistry, Pharm.D,
     * Nursing) are plain <h3>/<h4> tags sitting BETWEEN tables, not inside any table row —
     * e.g. <h4>First Year</h4> followed by a separate <table>. The parser now walks the
     * document in order (headings + tables together) so it can pick up these external year
     * headings as context, in addition to the in-table year/semester headers that Foundation
     * Program and Master of Clinical Pharmacy already used.
     *
     * FIX: Some programs label semesters with Roman numerals ("SEMESTER-I", "SESMESTER-II" —
     * note the typo in the source WordPress content) instead of digits ("Semester 1"). The
     * semester regex now accepts digits, Roman numerals (I-VI), and word forms.
     *
     * FIX: Nursing tables have a 4th "Contact Hours" column (Code | Course Title |
     * Credit Hours | Contact Hours) that neither existing shape (3-cell single, 6-cell
     * paired) accounted for, so every Nursing course row was silently dropped. Added a
     * dedicated 4-cell shape for this layout. Contact Hours is captured as an optional
     * 'contact_hours' output field (null for programs/rows that don't have it).
     *
     * FIX: Nursing never uses the word "semester" at all — its header rows are a single
     * <th colspan="4">Level 1</th> through "Level 8", with year context coming only from
     * external <h4>YEAR N ...</h4> headings between tables. Since every year contains
     * exactly two levels, semester is now derived from Level N when no semester keyword
     * is present: odd level -> semester 1, even level -> semester 2.
     *
     * FIX: Some Dentistry Year 4/5/6 rows merge several original columns into one
     * <td colspan="..."> whose cleaned text ends up wrapped as "N <title text> N" — the
     * same leading/trailing digit, e.g. "1 DIAGNOSIS, TREATMENT PLANNING AND
     * PREVENTION-1 1" or "2 CLINICAL OPERATIVE DENTISTRY-2 1". This is a leftover
     * column-numbering artifact from the source Word document, not real data. Because
     * this polluted title text starts with a digit just like the credit-hours cell does,
     * extractSingle()'s old "credits begins with a digit" heuristic misclassified BOTH
     * remaining cells as credits and never set a title, silently dropping the course
     * title for rows like PDS 401 / CDS 502. Fixed by (1) stripping this known
     * leading/trailing-digit wrapper before classification, and (2) replacing the loose
     * "/^\d/" heuristic with a strict credit-hours-shape match ("N (a+b+c)", optionally
     * with "CR"), so a stray leading digit in a title can never be mistaken for a
     * credit-hours value again. Also normalized non-breaking spaces (\u00A0) to regular
     * spaces in cleanCell(), since \s did not previously match them and left long runs
     * of literal NBSPs inside cell text (which is where this artifact originates).
     */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);

        // Walk headings (h3/h4) and tables together, in document order, so an <h4>Year
        // heading that sits BETWEEN tables is picked up as context for the table that follows it.
        $nodes = $xpath->query('//h3 | //h4 | //table');

        $courses = [];
        $currentYear = null;
        $currentSemester = null;
        // When a header row has two separate cells each naming a different semester
        // (e.g. <th>Semester 1</th><th>Semester 2</th> side by side), track them separately
        // so the two halves of the following 6-cell course rows get the correct semester
        // each, instead of both halves incorrectly sharing one value.
        $semesterLeft = null;
        $semesterRight = null;

        if (!$nodes) {
            return [];
        }

        foreach ($nodes as $node) {
            $tag = strtolower($node->nodeName);

            if ($tag === 'h3' || $tag === 'h4') {
                $headingText = $this->cleanCell($node->textContent);
                $year = $this->extractYearFromHeading($headingText);

                if ($year !== null) {
                    // New year heading found — reset semester, since semester numbering
                    // restarts within each year (Semester 1 / Semester 2 of THAT year).
                    $currentYear = $year;
                    $currentSemester = null;
                    $semesterLeft = null;
                    $semesterRight = null;
                }

                continue;
            }

            // $tag === 'table'
            $rows = $xpath->query('.//tr', $node);

            if (!$rows) {
                continue;
            }

            foreach ($rows as $row) {
                $cells = $xpath->query('.//td|.//th', $row);
                $cellTexts = [];

                if ($cells) {
                    foreach ($cells as $cell) {
                        $cellTexts[] = $this->cleanCell($cell->textContent);
                    }
                }

                // Column-label rows (e.g. "Code | Course Title | Credit Hours" or
                // "Course Code | Course Name | Credit Hours | Contact Hours") are
                // structurally all-<th> rows too, so they must be checked BEFORE the
                // semester/year header-row logic below — otherwise they get misread as a
                // header row with no semester info, which would incorrectly reset the
                // paired semesterLeft/semesterRight values just set by the real header row.
                if ($this->isColumnLabelRow($cellTexts)) {
                    continue;
                }

                if ($this->isHeaderRow($row, $xpath) || $this->isContextRow($cellTexts)) {
                    $previousYear = $currentYear;

                    // Check whether this header row has two distinct cells that each name
                    // a different semester (side-by-side layout) — if so, track them
                    // separately rather than collapsing into one value via extractYearSemester.
                    $pairResult = $this->extractPairedSemesters($cellTexts);

                    if ($pairResult !== null) {
                        [$semesterLeft, $semesterRight] = $pairResult;
                        $currentSemester = null; // ambiguous single value; halves carry the real data
                        // Year may still be present in the same row text (rare, but harmless to check).
                        [$currentYear] = $this->extractYearSemester($cellTexts, $currentYear, $currentSemester);
                    } else {
                        [$currentYear, $currentSemester] = $this->extractYearSemester(
                            $cellTexts,
                            $currentYear,
                            $currentSemester
                        );
                        // Single combined semester header — both halves share it.
                        $semesterLeft = $currentSemester;
                        $semesterRight = $currentSemester;
                    }

                    // A row that only announces a new year with no semester info of its
                    // own (e.g. Pharm.D.'s plain <td colspan="6">Second Year</td>, which is
                    // immediately followed by a separate semester row) should not let a
                    // stale semester value from the previous year leak through in between.
                    if ($currentYear !== null && $currentYear !== $previousYear && $currentSemester === null) {
                        $semesterLeft = null;
                        $semesterRight = null;
                    }

                    continue;
                }

                // Shape A: 6 cells = two courses side-by-side
                if (count($cellTexts) === 6) {
                    $this->extractPair($cellTexts, 0, $currentYear, $semesterLeft ?? $currentSemester, $courses);
                    $this->extractPair($cellTexts, 3, $currentYear, $semesterRight ?? $currentSemester, $courses);
                    continue;
                }

                // Shape C: 4 cells = single course + contact hours column (e.g. Nursing:
                // Code | Course Title | Credit Hours | Contact Hours)
                if (count($cellTexts) === 4) {
                    $course = $this->extractQuad($cellTexts, $currentYear, $currentSemester);
                    if ($course) {
                        $courses[] = $course;
                    }
                    continue;
                }

                // Shape B: 3 cells = single course
                if (count($cellTexts) === 3) {
                    $course = $this->extractSingle($cellTexts, $currentYear, $currentSemester);
                    if ($course) {
                        $courses[] = $course;
                    }
                }
            }
        }

        return $courses;
    }

    private function cleanCell(string $text): string
    {
        $text = html_entity_decode($text);
        // Normalize non-breaking spaces to regular spaces so the whitespace collapse
        // below actually collapses them. \s does not match \u00A0, so without this,
        // cells padded with NBSPs (a common artifact in some Dentistry Year 4/5/6 rows
        // copy-pasted from Word) kept long literal runs of them in the cleaned text.
        $text = str_replace("\xc2\xa0", ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim((string) $text);
    }

    private function isHeaderRow($row, DOMXPath $xpath): bool
    {
        $ths = $xpath->query('.//th', $row);
        $tds = $xpath->query('.//td', $row);

        $thCount = $ths ? $ths->length : 0;
        $tdCount = $tds ? $tds->length : 0;

        // A row made of <th> (header cells) and no <td>
        return $thCount > 0 && $tdCount === 0;
    }

    /**
     * Detects rows that carry year/semester/level context — regardless of whether they're
     * marked up with <th> (the usual case) or plain <td> (Pharm.D.'s Year 2+ semester
     * headers use <td>, unlike its own Year 1). A row is never treated as context if any
     * cell is a real course code, so genuine course-data rows can't be misread this way.
     */
    private function isContextRow(array $cellTexts): bool
    {
        if (empty($cellTexts)) {
            return false;
        }

        foreach ($cellTexts as $cell) {
            if ($this->isCourseCode($cell)) {
                return false;
            }
        }

        $text = strtolower(implode(' ', $cellTexts));

        if (preg_match('/\b(first|second|third|fourth|fifth|sixth)\s+year\b/i', $text)) {
            return true;
        }

        if (preg_match('/\byear\s*[:#]?\s*\d/i', $text)) {
            return true;
        }

        if ($this->extractSemesterNumber($text) !== null) {
            return true;
        }

        if ($this->extractPairedSemesters($cellTexts) !== null) {
            return true;
        }

        if (preg_match('/\blevel\s*\d+/i', $text)) {
            return true;
        }

        return false;
    }

    private function isColumnLabelRow(array $cells): bool
    {
        $joined = strtolower(implode(' ', $cells));
        return str_contains($joined, 'code') && str_contains($joined, 'credit');
    }

    /**
     * Extract a year number from a standalone heading like "First Year", "Second Year",
     * "YEAR 1 Preparatory", "Sixth Year Dentistry", "YEAR 2 NURSING", etc.
     * Returns null if the heading doesn't look like a year heading at all (e.g. it's some
     * other unrelated <h3>/<h4> on the page, such as "Vision" or "Mission").
     */
    private function extractYearFromHeading(string $heading): ?int
    {
        $text = strtolower($heading);

        // Word form: "First Year", "Second Year", ... up to "Sixth Year"
        if (preg_match('/\b(first|second|third|fourth|fifth|sixth)\s+year\b/i', $text, $m)) {
            return $this->wordToNumber($m[1]);
        }

        // Digit form: "Year 1", "YEAR 1 Preparatory", "YEAR 2 NURSING", "Curriculum Year 1", etc.
        if (preg_match('/year\s*[:#]?\s*(\d)/i', $text, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Detects header rows shaped like: <th>Semester 1 (...)</th><th>Semester 2 (...)</th>
     * — i.e. two (or more) separate cells that each independently name a semester, as
     * opposed to a single cell/row naming just one semester. Returns [left, right] semester
     * numbers if exactly two such cells are found, or null if this row doesn't match that
     * shape (falls back to the old single-value behavior in the caller).
     */
    private function extractPairedSemesters(array $cellTexts): ?array
    {
        $found = [];

        foreach ($cellTexts as $cellText) {
            $num = $this->extractSemesterNumber(strtolower($cellText));
            if ($num !== null) {
                $found[] = $num;
            }
        }

        if (count($found) === 2 && $found[0] !== $found[1]) {
            return [$found[0], $found[1]];
        }

        return null;
    }

    private function extractYearSemester(array $cellTexts, ?int $year, ?int $semester): array
    {
        $text = strtolower(implode(' ', $cellTexts));

        if (preg_match('/\b(first|second|third|fourth|fifth|sixth)\s+year\b/i', $text, $m)) {
            $year = $this->wordToNumber($m[1]);
        } elseif (preg_match('/year\s*(one|two|three|four|\d)/i', $text, $m)) {
            $year = $this->wordToNumber($m[1]);
        }

        $semesterMatch = $this->extractSemesterNumber($text);
        if ($semesterMatch !== null) {
            $semester = $semesterMatch;
        } elseif (preg_match('/\blevel\s*(\d+)/i', $text, $m)) {
            // Nursing has no "semester" word anywhere in its tables — header rows read
            // just "Level 1" through "Level 8". Each Year (from the external <h4> heading)
            // contains exactly two Levels, so: odd level -> semester 1, even level -> semester 2.
            $level = (int) $m[1];
            $semester = (($level - 1) % 2) + 1;
        }

        return [$year, $semester];
    }

    /**
     * Matches semester labels in digit form ("Semester 1", "Semester-1"), Roman numeral
     * form ("SEMESTER-I", "SESMESTER-II" — typo preserved in source content), or word form
     * ("Semester One"). Returns null if no semester indicator is present in the text.
     */
    private function extractSemesterNumber(string $text): ?int
    {
        // Digit form: "semester 1", "semester-1", "semester1", "SEMESTER (1) L1"
        // (Dentistry wraps the digit in parentheses, so allow a short run of any
        // non-digit characters between "semester" and the number, not just
        // whitespace/dash.)
        if (preg_match('/se+mester[^\d]{0,6}(\d)/i', $text, $m)) {
            return (int) $m[1];
        }

        // Roman numeral form: "semester-I", "semester II", "SESMESTER-II" (typo tolerant
        // via se+mester above), up to VI to be safe.
        if (preg_match('/se+mester[\s-]*(vi|iv|i{1,3})\b/i', $text, $m)) {
            return $this->romanToInt($m[1]);
        }

        // Word form: "semester one", "semester two"
        if (preg_match('/se+mester\s+(one|two|three|four|five|six)\b/i', $text, $m)) {
            return $this->wordToNumber($m[1]);
        }

        return null;
    }

    private function romanToInt(string $roman): int
    {
        $map = [
            'i' => 1,
            'ii' => 2,
            'iii' => 3,
            'iv' => 4,
            'v' => 5,
            'vi' => 6,
        ];

        $key = strtolower($roman);

        return $map[$key] ?? 0;
    }

    private function wordToNumber(string $word): int
    {
        $map = [
            'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6,
            'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6,
        ];
        $key = strtolower($word);

        if (array_key_exists($key, $map)) {
            return $map[$key];
        }

        return (int) $word;
    }

    private function isCourseCode(string $text): bool
    {
        return (bool) preg_match('/^[A-Z]{2,6}\s?\d{2,4}(-\d{2,4})?$/i', trim($text));
    }

    private function extractPair(array $cells, int $offset, ?int $year, ?int $semester, array &$courses): void
    {
        $code = $cells[$offset] ?? '';
        $title = $cells[$offset + 1] ?? '';
        $credits = $cells[$offset + 2] ?? '';

        if ($code === '' && $title === '') {
            return;
        }

        if (!$this->isCourseCode($code)) {
            return;
        }

        $courses[] = [
            'code' => $code,
            'title' => $title,
            'credit_hours' => $credits !== '' ? $credits : null,
            'contact_hours' => null,
            'year' => $year,
            'semester' => $semester,
        ];
    }

    /**
     * Shape C: [code, title, credit_hours, contact_hours] — Nursing's layout.
     * Cell order is fixed by the source markup rather than pattern-detected.
     */
    private function extractQuad(array $cells, ?int $year, ?int $semester): ?array
    {
        $code = $cells[0] ?? '';
        $title = $cells[1] ?? '';
        $credits = $cells[2] ?? '';
        $contactHours = $cells[3] ?? '';

        if (!$this->isCourseCode($code)) {
            return null;
        }

        return [
            'code' => $code,
            'title' => $title,
            'credit_hours' => $credits !== '' ? $credits : null,
            'contact_hours' => $contactHours !== '' ? $contactHours : null,
            'year' => $year,
            'semester' => $semester,
        ];
    }

    /**
     * Some Dentistry Year 4/5/6 rows merge several original columns into one
     * <td colspan="..."> whose cleaned text ends up wrapped as "N <title text> N" —
     * the same leading and trailing digit, separated from the real title by long runs
     * of (now-normalized) whitespace, e.g.:
     *   "1 DIAGNOSIS, TREATMENT PLANNING AND PREVENTION-1 1"
     *   "2 CLINICAL OPERATIVE DENTISTRY-2 1"
     * This is a leftover column-numbering artifact from the source Word document, not
     * real course data. Strip it so the real title is left behind, and so this cell
     * can't be mistaken for a credit-hours value just because it starts with a digit.
     */
    private function stripNumberWrapperArtifact(string $text): string
    {
        if (preg_match('/^(\d{1,2})\s+(.+?)\s+\d{1,2}$/u', $text, $m)) {
            return trim($m[2]);
        }

        return $text;
    }

    /**
     * Strict check for whether a cell actually looks like a credit-hours value, e.g.
     * "2 (0+0+2)", "3 (1+0+2)", "7 CR (6+1+0)". Used instead of a loose "starts with a
     * digit" check so a title cell that happens to start with a stray digit (see
     * stripNumberWrapperArtifact) is never misclassified as the credit-hours cell.
     */
    private function isCreditHoursValue(string $text): bool
    {
        return (bool) preg_match('/^\d+\s*(?:CR)?\s*\(\s*\d+\s*\+\s*\d+\s*\+\s*\d+\s*\)/i', trim($text));
    }

    private function extractSingle(array $cells, ?int $year, ?int $semester): ?array
    {
        $codeIndex = null;

        foreach ($cells as $i => $cell) {
            if ($this->isCourseCode($cell)) {
                $codeIndex = $i;
                break;
            }
        }

        if ($codeIndex === null) {
            return null;
        }

        $code = $cells[$codeIndex];
        $remaining = array_values(array_filter(
            array_values($cells),
            fn ($_, $i) => $i !== $codeIndex,
            ARRAY_FILTER_USE_BOTH
        ));

        // Strip the known leading/trailing-digit wrapper artifact (see
        // stripNumberWrapperArtifact docblock) before classifying the remaining cells.
        $remaining = array_map([$this, 'stripNumberWrapperArtifact'], $remaining);

        // credits must strictly look like a credit-hours value; title is the other cell
        $credits = null;
        $title = null;

        foreach ($remaining as $cell) {
            if ($this->isCreditHoursValue($cell)) {
                $credits = $cell;
            } else {
                $title = $cell;
            }
        }

        return [
            'code' => $code,
            'title' => $title ?? '',
            'credit_hours' => $credits,
            'contact_hours' => null,
            'year' => $year,
            'semester' => $semester,
        ];
    }
}
