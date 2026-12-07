<?php

namespace App\Services\Seo;

use App\Models\Intake;
use App\Models\Program;
use App\Models\University;

/**
 * The MBBS in China guide: written sections from database/data/mbbs_guide.json, with every number (how many
 * approved universities, the tuition table and its range) filled in from the live catalog so the page stays
 * true as fees change. A tuition the catalog hides from the public is never shown or counted.
 */
class MbbsGuide
{
    /** @return array<string, mixed> */
    public function data(): array
    {
        return cache()->remember('seo.mbbs-guide.v2', now()->addMinutes(30), fn () => $this->build());
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $file = database_path('data/mbbs_guide.json');
        $copy = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        $rows = $this->universities();
        $fees = array_values(array_filter(array_column($rows, 'tuition')));
        sort($fees);
        $n = count($fees);
        $median = $n === 0 ? 0 : ($n % 2 ? $fees[intdiv($n, 2)] : (int) round(($fees[$n / 2 - 1] + $fees[$n / 2]) / 2));
        $tokens = [
            '{count}' => (string) count($rows),
            '{priced}' => (string) $n,
            '{unpriced}' => (string) (count($rows) - $n),
            '{min}' => number_format($fees[0] ?? 0),
            '{max}' => number_format($n ? end($fees) : 0),
            '{median}' => number_format($median),
            '{six_year}' => number_format($median * 6),
            '{lowest}' => (string) (collect($rows)->firstWhere('tuition', $fees[0] ?? -1)['name'] ?? ''),
            '{highest}' => (string) (collect($rows)->firstWhere('tuition', $n ? end($fees) : -1)['name'] ?? ''),
        ];
        $fill = fn (string $text) => strtr($text, $tokens);
        $sections = fn (array $list) => array_map(fn ($s) => array_filter([
            'h' => $fill($s['h']),
            'p' => array_map($fill, $s['p'] ?? []),
            'ul' => array_map($fill, $s['ul'] ?? []),
        ]), $list);

        // With no published tuition at all, the sentences built on the range would read "0 to 0 CNY": leave them out.
        $before = $sections($copy['before'] ?? []);
        if ($n === 0) {
            foreach ($before as &$s) {
                $s['ul'] = array_values(array_filter($s['ul'] ?? [], fn ($i) => ! str_starts_with($i, 'Tuition:')));
            }
            unset($s);
        }

        return [
            'updated' => $copy['updated'] ?? null,
            'intro' => $fill($copy['intro'] ?? ''),
            'before' => $before,
            'fees' => [
                'h' => $copy['fees']['h'] ?? 'MBBS in China fee structure',
                'p' => $n ? array_map($fill, $copy['fees']['p'] ?? []) : [],
                'unpriced' => $n && count($rows) > $n ? $fill($copy['fees']['unpriced'] ?? '') : null,
            ],
            'universities' => $rows,
            'deadlines' => [
                'h' => $copy['deadlines']['h'] ?? 'Application deadlines',
                'p' => array_map($fill, $copy['deadlines']['p'] ?? []),
                'items' => $this->deadlines(),
            ],
            'after' => $sections($copy['after'] ?? []),
            'profiles' => ['h' => $fill($copy['profiles']['h'] ?? ''), 'p' => array_map($fill, $copy['profiles']['p'] ?? [])],
            'faq' => $n ? array_map(fn ($f) => ['q' => $fill($f['q']), 'a' => $fill($f['a'])], $copy['faq'] ?? []) : [],
            'links' => array_map(fn ($l) => ['path' => $l[0], 'title' => $l[1]], $copy['links'] ?? []),
        ];
    }

    /**
     * Application deadlines still ahead at the approved universities, soonest first, under the name the
     * catalog gives each intake (which says when a call is general and not only for MBBS).
     *
     * @return list<array{name: string, slug: string, intake: string, date: string}>
     */
    private function deadlines(): array
    {
        return Intake::whereNotNull('application_deadline')->where('application_deadline', '>=', now()->startOfDay())
            ->whereHas('university', fn ($u) => $u->where('status', 'active')->where('moe_listed', true))
            ->with('university:id,name,slug')->orderBy('application_deadline')->get()
            ->map(fn (Intake $i) => ['name' => $i->university->name, 'slug' => $i->university->slug, 'intake' => (string) $i->name, 'date' => $i->application_deadline->format('j F Y')])
            ->values()->all();
    }

    /** One paragraph on a university, from what the catalog records; a missing figure is said to be missing. */
    private function profile(University $u, ?int $tuition, ?Intake $next, ?Intake $last, ?string $undated = null): string
    {
        $place = implode(', ', array_unique(array_filter([$u->city, $u->province])));
        $text = $u->name.' is a '.($u->institution_type ? strtolower($u->institution_type).' ' : '').'university'.($place ? ' in '.$place : '')
            .($u->founded_year ? ', founded in '.$u->founded_year : '').'.';
        // The catalog stores the student number as text ("18,740", sometimes with a note); only a plain number is used.
        $students = (string) preg_replace('/[,\s]/', '', (string) $u->student_count);
        if (ctype_digit($students) && (int) $students >= 100) {
            $text .= ' It has about '.number_format((int) round((int) $students, -2)).' students.';
        }
        if ($u->nearest_airport) {
            $text .= ' The nearest airport is '.$u->nearest_airport.'.';
        }
        $text .= ' Its English-taught MBBS (Clinical Medicine) is on the Ministry of Education\'s '.($u->moe_mbbs_year ?: '2026-27').' list and runs six years, including clinical training and internship.';
        $text .= $tuition
            ? ' The tuition in CAS\'s catalog is '.number_format($tuition).' CNY a year, before accommodation, insurance and living costs.'
            : ' CAS\'s catalog has no published tuition figure for the English program yet, so ask the university or CAS for the current written fee before you decide.';

        return $text.match (true) {
            $next !== null => ' The next application deadline in the catalog is '.$next->application_deadline->format('j F Y').'.',
            filled($undated) => ' The catalog lists the intake "'.$undated.'" without a closing date, so ask CAS for the deadline.',
            $last !== null => ' The latest intake in the catalog closed on '.$last->application_deadline->format('j F Y').'; the next call is published when the university announces it.',
            default => ' No intake is listed in the catalog yet, so ask CAS for the next application dates.',
        };
    }

    /**
     * The approved universities with the yearly tuition of their English-taught MBBS, cheapest first and those
     * without a published figure last.
     *
     * @return list<array{name: string, slug: string, city: ?string, province: ?string, tuition: ?int}>
     */
    private function universities(): array
    {
        $unis = University::where('status', 'active')->where('moe_listed', true)->orderBy('name')
            ->get(['id', 'name', 'slug', 'city', 'province', 'institution_type', 'founded_year', 'student_count', 'nearest_airport', 'moe_mbbs_year']);
        $intakes = Intake::whereIn('university_id', $unis->pluck('id'))->orderBy('application_deadline')->get()->groupBy('university_id');
        $today = now()->startOfDay();
        $programs = Program::whereIn('university_id', $unis->pluck('id'))
            ->where('status', 'active')->where('registry_only', false)->where('level', 'bachelor')->where('teaching_language', 'English')
            ->where(fn ($q) => $q->where('name', 'like', '%mbbs%')->orWhere('name', 'like', '%clinical medicine%'))
            ->get(['id', 'university_id', 'tuition_fee', 'currency', 'visibility'])
            ->filter(fn (Program $p) => $p->currency === 'CNY' && (float) $p->tuition_fee > 0 && $p->audienceCanSee('tuition_fee', 'public'))
            ->groupBy('university_id');

        return $unis->map(function (University $u) use ($programs, $intakes, $today) {
            $tuition = ($fee = $programs->get($u->id)?->min(fn (Program $p) => (float) $p->tuition_fee)) ? (int) $fee : null;
            $all = $intakes->get($u->id) ?? collect();
            $own = $all->whereNotNull('application_deadline');
            $undated = $all->firstWhere('application_deadline', null);

            return [
                'name' => $u->name,
                'slug' => $u->slug,
                'city' => $u->city,
                'province' => $u->province,
                'tuition' => $tuition,
                'profile' => $this->profile($u, $tuition, $own->first(fn (Intake $i) => $i->application_deadline >= $today), $own->last(fn (Intake $i) => $i->application_deadline < $today), $undated?->name),
            ];
        })->sortBy(fn ($r) => [$r['tuition'] === null ? 1 : 0, $r['tuition'] ?? 0, $r['name']])->values()->all();
    }
}
