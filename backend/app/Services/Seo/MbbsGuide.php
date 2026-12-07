<?php

namespace App\Services\Seo;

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
        return cache()->remember('seo.mbbs-guide.v1', now()->addMinutes(30), fn () => $this->build());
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
            'after' => $sections($copy['after'] ?? []),
            'links' => array_map(fn ($l) => ['path' => $l[0], 'title' => $l[1]], $copy['links'] ?? []),
        ];
    }

    /**
     * The approved universities with the yearly tuition of their English-taught MBBS, cheapest first and those
     * without a published figure last.
     *
     * @return list<array{name: string, slug: string, city: ?string, province: ?string, tuition: ?int}>
     */
    private function universities(): array
    {
        $unis = University::where('status', 'active')->where('moe_listed', true)->orderBy('name')->get(['id', 'name', 'slug', 'city', 'province']);
        $programs = Program::whereIn('university_id', $unis->pluck('id'))
            ->where('status', 'active')->where('registry_only', false)->where('level', 'bachelor')->where('teaching_language', 'English')
            ->where(fn ($q) => $q->where('name', 'like', '%mbbs%')->orWhere('name', 'like', '%clinical medicine%'))
            ->get(['id', 'university_id', 'tuition_fee', 'currency', 'visibility'])
            ->filter(fn (Program $p) => $p->currency === 'CNY' && (float) $p->tuition_fee > 0 && $p->audienceCanSee('tuition_fee', 'public'))
            ->groupBy('university_id');

        return $unis->map(fn (University $u) => [
            'name' => $u->name,
            'slug' => $u->slug,
            'city' => $u->city,
            'province' => $u->province,
            'tuition' => ($fee = $programs->get($u->id)?->min(fn (Program $p) => (float) $p->tuition_fee)) ? (int) $fee : null,
        ])->sortBy(fn ($r) => [$r['tuition'] === null ? 1 : 0, $r['tuition'] ?? 0, $r['name']])->values()->all();
    }
}
