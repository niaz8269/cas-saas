<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\Public\PublicProgramResource;
use App\Http\Resources\Public\PublicScholarshipResource;
use App\Http\Resources\Public\PublicUniversityResource;
use App\Models\CityProfile;
use App\Models\HomeSpotlightItem;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Scholarship;
use App\Models\University;
use App\Services\Media\ImageService;
use App\Services\Public\AudienceResolver;
use App\Services\Search\FuzzySearch;
use App\Services\Seo\PageFaqs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Read-only catalog for the public website. Only active universities and
 * their active programs / open intakes / active scholarships are exposed;
 * commission agreements and internal data never appear. Authentication is
 * OPTIONAL: a logged-in student/agent/staff token widens the "audience" so
 * gated specifics (fees, deadlines, service charges) become visible and the
 * program fee shows the viewer's role rate.
 */
class PublicCatalogController extends Controller
{
    public function __construct(private readonly AudienceResolver $audiences, private readonly FuzzySearch $fuzzy) {}

    /** Resolve the audience for this request and expose it to the resources. */
    private function audience(Request $request): string
    {
        $audience = $this->audiences->resolve($request);
        $request->attributes->set('audience', $audience);

        return $audience;
    }

    public function universities(Request $request): AnonymousResourceCollection
    {
        $audience = $this->audience($request);
        $request->attributes->set('compact_universities', true);

        $buildUniversities = fn (array $terms) => University::query()
            ->where('status', 'active')
            ->with('country:id,name,iso2')
            ->withCount(['programs' => fn ($q) => $q->where('status', 'active')])
            ->when($terms !== [], function ($query) use ($terms) {
                $query->where(function ($outer) use ($terms) {
                    foreach ($terms as $text) {
                        $term = '%'.$text.'%';
                        $outer->orWhere(fn ($q) => $q
                            ->where('name', 'like', $term)
                            ->orWhere('name_zh', 'like', $term)
                            ->orWhere('city', 'like', $term)
                            ->orWhere('province', 'like', $term)
                            // A university also matches when it offers a program with that name (e.g. "MBBS").
                            ->orWhereHas('programs', fn ($p) => $p
                                ->where('status', 'active')
                                ->where('registry_only', false)
                                ->where(fn ($n) => $this->matchProgramName($n, $text))));
                    }
                });
            })
            ->when($request->filled('filter.country_id'), fn ($q) => $q->where('country_id', $request->input('filter.country_id')))
            ->when($request->filled('filter.city'), fn ($q) => $q->where('city', $request->input('filter.city')))
            ->when($request->filled('filter.province'), fn ($q) => $q->where('province', $request->input('filter.province')))
            // Exactly these items, in this order (the home page's hand-picked lists).
            ->when($request->filled('filter.ids'), fn ($q) => $q->whereIn('id', HomeSpotlightItem::parseIds($request->input('filter.ids'))))
            ->when($request->boolean('filter.moe_listed'), fn ($q) => $q->where('moe_listed', true))
            // Universities with a published admission window that has not yet closed.
            ->when($request->boolean('filter.open_intake'), fn ($q) => $q->whereHas('intakes', fn ($i) => $i
                ->where('status', 'open')
                ->where(fn ($d) => $d->whereNull('application_deadline')->orWhere('application_deadline', '>=', now()->toDateString()))))
            ->orderBy('name')
            ->when($request->filled('filter.ids'), fn ($q) => $q->reorder()->orderByRaw(HomeSpotlightItem::orderExpression(HomeSpotlightItem::parseIds($request->input('filter.ids')))));

        [$universities, $suggestion] = $this->searchWithSpellingFallback(
            $request,
            'universities',
            $buildUniversities,
            fn () => $this->universityPhrases(),
        );

        // The directory's filter lists and the destinations page's city statistics are big (the statistics alone are
        // ~60 KB), so they are sent only to the pages that ask for them: ?include=lists,city_stats.
        $include = array_filter(explode(',', (string) $request->input('include')));

        // Distinct cities for the directory filter (active universities only).
        $province = $request->input('filter.province');
        $cities = ! in_array('lists', $include, true) ? null : cache()->remember('public.cities.v1.'.md5((string) $province), now()->addMinutes(10), fn () => University::query()
            ->where('status', 'active')
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->when($province, fn ($q) => $q->where('province', $province))
            ->distinct()
            ->orderBy('city')
            ->pluck('city'));

        // Distinct provinces for the directory filter.
        $provinces = ! in_array('lists', $include, true) ? null : cache()->remember('public.provinces.v1', now()->addMinutes(10), fn () => University::query()
            ->where('status', 'active')
            ->whereNotNull('province')
            ->where('province', '!=', '')
            ->distinct()
            ->orderBy('province')
            ->pluck('province'));

        $this->attachProgramPreview($universities);

        return PublicUniversityResource::collection($universities)
            ->additional(array_filter([
                'cities' => $cities,
                'provinces' => $provinces,
                'city_stats' => in_array('city_stats', $include, true) ? $this->cityStats() : null,
            ], fn ($v) => $v !== null) + ['audience' => $audience, 'suggestion' => $suggestion]);
    }

    /**
     * What each university card needs to show its programs: how many it has (confirmed for international students, and
     * majors it has registered with the Ministry of Education), and the first few names. One query for the whole list.
     *
     * @param  Collection<int, University>|AbstractPaginator  $universities
     */
    private function attachProgramPreview(Collection|AbstractPaginator $universities): void
    {
        // A paginator hands back its page of models, not its pagination envelope.
        $universities = $universities instanceof AbstractPaginator ? $universities->getCollection() : $universities;
        $ids = $universities->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        $deadlines = Intake::query()
            ->whereIn('university_id', $ids)
            ->where('status', 'open')
            ->whereNotNull('application_deadline')
            ->where('application_deadline', '>=', now()->toDateString())
            ->selectRaw('university_id, MIN(application_deadline) as next_deadline')
            ->groupBy('university_id')
            ->pluck('next_deadline', 'university_id');

        $rows = Program::query()
            ->whereIn('university_id', $ids)
            ->where('status', 'active')
            ->orderBy('registry_only')
            ->orderBy('name')
            ->get(['university_id', 'name', 'registry_only'])
            ->groupBy('university_id');

        foreach ($universities as $university) {
            $list = $rows->get($university->id, collect());
            $deadline = $deadlines->get($university->id);
            $university->setAttribute('open_deadline', $deadline ? substr((string) $deadline, 0, 10) : null);
            $university->setAttribute('programs_count', $list->count());
            $university->setAttribute('confirmed_programs_count', $list->where('registry_only', false)->count());
            $university->setAttribute('registered_majors_count', $list->where('registry_only', true)->count());
            $university->setAttribute('programs_preview', $list->pluck('name')->unique()->take(4)->values()->all());
        }
    }

    /**
     * Per-city university counts with a photo for the destinations page: the
     * city photo when there is one, otherwise a campus photo of a university
     * in that city.
     *
     * @return list<array<string, mixed>>
     */
    private function cityStats(): array
    {
        return cache()->remember('public.city-stats.v1', now()->addMinutes(10), fn () => $this->buildCityStats());
    }

    private function buildCityStats(): array
    {
        $images = app(ImageService::class);

        return University::query()
            ->where('status', 'active')
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->orderBy('name')
            ->get(['city', 'cover_path', 'cover_credit', 'cover_is_city'])
            ->groupBy('city')
            ->map(function ($rows, $city) use ($images) {
                $photo = $rows->firstWhere('cover_is_city', true) ?? $rows->first(fn ($u) => filled($u->cover_path));

                return [
                    'city' => $city,
                    'count' => $rows->count(),
                    'photo_url' => $photo ? $images->url($photo->cover_path) : null,
                    'photo_credit' => $photo?->cover_credit,
                    'photo_is_city' => (bool) $photo?->cover_is_city,
                ];
            })
            ->sortBy([['count', 'desc'], ['city', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Every university's name, address and city in one small list, so the universities page can link to all of them
     * (visitors and search engines reach any university in two clicks from the home page).
     */
    public function universityDirectory(): JsonResponse
    {
        $rows = cache()->remember('public.university-directory.v1', now()->addMinutes(30), fn () => University::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['name', 'slug', 'city'])
            ->map(fn ($u) => ['name' => $u->name, 'slug' => $u->slug, 'city' => $u->city])
            ->values()
            ->all());

        return response()->json(['data' => $rows]);
    }

    /**
     * Attribution for the freely licensed photos used on the site. The photos
     * carry the CAS mark; their authors and licences are listed on one page.
     */
    public function photoCredits(): JsonResponse
    {
        $rows = University::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNotNull('cover_credit')->orWhereNotNull('wikipedia_url'))
            ->orderBy('name')
            ->get(['name', 'slug', 'cover_credit', 'cover_source_url', 'cover_is_city', 'wikipedia_url'])
            ->map(fn ($u) => [
                'university' => $u->name,
                'slug' => $u->slug,
                'credit' => $u->cover_credit,
                'source_url' => $u->cover_source_url,
                'kind' => $u->cover_is_city ? 'city' : 'campus',
                'text_source_url' => $u->wikipedia_url,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Headline numbers for the website, counted from the live catalog so they are never out of date. */
    public function stats(): JsonResponse
    {
        $data = cache()->remember('public.stats.v1', now()->addMinutes(30), function () {
            $programs = fn () => Program::query()->where('status', 'active')->where('registry_only', false)
                ->whereHas('university', fn ($q) => $q->where('status', 'active'));

            return [
                'universities' => University::where('status', 'active')->count(),
                'programs' => $programs()->count(),
                'english_programs' => $programs()->where('teaching_language', 'English')->count(),
                'csc_programs' => $programs()->where('csc_listed', true)->count(),
                'mbbs_universities' => University::where('status', 'active')->where('moe_listed', true)->count(),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /** The questions shown at the foot of a fixed page (home, CSC, scholarships, ...). */
    public function pageFaqs(Request $request): JsonResponse
    {
        return response()->json(['data' => app(PageFaqs::class)->forPath((string) $request->query('path', ''))]);
    }

    /** A city landing page: its universities and the city sections of their overviews. */
    public function city(Request $request, string $slug): JsonResponse
    {
        $audience = $this->audience($request);
        $request->attributes->set('compact_universities', true);
        $all = University::query()->where('status', 'active')->whereNotNull('city')->orderBy('name')->get();
        $city = $all->first(fn ($u) => Str::slug($u->city) === $slug)?->city;
        abort_unless($city, 404);

        $inCity = $all->filter(fn ($u) => $u->city === $city)->values();
        $this->attachProgramPreview($inCity);
        $keep = ['Studying in '.$city, 'Geography', 'Climate', 'Economy', 'Culture', 'Education', 'Transport', 'Transportation', 'Cuisine', 'Tourism', 'Demographics'];
        $sections = [];
        foreach ($inCity as $u) {
            $sections = collect($u->overview ?? [])->filter(fn ($s) => in_array($s['h'] ?? '', $keep, true) && ($s['blocks'] ?? []))->values()->all();
            if (count($sections) >= 3) {
                break;
            }
        }

        $profile = CityProfile::query()->where('slug', $slug)->first();

        return response()->json([
            'city' => $city,
            'province' => $inCity->first()->province,
            'sections' => $profile ? [] : $sections,
            // What the city is like (history, places to visit, climate, ...), when it has been built.
            'profile' => $profile ? ['summary' => $profile->summary, 'sections' => $profile->sections ?? [], 'source_url' => $profile->source_url] : null,
            'universities' => PublicUniversityResource::collection($inCity)->additional(['audience' => $audience])->toResponse($request)->getData(true)['data'],
            'faqs' => app(PageFaqs::class)->forCity($city, $inCity),
        ]);
    }

    public function university(Request $request, string $slug): PublicUniversityResource
    {
        $audience = $this->audience($request);

        $university = University::query()
            ->where('status', 'active')
            ->where('slug', $slug)
            ->with([
                'country:id,name,iso2',
                'programs' => fn ($q) => $q->where('status', 'active')->orderBy('registry_only')->orderBy('name'),
                'intakes' => fn ($q) => $q->whereIn('status', ['open', 'closed'])->with('program:id,name')->orderBy('application_deadline'),
                'scholarships' => fn ($q) => $q->where('status', 'active')->orderBy('name'),
            ])
            ->firstOrFail();

        $faqs = app(PageFaqs::class)->forUniversity($university, $university->programs, $university->intakes->filter(fn ($i) => $i->application_deadline || $i->application_open_date)->count(), $university->scholarships->pluck('name'));

        return (new PublicUniversityResource($university))->additional(['audience' => $audience, 'faqs' => $faqs]);
    }

    /**
     * Program finder across all active universities. Filterable by level,
     * teaching language, budget and university; degrees first, cheapest first within a level.
     */
    public function programs(Request $request): AnonymousResourceCollection
    {
        $audience = $this->audience($request);

        $buildPrograms = fn (array $terms) => Program::query()
            ->where('status', 'active')
            // Majors only registered with the Ministry (no international details yet) show on their university's page, not in the program finder.
            ->when(! $request->filled('filter.university_slug'), fn ($q) => $q->where('registry_only', false))
            ->whereHas('university', fn ($q) => $q->where('status', 'active'))
            ->with('university:id,name,slug,city,cover_path,cover_credit')
            ->when($terms !== [], fn ($q) => $q->where(function ($outer) use ($terms) {
                foreach ($terms as $text) {
                    $outer->orWhere(fn ($w) => $this->matchProgramName($w, $text));
                }
            }))
            ->when($request->filled('filter.level'), fn ($q) => $q->where('level', $request->input('filter.level')))
            // Exactly these items, in this order (the home page's hand-picked lists).
            ->when($request->filled('filter.ids'), fn ($q) => $q->whereIn('id', HomeSpotlightItem::parseIds($request->input('filter.ids'))))
            ->when($request->boolean('filter.open_intake'), fn ($q) => $q->whereHas('university.intakes', fn ($i) => $i
                ->where('status', 'open')
                ->where(fn ($d) => $d->whereNull('application_deadline')->orWhere('application_deadline', '>=', now()->toDateString()))))
            ->when($request->filled('filter.language'), fn ($q) => $q->where('teaching_language', 'like', '%'.$request->input('filter.language').'%'))
            ->when($request->filled('filter.max_fee'), fn ($q) => $q->where('tuition_fee', '<=', (float) $request->input('filter.max_fee')))
            ->when($request->boolean('filter.csc'), fn ($q) => $q->where('csc_listed', true))
            ->when($request->filled('filter.city'), fn ($q) => $q->whereHas('university', fn ($uq) => $uq->where('city', $request->input('filter.city'))))
            ->when($request->filled('filter.province'), fn ($q) => $q->whereHas('university', fn ($uq) => $uq->where('province', $request->input('filter.province'))))
            ->when($request->filled('filter.university_slug'), fn ($q) => $q->whereHas('university', fn ($uq) => $uq->where('slug', $request->input('filter.university_slug'))))
            // Default: degrees first (bachelor, master, doctorate, then non-degree and language courses), cheapest first within each.
            // ?sort=fee (cheapest first), fee_desc, duration (shortest first) or name override it.
            ->when(in_array($request->input('sort'), ['fee', 'fee_desc', 'duration', 'name'], true), fn ($q) => match ($request->input('sort')) {
                'fee' => $q->orderByRaw('tuition_fee is null, tuition_fee'),
                'fee_desc' => $q->orderByRaw('tuition_fee is null, tuition_fee desc'),
                'duration' => $q->orderByRaw('duration_months is null, duration_months'),
                default => $q,
            }, fn ($q) => $q
                // Names containing the whole search phrase come before names that only contain its words.
                ->when(count($terms) === 1 && trim((string) $terms[0]) !== '', fn ($p) => $p->orderByRaw('(name like ?) desc', ['%'.trim((string) $terms[0]).'%']))
                ->orderByRaw("case level when 'bachelor' then 1 when 'master' then 2 when 'phd' then 3 when 'non_degree' then 4 else 5 end")
                ->orderByRaw('tuition_fee is null, tuition_fee'))
            ->orderBy('name')
            ->when($request->filled('filter.ids'), fn ($q) => $q->reorder()->orderByRaw(HomeSpotlightItem::orderExpression(HomeSpotlightItem::parseIds($request->input('filter.ids')))));

        [$programs, $suggestion] = $this->searchWithSpellingFallback($request, 'programs', $buildPrograms, fn () => $this->programPhrases());

        return PublicProgramResource::collection($programs)->additional(['audience' => $audience, 'suggestion' => $suggestion]);
    }

    /**
     * Yearly tuition for English-taught programs, summarised per level from the
     * catalog (only fees the public may see). Nothing here is a CAS price.
     */
    public function costGuide(): JsonResponse
    {
        $data = cache()->remember('public.cost-guide', now()->addHour(), function () {
            $rows = Program::query()
                ->where('status', 'active')
                ->whereHas('university', fn ($q) => $q->where('status', 'active'))
                ->where('teaching_language', 'like', '%English%')
                ->where('currency', 'CNY')
                ->where('tuition_fee', '>', 0)
                ->get(['id', 'name', 'level', 'tuition_fee', 'visibility'])
                ->filter(fn (Program $p) => $p->audienceCanSee('tuition_fee', 'public'));

            $summarise = function ($group) {
                $fees = $group->pluck('tuition_fee')->map(fn ($f) => (float) $f)->sort()->values();
                $n = $fees->count();

                if ($n === 0) {
                    return null;
                }

                $at = fn (float $q) => (int) round($fees[(int) floor(($n - 1) * $q)]);

                return ['programs' => $n, 'low' => $at(0.1), 'median' => $at(0.5), 'high' => $at(0.9)];
            };

            $mbbs = $rows->filter(fn (Program $p) => $p->level === 'bachelor' && preg_match('/MBBS|Clinical Medicine/i', $p->name));

            return [
                'currency' => 'CNY',
                'basis' => 'English-taught programs, yearly tuition, middle 80% of listed fees',
                'levels' => [
                    'bachelor' => $summarise($rows->where('level', 'bachelor')),
                    'master' => $summarise($rows->where('level', 'master')),
                    'phd' => $summarise($rows->where('level', 'phd')),
                    'mbbs' => $summarise($mbbs),
                ],
                'scholarships' => [
                    'government' => Scholarship::where('status', 'active')->where('scope', 'government')->count(),
                    'full' => Scholarship::where('status', 'active')->where('type', 'full')->count(),
                    'partial' => Scholarship::where('status', 'active')->where('type', 'partial')->count(),
                ],
            ];
        });

        return response()->json($data);
    }

    /** Active scholarships across all active universities. */
    public function scholarships(Request $request): AnonymousResourceCollection
    {
        $audience = $this->audience($request);

        $buildScholarships = fn (array $terms) => Scholarship::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q->where('scope', 'government')->orWhereHas('university', fn ($u) => $u->where('status', 'active')))
            ->with('university:id,name,slug,cover_path,cover_credit')
            ->when($terms !== [], function ($query) use ($terms) {
                $query->where(function ($outer) use ($terms) {
                    foreach ($terms as $text) {
                        $term = '%'.$text.'%';
                        $outer->orWhere(fn ($q) => $q->where('name', 'like', $term)->orWhere('type', 'like', $term));
                    }
                });
            })
            ->when($request->filled('filter.type'), fn ($q) => $q->where('type', $request->input('filter.type')))
            // Exactly these items, in this order (the home page's hand-picked lists).
            ->when($request->filled('filter.ids'), fn ($q) => $q->whereIn('id', HomeSpotlightItem::parseIds($request->input('filter.ids'))))
            ->when($request->filled('filter.university_slug'), fn ($q) => $q->whereHas('university', fn ($uq) => $uq->where('slug', $request->input('filter.university_slug'))))
            ->orderBy('name')
            ->when($request->filled('filter.ids'), fn ($q) => $q->reorder()->orderByRaw(HomeSpotlightItem::orderExpression(HomeSpotlightItem::parseIds($request->input('filter.ids')))));

        [$scholarships, $suggestion] = $this->searchWithSpellingFallback($request, 'scholarships', $buildScholarships, fn () => $this->scholarshipPhrases());

        // Distinct scholarship types for the filter (active + on active universities).
        $types = Scholarship::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q->where('scope', 'government')->orWhereHas('university', fn ($u) => $u->where('status', 'active')))
            ->whereNotNull('type')
            ->where('type', '!=', '')
            ->distinct()
            ->orderBy('type')
            ->pluck('type');

        return PublicScholarshipResource::collection($scholarships)
            ->additional(['types' => $types, 'audience' => $audience, 'suggestion' => $suggestion]);
    }

    /**
     * Runs the search as typed. When it finds nothing, retries with misspelled words corrected to the closest real
     * words on the site ("herbin" finds "Harbin"); the response then says what was searched instead.
     *
     * @param  \Closure(array<int, string>): \Illuminate\Database\Eloquent\Builder<*>  $build  Builds the query for a list of search texts.
     * @param  \Closure(): iterable<string>  $phrases  Every name the search looks at.
     * @return array{0: LengthAwarePaginator<int, *>, 1: array{original: string, query: string}|null}
     */
    private function searchWithSpellingFallback(Request $request, string $domain, \Closure $build, \Closure $phrases): array
    {
        $perPage = min($request->integer('per_page', 24), 50);
        $text = trim($request->string('q')->value());

        $results = $build($text !== '' ? [$text] : [])->paginate($perPage);

        if ($text === '' || $results->total() > 0) {
            return [$results, null];
        }

        $fixed = $this->fuzzy->corrections($domain, $text, $phrases);
        if ($fixed === []) {
            return [$results, null];
        }

        // Best guess first; the next-closest spelling is only tried when the better one finds nothing.
        foreach ($fixed as $spelling) {
            $retry = $build([$spelling])->paginate($perPage);
            if ($retry->total() > 0) {
                return [$retry, ['original' => $text, 'query' => $spelling]];
            }
        }

        return [$results, null];
    }

    /**
     * A program name matches the typed text as a phrase, or, when several words were typed, when every
     * word appears in it in any order: "English literature" also finds "English Language and Literature".
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     */
    private function matchProgramName($query, string $text): void
    {
        $words = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(trim($text))) ?: [],
            fn (string $w) => mb_strlen($w) >= 2 && ! in_array($w, ['and', 'of', 'in', 'the', 'for', 'to'], true),
        ));

        $query->where('name', 'like', '%'.$text.'%')->orWhere('name_zh', 'like', '%'.$text.'%');

        if (count($words) > 1) {
            $query->orWhere(function ($all) use ($words) {
                foreach ($words as $word) {
                    $all->where('name', 'like', '%'.$word.'%');
                }
            });
        }
    }

    /** @return \Generator<int, string> */
    private function universityPhrases(): \Generator
    {
        foreach (University::query()->where('status', 'active')->get(['name', 'city', 'province']) as $u) {
            yield (string) $u->name;
            yield (string) $u->city;
            yield (string) $u->province;
        }

        yield from $this->programPhrases();
    }

    /** @return \Generator<int, string> */
    private function programPhrases(): \Generator
    {
        foreach (Program::query()->where('status', 'active')->where('registry_only', false)->distinct()->pluck('name') as $name) {
            yield (string) $name;
        }
    }

    /** @return \Generator<int, string> */
    private function scholarshipPhrases(): \Generator
    {
        foreach (Scholarship::query()->where('status', 'active')->get(['name', 'type']) as $s) {
            yield (string) $s->name;
            yield (string) $s->type;
        }
    }
}
