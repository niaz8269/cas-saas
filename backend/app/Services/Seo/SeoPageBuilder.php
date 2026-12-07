<?php

namespace App\Services\Seo;

use App\Models\CityProfile;
use App\Models\Intake;
use App\Models\Post;
use App\Models\Program;
use App\Models\Scholarship;
use App\Models\University;
use App\Services\Media\ImageService;
use App\Support\BrandLinks;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds what a search engine or link preview needs for a public page: title,
 * description, canonical URL, social image, structured data and a plain-HTML
 * body with real text and internal links. The single-page app replaces the
 * body once it loads; crawlers that do not run JavaScript see this content.
 *
 * Public pages never link to official university websites or source URLs.
 */
class SeoPageBuilder
{
    public function __construct(private readonly ImageService $images, private readonly TopicPages $topics, private readonly PageFaqs $faqs) {}

    /** @return array<string, mixed> */
    public function build(string $path): array
    {
        $page = $this->resolve($path);
        $guide = config('partner_guides', [])['/'.trim($path, '/')] ?? null;
        if ($guide && ($page['status'] ?? null) === 200 && ! empty($page['body'])) {
            // One sentence pointing to the matching guide on xjmu.online (config/partner_guides.php).
            $page['body'] .= '<p>'.implode('', array_map(fn ($part) => is_array($part) ? $this->link($part[1], $part[0]) : e($part), $guide)).'</p>';
        }

        // Partner names in running text link to their own sites; done here so the cached page already has them.
        if (! empty($page['body'])) {
            $page['body'] = BrandLinks::apply((string) $page['body']);
        }

        return $page;
    }

    /** @return array<string, mixed> */
    private function resolve(string $path): array
    {
        $path = trim($path, '/');
        $pages = config('seo.pages');

        if ($path === 'site') {
            return ['redirect' => '/'];
        }

        if (isset($pages[$path])) {
            return $this->staticPage($path, $pages[$path]);
        }

        if (preg_match('#^site/universities/([^/]+)$#', $path, $m)) {
            // A university that changed its name: the old address goes to the new page.
            if ($renamed = config('renamed_universities')[$m[1]] ?? null) {
                return ['redirect' => '/site/universities/'.$renamed];
            }

            return $this->university($m[1]) ?? $this->notFound();
        }
        if (preg_match('#^site/cities/([^/]+)$#', $path, $m)) {
            return $this->city($m[1]) ?? $this->notFound();
        }
        if (preg_match('#^site/news/([^/]+)$#', $path, $m)) {
            // A post whose address changed: the old address goes to the new one.
            if ($renamed = config('seo.renamed_posts')[$m[1]] ?? null) {
                return ['redirect' => '/site/news/'.$renamed];
            }

            return $this->post($m[1]) ?? $this->notFound();
        }

        if (preg_match('#^site/([^/]+)$#', $path, $m) && ($topic = $this->topics->find($m[1]))) {
            return $this->topic($topic);
        }

        if (str_starts_with($path, 'site/') || $path === 'site') {
            return $this->notFound();
        }

        // Staff app and portals: the app shell, never indexed.
        if (in_array(explode('/', $path)[0], (array) config('seo.app_prefixes'), true)) {
            return $this->page('CAS', null, '/'.$path, noindex: true);
        }

        // Anything else does not exist. Answering 200 with an empty shell made search engines file these as "soft 404".
        return $this->notFound();
    }

    // ------------------------------------------------------------------ pages

    /** @param array{0:string,1:string,2:float,3:string} $meta */
    private function staticPage(string $path, array $meta): array
    {
        [$title, $description] = $meta;
        $description = $this->withCounts($description);
        $canonical = $path === '' ? '/' : '/'.$path;
        $crumbs = $path === '' ? [] : [['Home', '/'], [$this->crumbLabel($path, $title), $canonical]];

        $body = match ($path) {
            '' => $this->homeBody(),
            'site/universities' => $this->universitiesBody(),
            'site/cities' => $this->citiesBody(),
            'site/mbbs-in-china' => $this->mbbsBody(),
            'site/csc-scholarship' => $this->cscBody(),
            'site/scholarships' => $this->scholarshipsBody(),
            'site/news' => $this->newsBody(),
            'site/faq' => $this->faqBody($title),
            'site/programs' => $this->programsBody(),
            default => $this->textBody($path) ?? $this->simpleBody($title, $description),
        };

        $ld = $path === '' ? [$this->organization(), $this->website()] : [];
        if ($path === 'site/faq' && ($faq = $this->faqJsonLd())) {
            $ld[] = $faq;
        }
        // The same questions the page shows to visitors, printed for crawlers and sent as FAQ data.
        if ($pageFaqs = $this->faqs->forPath($path)) {
            $body .= $this->faqs->html($pageFaqs);
            $ld[] = $this->faqs->jsonLd($pageFaqs);
        }

        return $this->page($title, $description, $canonical, jsonLd: $ld, crumbs: $crumbs, body: $body);
    }

    /** Fills {universities} and {programs} with today's counts, rounded down so the text stays true as data grows. */
    private function withCounts(string $text): string
    {
        if (! str_contains($text, '{')) {
            return $text;
        }

        $counts = cache()->remember('seo.counts.v1', now()->addMinutes(30), fn () => [
            'universities' => University::where('status', 'active')->count(),
            'programs' => Program::where('status', 'active')->where('registry_only', false)->count(),
        ]);
        $round = fn (int $n) => number_format(intdiv($n, $n >= 10000 ? 1000 : 100) * ($n >= 10000 ? 1000 : 100)).'+';

        return strtr($text, ['{universities}' => $round($counts['universities']), '{programs}' => $round($counts['programs'])]);
    }

    private function university(string $slug): ?array
    {
        $u = University::query()->where('slug', $slug)->where('status', 'active')->first();
        if (! $u) {
            return null;
        }

        $canonical = '/site/universities/'.$u->slug;
        $place = collect([$u->city, $u->province])->filter()->unique()->implode(', ');
        $image = $this->absolute($this->images->url($u->cover_path));

        $programs = Program::where('university_id', $u->id)->where('status', 'active')->get(['name', 'level', 'teaching_language', 'tuition_fee', 'registry_only']);
        $english = $programs->where('teaching_language', 'English')->whereIn('level', ['bachelor', 'master', 'phd'])->pluck('name')->unique()->sort()->values();
        $intakes = Intake::where('university_id', $u->id)->where(fn ($q) => $q->whereNotNull('application_deadline')->orWhereNotNull('application_open_date'))->orderBy('application_deadline')->get();
        $confirmed = $programs->where('registry_only', false)->count();

        // The line under the title in search results says what this page holds (how many programs or majors, the
        // next closing date), not the first sentence of the profile, which reads like any encyclopedia entry.
        $description = $this->universityDescription($u, $place, $confirmed, $programs->where('registry_only', true)->count(), $english->count(), $intakes);
        // Universities approved for English-taught MBBS lead with the search phrase people use: "MBBS in China".
        // A page without confirmed programs or dates does not promise fees or deadlines in its title.
        $title = match (true) {
            (bool) $u->moe_listed => $this->fit(['MBBS in China - '.$u->name.': Fees & Admission', 'MBBS in China - '.$u->name], clip: false),
            $confirmed > 0 || $intakes->isNotEmpty() => $this->fit([$u->name.' Admission: Programs, Fees & Deadlines', $u->name.': Programs, Fees & Deadlines', $u->name.': Programs & Dates', $u->name]),
            default => $this->fit([$u->name.': Majors, Admission & Scholarships', $u->name.': Majors & Admission', $u->name]),
        };
        $neighbours = University::where('status', 'active')->where('city', $u->city)->where('id', '!=', $u->id)->orderBy('name')->limit(8)->get(['name', 'slug']);

        $body = '<h1>'.e($u->name).($u->name_zh ? ' ('.e($u->name_zh).')' : '').'</h1>';
        $body .= '<p>'.e($u->about ?: $description).'</p>';
        $facts = array_filter([
            $place ? 'Location: '.$place.', China' : null,
            $u->founded_year ? 'Founded: '.$u->founded_year : null,
            $u->institution_type ? 'Type: '.$u->institution_type : null,
            $u->nearest_airport ? 'Nearest airport: '.$u->nearest_airport : null,
            $u->moe_listed ? 'Approved by the Ministry of Education for English-taught MBBS ('.($u->moe_mbbs_year ?: '2026-27').')' : null,
            $programs->where('registry_only', false)->count() > 0 ? $programs->where('registry_only', false)->count().' programs for international students' : null,
        ]);
        $body .= $this->ul(array_map('e', $facts));
        $body .= $this->registeredMajorsSection($u, $programs);
        if ($intakes->isNotEmpty()) {
            $body .= '<h2>Application windows</h2>'.$this->ul($intakes->map(fn ($i) => e($i->name.($i->application_open_date ? ', opens '.$i->application_open_date->format('j M Y') : '').($i->application_deadline ? ', closes '.$i->application_deadline->format('j M Y') : '')))->all());
        }
        if ($english->isNotEmpty()) {
            $body .= '<h2>English-taught programs</h2>'.$this->ul($english->take(25)->map('e')->all());
        }
        $body .= $this->placeSection($u, $neighbours->count());
        $scholarshipNames = $u->scholarships()->where('status', 'active')->orderBy('name')->pluck('name');
        $uniFaqs = $this->faqs->forUniversity($u, $programs, $intakes->count(), $scholarshipNames);
        $body .= $this->faqs->html($uniFaqs);
        $body .= '<p>'.$this->link('/site/universities', 'All universities in China');
        if ($u->city) {
            $body .= ' · '.$this->link('/site/cities/'.Str::slug($u->city), 'Study in '.$u->city);
        }
        $body .= '</p>';
        if ($neighbours->isNotEmpty()) {
            $body .= '<h2>Other universities in '.e($u->city).'</h2>'.$this->ul($neighbours->map(fn ($n) => $this->link('/site/universities/'.$n->slug, $n->name))->all());
        }

        $ld = [[
            '@context' => 'https://schema.org',
            '@type' => 'CollegeOrUniversity',
            'name' => $u->name,
            'alternateName' => $u->name_zh,
            'url' => $this->abs($canonical),
            'description' => $description,
            'logo' => $this->absolute($this->images->url($u->emblem_path ?: $u->logo_path)),
            'image' => $image,
            'foundingDate' => $u->founded_year ? (string) $u->founded_year : null,
            'address' => array_filter(['@type' => 'PostalAddress', 'addressLocality' => $u->city, 'addressRegion' => $u->province, 'addressCountry' => 'CN']),
            'sameAs' => $u->wikipedia_url ? [$u->wikipedia_url] : null,
        ]];
        $faqLd = $this->faqs->jsonLd($uniFaqs);

        // Pages that so far hold only a name, a place and the Ministry's registered majors stay out of search
        // results until they have confirmed programs, application windows or a full profile (then they switch on by themselves).
        $indexable = SeoIndexability::universityHasSubstance($u, $programs->where('registry_only', false)->count(), $intakes->isNotEmpty(), $programs->where('registry_only', true)->count());

        return $this->page($title, $description, $canonical, image: $image, jsonLd: array_merge(array_map(fn ($d) => array_filter($d, fn ($v) => $v !== null && $v !== ''), $ld), $faqLd ? [$faqLd] : []), crumbs: [['Home', '/'], ['Universities', '/site/universities'], [$u->name, $canonical]], body: $body, noindex: ! $indexable, follow: true);
    }

    private function city(string $slug): ?array
    {
        $unis = University::where('status', 'active')->whereNotNull('city')->orderBy('name')->get(['id', 'name', 'slug', 'city', 'province', 'cover_path', 'overview', 'moe_listed']);
        $city = $unis->first(fn ($u) => Str::slug($u->city) === $slug)?->city;
        if (! $city) {
            return null;
        }
        $inCity = $unis->filter(fn ($u) => $u->city === $city)->values();
        $canonical = '/site/cities/'.$slug;

        $intro = '';
        foreach ($inCity as $u) {
            foreach (($u->overview ?? []) as $section) {
                if (($section['h'] ?? '') === 'Studying in '.$city) {
                    $intro = (string) ($section['blocks'][0]['x'] ?? '');
                    break 2;
                }
            }
        }
        $cityText = $this->cityText($inCity->first());

        $description = $this->clip('Study in '.$city.': '.$inCity->count().' universit'.($inCity->count() === 1 ? 'y' : 'ies').' for international students, '.($inCity->where('moe_listed', true)->count() ? $inCity->where('moe_listed', true)->count().' approved for English-taught MBBS, ' : '').'with programs, tuition and application windows.', 155);
        $title = $this->fit(['Study in '.$city.': Universities, Programs & Dates', 'Study in '.$city.': Universities & Programs']);
        $image = $this->absolute($this->images->url($inCity->first(fn ($u) => filled($u->cover_path))?->cover_path));

        // What the city is like, from the profile built from its Wikipedia article (history, places to visit, climate, ...).
        $profile = CityProfile::query()->where('slug', $slug)->first();
        if ($profile && $profile->summary) {
            $intro = Str::before($profile->summary, "\n\n");
        }

        $body = '<h1>Study in '.e($city).'</h1><p>'.e($intro ?: $description).'</p>'.($profile ? $this->cityProfileText($profile) : $cityText);
        $body .= '<h2>Universities in '.e($city).'</h2>'.$this->ul($inCity->map(fn ($u) => $this->link('/site/universities/'.$u->slug, $u->name).($u->moe_listed ? ' (MoE-approved for English MBBS)' : ''))->all());
        $cityFaqs = $this->faqs->forCity($city, $inCity);
        $body .= $this->faqs->html($cityFaqs);
        $body .= '<p>'.$this->link('/site/cities', 'All cities').'</p>';

        $ld = [array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'City',
            'name' => $city,
            'url' => $this->abs($canonical),
            'description' => $description,
            'image' => $image,
            'containedInPlace' => $inCity->first()->province ? ['@type' => 'AdministrativeArea', 'name' => $inCity->first()->province, 'containedInPlace' => ['@type' => 'Country', 'name' => 'China']] : null,
            'sameAs' => $profile?->source_url ? [$profile->source_url] : null,
        ])];

        $ld[] = $this->faqs->jsonLd($cityFaqs);

        return $this->page($title, $description, $canonical, image: $image, jsonLd: $ld, crumbs: [['Home', '/'], ['Cities', '/site/cities'], [$city, $canonical]], body: $body, noindex: ! SeoIndexability::cityHasSubstance($city), follow: true);
    }

    /** The search-result description of a university page, built from what the page really holds. */
    private function universityDescription(University $u, string $place, int $confirmed, int $registered, int $english, Collection $intakes): string
    {
        $where = $u->name.($place ? ' in '.$place : '');
        $next = $intakes->first(fn ($i) => $i->application_deadline && $i->application_deadline->isFuture())?->application_deadline;

        $options = match (true) {
            (bool) $u->moe_listed => [
                'MBBS in China at '.$u->name.($place ? ', '.$place : '').': approved by the Ministry of Education for English-taught MBBS. Tuition, application dates and how to apply.',
                'MBBS in China at '.$u->name.($u->city ? ', '.$u->city : '').': approved by the Ministry of Education for English-taught MBBS. Tuition, dates and how to apply.',
                'MBBS in China at '.$u->name.': approved by the Ministry of Education for English-taught MBBS. Tuition, dates and how to apply.',
                'MBBS in China at '.$u->name.': approved for English-taught MBBS. Tuition, dates and how to apply.',
            ],
            $confirmed > 0 => array_map(fn ($facts) => $where.': '.$confirmed.' program'.($confirmed === 1 ? '' : 's').' for international students'.$facts.'. Fees, scholarships and how to apply.', [
                ($english ? ', '.$english.' taught in English' : '').($next ? '. Applications close '.$next->format('j M Y') : ''),
                $next ? '. Applications close '.$next->format('j M Y') : '',
                '',
            ]),
            $registered > 0 => [
                $where.': '.$registered.' major'.($registered === 1 ? '' : 's').' registered with China\'s Ministry of Education. Admission, tuition and scholarships for international students.',
                $u->name.': '.$registered.' major'.($registered === 1 ? '' : 's').' registered with China\'s Ministry of Education. Admission and scholarships for international students.',
            ],
            default => [$where.', China: programs, tuition, application windows and scholarships for international students.'],
        };
        foreach ($options as $o) {
            if (mb_strlen($o) <= 155) {
                return $o;
            }
        }

        return $this->clip(end($options), 155);
    }

    /**
     * The majors this university has registered with the Ministry of Education, grouped by level. They are
     * public on the university page already; listing them here gives the crawlable page real, unique text.
     */
    private function registeredMajorsSection(University $u, Collection $programs): string
    {
        $registered = $programs->where('registry_only', true)->sortBy('name');
        if ($registered->isEmpty()) {
            return '';
        }

        $labels = ['bachelor' => "Bachelor's degree majors", 'master' => "Master's degree majors", 'phd' => 'Doctoral majors', 'non_degree' => 'Non-degree and language programs'];
        $html = '<h2>Majors registered with the Ministry of Education</h2><p>'.e($u->name).' has '.$registered->count().' major'.($registered->count() === 1 ? '' : 's').' registered with China\'s Ministry of Education. '
            .'Whether each one is open to international applicants, the teaching language, fees and dates are confirmed by CAS on request.</p>';

        foreach ($labels as $level => $label) {
            $names = $registered->where('level', $level)->pluck('name')->unique()->values();
            if ($names->isEmpty()) {
                continue;
            }
            $html .= '<h3>'.e($label).' ('.$names->count().')</h3>'.$this->ul($names->take(60)->map('e')->all());
        }

        return $html.'<p>'.$this->link('/site/study-plan', 'Ask CAS which of these suit you').'</p>';
    }

    private function post(string $slug): ?array
    {
        $post = Post::query()->where('slug', $slug)->where('status', 'published')->first();
        if (! $post) {
            return null;
        }
        $canonical = '/site/news/'.$post->slug;
        $description = $this->clip($post->excerpt ?: strip_tags((string) $post->body), 155);
        $image = $this->absolute($this->images->url($post->cover_image_path));
        $body = '<h1>'.e($post->title).'</h1><p>'.e($post->excerpt).'</p><div>'.strip_tags((string) $post->body, '<p><strong><em><ul><ol><li><h2><h3><br>').'</div><p>'.$this->link('/site/news', 'More news').'</p>';
        $ld = [[
            '@context' => 'https://schema.org',
            '@type' => 'NewsArticle',
            'headline' => $post->title,
            'description' => $description,
            'image' => $image,
            'datePublished' => $post->published_at?->toIso8601String(),
            'dateModified' => $post->updated_at?->toIso8601String(),
            'mainEntityOfPage' => $this->abs($canonical),
            'author' => ['@type' => 'Organization', 'name' => config('seo.site_name')],
            'publisher' => ['@type' => 'Organization', 'name' => config('seo.site_name'), 'logo' => ['@type' => 'ImageObject', 'url' => $this->abs('/cas-logo-copy.png')]],
        ]];

        // Headings written as questions are already on the page; send them as FAQ data too.
        if ($postFaq = $this->faqs->jsonLd($this->faqs->fromHtml($post->body))) {
            $ld[] = $postFaq;
        }

        return $this->page($this->wholeWords($post->title, 62), $description, $canonical, image: $image, jsonLd: $ld, crumbs: [['Home', '/'], ['News', '/site/news'], [$post->title, $canonical]], body: $body, type: 'article');
    }

    private function notFound(): array
    {
        return $this->page('Page not found', 'This page does not exist.', '/', noindex: true, status: 404, body: '<h1>Page not found</h1><p>This page does not exist. '.$this->link('/', 'Go to the homepage').'</p>');
    }

    // ----------------------------------------------------------------- bodies

    private function homeBody(): string
    {
        $featured = University::where('status', 'active')->where('moe_listed', true)->orderBy('name')->limit(12)->get(['name', 'slug']);

        return '<h1>Study in China</h1>'
            .'<p>CAS — Consultancy for Abroad Study — has guided international students into Chinese universities since 2012. Search '.University::where('status', 'active')->count().' universities and '.number_format(Program::where('status', 'active')->count()).' programs, see application windows, and apply with a CAS counselor.</p>'
            .'<ul>'
            .'<li>'.$this->link('/site/mbbs-in-china', 'MBBS in China: approved universities, fees and dates').'</li>'
            .'<li>'.$this->link('/site/scholarships', 'Scholarships for international students').'</li>'
            .'<li>'.$this->link('/site/csc-scholarship', 'CSC scholarship guide').'</li>'
            .'<li>'.$this->link('/site/universities', 'Universities in China').'</li>'
            .'<li>'.$this->link('/site/programs', 'Find a program').'</li>'
            .'<li>'.$this->link('/site/cities', 'Study in China by city').'</li>'
            .'</ul>'
            .'<h2>Ministry of Education–approved MBBS universities</h2>'
            .$this->ul($featured->map(fn ($u) => $this->link('/site/universities/'.$u->slug, $u->name))->all())
            .'<h2>How CAS helps you study in China</h2>'
            .'<p>CAS is an authorized agency. We check your documents against each university\'s current rules, apply for you, help with the X1 student visa and meet you on arrival. The study plan is free: tell us your goal and budget and an advisor sends a shortlist of universities, programs and scholarships that fit your grades.</p>'
            .'<h2>Study in China from your country</h2>'
            .$this->ul([
                $this->link('/site/study-in-china-for-us-students', 'Study in China for US students'),
                $this->link('/site/study-in-china-for-uk-students', 'Study in China for UK students'),
                $this->link('/site/study-in-china-for-canadian-students', 'Study in China for Canadian students'),
                $this->link('/site/study-in-china-for-australian-students', 'Study in China for Australian students'),
                $this->link('/site/study-in-china-for-european-students', 'Study in China for European students'),
                $this->link('/site/study-in-china-for-gulf-students', 'Study in China for students from the Gulf'),
            ])
            .'<h2>Popular guides</h2>'
            .$this->ul([
                $this->link('/site/news/csca-exam-china-entrance-test-international-students', 'CSCA exam: the China entrance test for international students'),
                $this->link('/site/news/china-x1-student-visa-guide', 'China student visa (X1) guide'),
                $this->link('/site/news/csc-scholarship-guide-how-to-apply', 'CSC scholarship: how to apply'),
                $this->link('/site/news/china-university-application-deadlines-2027-intakes', 'Application deadlines for the 2027 intakes'),
            ])
            .'<p>'.$this->link('/site/study-plan', 'Get a free study plan').' · '.$this->link('/site/contact', 'Talk to a counselor').'</p>';
    }

    private function universitiesBody(): string
    {
        $rows = University::where('status', 'active')->orderBy('name')->get(['name', 'slug', 'city', 'name_zh']);

        return '<h1>Universities in China for international students</h1><p>'.$rows->count().' universities with programs, tuition, application windows and scholarships.</p>'
            .$this->ul($rows->map(fn ($u) => $this->link('/site/universities/'.$u->slug, $u->name).($u->city ? ', '.e($u->city) : ''))->all());
    }

    private function citiesBody(): string
    {
        $cities = University::where('status', 'active')->whereNotNull('city')->get(['city'])->groupBy('city')->map->count()->sortDesc();

        return '<h1>Study in China by city</h1><p>Pick a city to see its universities, climate, transport and student life.</p>'
            .$this->ul($cities->map(fn ($n, $c) => $this->link('/site/cities/'.Str::slug($c), $c).' ('.$n.' universities)')->all());
    }

    private function mbbsBody(): string
    {
        // The full guide: written sections plus the approved universities and their tuition from the live catalog.
        $g = app(MbbsGuide::class)->data();
        $sections = function (array $list): string {
            $html = '';
            foreach ($list as $s) {
                $html .= '<h2>'.e($s['h']).'</h2>';
                foreach ($s['p'] ?? [] as $p) {
                    $html .= '<p>'.e($p).'</p>';
                }
                if (! empty($s['ul'])) {
                    $html .= $this->ul(array_map('e', $s['ul']));
                }
            }

            return $html;
        };
        $priced = array_filter($g['universities'], fn ($u) => $u['tuition'] !== null);
        $unpriced = array_filter($g['universities'], fn ($u) => $u['tuition'] === null);
        $place = fn (array $u) => e(implode(', ', array_unique(array_filter([$u['city'], $u['province']]))));

        $html = '<h1>MBBS in China</h1><p>'.e($g['intro']).'</p>'.$sections($g['before']);
        $html .= '<h2>'.e($g['fees']['h']).'</h2>';
        foreach ($g['fees']['p'] as $p) {
            $html .= '<p>'.e($p).'</p>';
        }
        if ($priced) {
            $html .= '<table><thead><tr><th>University</th><th>City</th><th>Tuition per year (CNY)</th></tr></thead><tbody>';
            foreach ($priced as $u) {
                $html .= '<tr><td>'.$this->link('/site/universities/'.$u['slug'], $u['name']).'</td><td>'.$place($u).'</td><td>'.number_format($u['tuition']).'</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($g['fees']['unpriced']) {
            $html .= '<p>'.e($g['fees']['unpriced']).'</p>';
        }
        if ($unpriced) {
            $html .= '<h2>'.($priced ? 'Other approved universities' : 'Approved universities').'</h2>'
                .$this->ul(array_map(fn ($u) => $this->link('/site/universities/'.$u['slug'], $u['name']).', '.$place($u), $unpriced));
        }
        if ($g['deadlines']['items']) {
            $html .= '<h2>'.e($g['deadlines']['h']).'</h2>';
            foreach ($g['deadlines']['p'] as $p) {
                $html .= '<p>'.e($p).'</p>';
            }
            $html .= $this->ul(array_map(fn ($d) => $this->link('/site/universities/'.$d['slug'], $d['name']).': '.e($d['intake']).', closes '.e($d['date']), $g['deadlines']['items']));
        }
        $html .= $sections($g['after']);
        if ($g['universities']) {
            $html .= '<h2>'.e($g['profiles']['h']).'</h2>';
            foreach ($g['profiles']['p'] as $p) {
                $html .= '<p>'.e($p).'</p>';
            }
            foreach (collect($g['universities'])->sortBy('name') as $u) {
                $html .= '<h3>'.$this->link('/site/universities/'.$u['slug'], $u['name'].' MBBS').'</h3><p>'.e($u['profile']).'</p>';
            }
        }
        if ($g['faq']) {
            $html .= '<h2>More questions about MBBS in China</h2>';
            foreach ($g['faq'] as $f) {
                $html .= '<h3>'.e($f['q']).'</h3><p>'.e($f['a']).'</p>';
            }
        }
        if ($g['links']) {
            $html .= '<h2>More MBBS in China guides</h2>'.$this->ul(array_map(fn ($l) => $this->link($l['path'], $l['title']), $g['links']));
        }

        return $html.($g['updated'] ? '<p>Last reviewed '.e($g['updated']).'.</p>' : '')
            .'<p>'.$this->link('/site/study-plan', 'Get a free study plan').' · '.$this->link('/site/contact', 'Talk to a counselor').'</p>';
    }

    private function cscBody(): string
    {
        $gov = Scholarship::where('scope', 'government')->where('status', 'active')->orderBy('name')->get(['name', 'coverage']);

        return '<h1>CSC Scholarship: the Chinese Government Scholarship</h1>'
            .'<p>The Chinese Government Scholarship (CSC) funds international students at Chinese universities. Awards are applied for online through the CSC Study in China system, usually through the Chinese embassy in your country or through a host university, and the opening date and deadline depend on the route.</p>'
            .'<h2>Two ways to apply</h2>'
            .'<p>Type A (bilateral program): you apply through your own government or the Chinese embassy in your country. Type B (university program): you apply directly to a participating Chinese university, which nominates candidates.</p>'
            .'<h2>What a CSC award can cover</h2>'
            .'<p>A full award can cover tuition, accommodation or an accommodation allowance, medical insurance and a monthly living allowance. Coverage and amounts differ by award and level and are set in each year\'s notice, so read the current notice before you count on a figure.</p>'
            .'<h2>Who can apply</h2>'
            .'<p>You must hold a non-Chinese passport and meet the health, age and study-level rules in the notice. Age limits differ by level, many programs set a minimum grade, and a language certificate is needed for English-taught courses.</p>'
            .'<h2>China-wide scholarships</h2>'
            .$this->ul($gov->map(fn ($s) => e($s->name).($s->coverage ? ': '.e($s->coverage) : ''))->all())
            .'<p>'.$this->link('/site/study-in-china-scholarships', 'Step-by-step scholarship guide').' · '.$this->link('/site/scholarships', 'All scholarships').' · '.$this->link('/site/programs', 'Find CSC-listed programs').'</p>';
    }

    private function scholarshipsBody(): string
    {
        $rows = Scholarship::where('status', 'active')->orderBy('name')->get(['name', 'coverage']);

        return '<h1>Scholarships to study in China</h1><p>Chinese Government (CSC), provincial and university scholarships for international students.</p>'
            .$this->ul($rows->map(fn ($s) => e($s->name).($s->coverage ? ': '.e($s->coverage) : ''))->all());
    }

    private function newsBody(): string
    {
        $rows = Post::where('status', 'published')->orderByDesc('published_at')->limit(30)->get(['title', 'slug', 'excerpt']);

        return '<h1>News and updates on studying in China</h1>'.$this->ul($rows->map(fn ($p) => $this->link('/site/news/'.$p->slug, $p->title).' — '.e($p->excerpt))->all());
    }

    /** @return list<array{title: string, items: list<array{q: string, a: string}>}> */
    /** @param array<string, mixed> $t */
    private function topic(array $t): array
    {
        $html = '<h1>'.e($t['h1']).'</h1><p><strong>'.e($t['answer']).'</strong></p><p>'.e($t['intro']).'</p>';
        if ($f = $t['facts']) {
            $line = 'On CAS right now: '.$f['programs'].' matching programs at '.$f['universities'].' universities.';
            if ($f['tuition']) {
                $line .= ' Public tuition runs from '.number_format($f['tuition']['min']).' to '.number_format($f['tuition']['max']).' CNY a year across '.$f['tuition']['programs'].' programs.';
            }
            $html .= '<p>'.e($line).'</p>';
            if ($f['deadlines']) {
                $html .= '<h2>Next application deadlines</h2>'.$this->ul(array_map(fn ($d) => $this->link('/site/universities/'.$d['slug'], $d['university']).': '.e($d['date']), $f['deadlines']));
            }
        }
        foreach ($t['sections'] as $s) {
            $html .= '<h2>'.e($s['h']).'</h2>';
            foreach ($s['p'] ?? [] as $p) {
                $html .= '<p>'.e($p).'</p>';
            }
            if (! empty($s['ul'])) {
                $html .= $this->ul(array_map('e', $s['ul']));
            }
        }
        $entities = [];
        if ($t['faq']) {
            $html .= '<h2>Frequently asked questions</h2>';
            foreach ($t['faq'] as $f) {
                $html .= '<h3>'.e($f['q']).'</h3><p>'.e($f['a']).'</p>';
                $entities[] = ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]];
            }
        }
        $html .= '<h2>Related</h2>'.$this->ul(array_map(fn ($l) => $this->link($l['path'], $l['title']), $t['related_links']))
            .'<p>'.$this->link('/site/programs?q='.urlencode((string) $t['search']), 'Find programs').' · '.$this->link('/site/study-plan', 'Get a free study plan').' · '.$this->link('/site/contact', 'Talk to a counselor').'</p>';

        $canonical = '/site/'.$t['slug'];
        $html .= '<p>Last reviewed '.e($t['updated']).'.</p>';
        $ld = [['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => $t['h1'], 'description' => $t['description'], 'dateModified' => $t['updated'], 'publisher' => ['@type' => 'Organization', 'name' => config('seo.site_name')]]];
        if ($entities) {
            $ld[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
        }

        return $this->page($t['title'], $t['description'], $canonical, jsonLd: $ld, crumbs: [['Home', '/'], [$t['h1'], $canonical]], body: $html);
    }

    private function faqData(): array
    {
        $path = database_path('data/faq.json');

        return is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
    }

    private function faqBody(string $title): string
    {
        $html = '<h1>'.e($title).'</h1>';
        foreach ($this->faqData() as $group) {
            $html .= '<h2>'.e($group['title']).'</h2>';
            foreach ($group['items'] as $item) {
                $html .= '<h3>'.e($item['q']).'</h3><p>'.e($item['a']).'</p>';
            }
        }

        return $html.'<p>'.$this->link('/', 'Home').' · '.$this->link('/site/study-plan', 'Get a free study plan').' · '.$this->link('/site/contact', 'Contact CAS').'</p>';
    }

    /** @return array<string, mixed>|null */
    private function faqJsonLd(): ?array
    {
        $entities = [];
        foreach ($this->faqData() as $group) {
            foreach ($group['items'] as $item) {
                $entities[] = ['@type' => 'Question', 'name' => $item['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']]];
            }
        }

        return $entities ? ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities] : null;
    }

    /**
     * The text a main page shows to visitors (why China, services, about, pricing, partner), printed for crawlers
     * that do not run the page script. Built from the website copy by database/data/build_page_text.py.
     */
    private function textBody(string $path): ?string
    {
        static $pages = null;
        if ($pages === null) {
            $file = database_path('data/page_text.json');
            $pages = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        }
        $page = $pages[$path] ?? null;
        if (! $page) {
            return null;
        }

        $html = '<h1>'.e($page['h1']).'</h1><p>'.e($page['intro']).'</p>';
        foreach ($page['sections'] as $s) {
            $html .= '<h2>'.e($s['h']).'</h2>';
            foreach ($s['p'] ?? [] as $p) {
                $html .= '<p>'.e($p).'</p>';
            }
            if (! empty($s['ul'])) {
                $html .= $this->ul(array_map('e', $s['ul']));
            }
        }

        return $html.'<p>'.implode(' · ', array_map(fn ($l) => $this->link($l[0], $l[1]), $page['links'] ?? [])).'</p>';
    }

    /** The program finder as text: what the catalog holds today, by level and teaching language, and where to start. */
    private function programsBody(): string
    {
        $facts = cache()->remember('seo.programs_body.v1', now()->addMinutes(30), function () {
            $base = fn () => Program::query()->where('status', 'active')->where('registry_only', false)->whereHas('university', fn ($q) => $q->where('status', 'active'));

            return [
                'total' => $base()->count(),
                'universities' => $base()->distinct()->count('university_id'),
                'levels' => $base()->selectRaw('level, count(*) as total')->groupBy('level')->pluck('total', 'level')->all(),
                'english' => $base()->where('teaching_language', 'English')->count(),
                'chinese' => $base()->where('teaching_language', 'Chinese')->count(),
                'top' => University::query()->where('status', 'active')
                    ->withCount(['programs as listed_programs' => fn ($q) => $q->where('status', 'active')->where('registry_only', false)])
                    ->orderByDesc('listed_programs')->orderBy('name')->limit(20)->get(['name', 'slug', 'city'])
                    ->filter(fn ($u) => $u->listed_programs > 0)
                    ->map(fn ($u) => ['name' => $u->name, 'slug' => $u->slug, 'city' => $u->city, 'programs' => $u->listed_programs])->values()->all(),
            ];
        });

        $labels = ['bachelor' => "Bachelor's degrees", 'master' => "Master's degrees", 'phd' => 'Doctoral (PhD) degrees', 'non_degree' => 'Non-degree and Chinese language programs', 'diploma' => 'Diploma programs'];
        $levels = [];
        foreach ($labels as $level => $label) {
            if (($facts['levels'][$level] ?? 0) > 0) {
                $levels[] = e($label).': '.number_format($facts['levels'][$level]).' programs';
            }
        }

        $html = '<h1>Find programs to study in China</h1>'
            .'<p>Search the CAS catalog by degree level, teaching language and yearly budget. It lists '.number_format($facts['total']).' programs for international students at '.number_format($facts['universities']).($facts['universities'] === 1 ? ' university' : ' universities and colleges').' in China, and each program page shows its tuition, duration and application window where the university has published them.</p>';
        if ($levels) {
            $html .= '<h2>Programs by degree level</h2>'.$this->ul($levels);
        }
        $html .= '<h2>Programs by teaching language</h2>'.$this->ul(array_filter([
            $facts['english'] > 0 ? number_format($facts['english']).' programs taught in English' : null,
            $facts['chinese'] > 0 ? number_format($facts['chinese']).' programs taught in Chinese' : null,
        ]));
        $html .= '<h2>Popular searches</h2>'.$this->ul(array_map(fn ($t) => $this->link('/site/'.$t['slug'], $t['title']), array_slice($this->topics->index(), 0, 22)));
        if ($facts['top']) {
            $html .= '<h2>Universities with the most programs</h2>'.$this->ul(array_map(fn ($u) => $this->link('/site/universities/'.$u['slug'], $u['name']).($u['city'] ? ', '.e($u['city']) : '').' ('.number_format($u['programs']).' programs)', $facts['top']));
        }

        return $html.'<p>'.$this->link('/site/universities', 'All universities').' · '.$this->link('/site/scholarships', 'Scholarships').' · '.$this->link('/site/study-plan', 'Get a free study plan').'</p>';
    }

    /**
     * Where the university is: what its city is like (from the city profile, when one exists) and, when the city
     * has few other universities, others in the same province. Gives small college pages text of their own.
     */
    private function placeSection(University $u, int $inCityNeighbours): string
    {
        if (! $u->city) {
            return '';
        }
        $html = '';
        $profile = CityProfile::query()->where('slug', Str::slug($u->city))->first();
        if ($profile && $profile->summary) {
            $html .= '<h2>Studying in '.e($u->city).'</h2><p>'.e(Str::before($profile->summary, "\n\n")).'</p>';
        }

        if ($u->province && $inCityNeighbours < 3) {
            $inProvince = University::where('status', 'active')->where('province', $u->province)->where('id', '!=', $u->id)->where('city', '!=', $u->city)
                ->orderByDesc('moe_listed')->orderBy('name')->limit(8)->get(['name', 'slug', 'city']);
            if ($inProvince->isNotEmpty()) {
                $html .= '<h2>Other universities in '.e($u->province).'</h2>'.$this->ul($inProvince->map(fn ($n) => $this->link('/site/universities/'.$n->slug, $n->name).($n->city ? ', '.e($n->city) : ''))->all());
            }
        }

        return $html;
    }

    private function simpleBody(string $title, string $description): string
    {
        return '<h1>'.e($title).'</h1><p>'.e($description).'</p><p>'.$this->link('/', 'Home').' · '.$this->link('/site/universities', 'Universities').' · '.$this->link('/site/programs', 'Programs').'</p>';
    }

    /** History, places to visit, climate and the rest, as plain HTML: the first paragraphs of each group. */
    private function cityProfileText(CityProfile $profile): string
    {
        $labels = ['history' => 'History', 'places' => 'Places to visit and historic sites', 'geography' => 'Geography and climate', 'economy' => 'Economy', 'culture' => 'Culture and food', 'education' => 'Education', 'transport' => 'Getting around', 'people' => 'People'];
        $html = '';
        foreach ($labels as $group => $label) {
            $paragraphs = collect($profile->sections ?? [])->where('group', $group)
                ->flatMap(fn ($s) => collect($s['blocks'] ?? [])->where('t', 'p')->pluck('x'))->take(2);
            if ($paragraphs->isEmpty()) {
                continue;
            }
            $html .= '<h2>'.e($label).'</h2>'.$paragraphs->map(fn ($p) => '<p>'.e($p).'</p>')->implode('');
        }

        return $html.($profile->source_url ? '<p>Source: Wikipedia (CC BY-SA 4.0).</p>' : '');
    }

    private function cityText(?University $u): string
    {
        if (! $u) {
            return '';
        }
        $html = '';
        foreach (($u->overview ?? []) as $section) {
            if (! in_array($section['h'] ?? '', ['Geography', 'Climate', 'Economy', 'Culture', 'Transport', 'Transportation'], true) || ! ($section['blocks'] ?? [])) {
                continue;
            }
            $html .= '<h2>'.e($section['h']).'</h2>';
            foreach (array_slice($section['blocks'], 0, 3) as $b) {
                if ($b['t'] === 'p') {
                    $html .= '<p>'.e($b['x']).'</p>';
                }
            }
        }

        return $html;
    }

    // ---------------------------------------------------------------- shared

    /**
     * @param  list<array<string, mixed>>  $jsonLd
     * @param  list<array{0:string,1:string}>  $crumbs
     * @return array<string, mixed>
     */
    private function page(string $title, ?string $description, string $canonical, ?string $image = null, array $jsonLd = [], array $crumbs = [], string $body = '', bool $noindex = false, int $status = 200, string $type = 'website', bool $follow = false): array
    {
        if ($crumbs) {
            $jsonLd[] = [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $this->abs($c[1])], $crumbs, array_keys($crumbs)),
            ];
        }

        return [
            'status' => $status,
            // The home page leads with the full company name, so it is the name search engines show for the site.
            'title' => $canonical === '/' ? config('seo.site_name').' | '.$title : (in_array($title, ['CAS', config('seo.site_name')], true) || $noindex ? $title : $title.' | CAS'),
            'description' => $description,
            'canonical' => $this->abs($canonical),
            'image' => $image ?: $this->abs(config('seo.default_image')),
            'noindex' => $noindex,
            'follow' => $follow,
            'type' => $type,
            'jsonLd' => $jsonLd,
            'body' => $body,
        ];
    }

    /** @return array<string, mixed> */
    private function organization(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'EducationalOrganization',
            // The company, not the website: Google reads the site name from the WebSite data below.
            'name' => config('seo.short_name'),
            'alternateName' => config('seo.alternate_names'),
            'url' => $this->abs('/'),
            'logo' => $this->abs('/cas-logo-copy.png'),
            'foundingDate' => '2012',
            'description' => 'Authorized agency placing international students into Chinese universities.',
            'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Dalian', 'addressRegion' => 'Liaoning', 'addressCountry' => 'CN'],
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'admissions',
                'email' => 'info@cas.moe',
                'telephone' => '+86 176 4041 2827',
                'availableLanguage' => ['English', 'Chinese'],
            ]],
            'sameAs' => [
                'https://www.facebook.com/share/1F7EUukSv2/',
                'https://www.linkedin.com/in/consultancy-for-abroad-study-cas-39b4a282/',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => config('seo.site_name'),
            'alternateName' => config('seo.alternate_names'),
            'url' => $this->abs('/'),
            'potentialAction' => ['@type' => 'SearchAction', 'target' => $this->abs('/site/universities').'?q={search_term_string}', 'query-input' => 'required name=search_term_string'],
        ];
    }

    private function abs(string $path): string
    {
        return config('seo.site_url').($path === '/' ? '/' : $path);
    }

    private function absolute(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        return preg_match('#^https?://#i', $url) ? $url : config('seo.site_url').$url;
    }

    /** @param list<string> $options first option that fits 60 characters (with " | CAS") wins */
    private function fit(array $options, bool $clip = true): string
    {
        foreach ($options as $o) {
            if (mb_strlen($o) <= 54) {
                return $o;
            }
        }

        // A name is never cut in the middle when the caller says so: a long title is better than a broken name.
        return $clip ? $this->clip(end($options), 54) : end($options);
    }

    /** A title kept whole up to $max characters; longer ones are cut at a word boundary, never mid-word and without an ellipsis. */
    private function wholeWords(string $title, int $max): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', strip_tags($title)));
        if (mb_strlen($title) <= $max) {
            return $title;
        }
        $cut = mb_substr($title, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space ? mb_substr($cut, 0, $space) : $cut, ' ,.;:-');
    }

    private function clip(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)));

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1), ' ,.;:-').'…';
    }

    private function crumbLabel(string $path, string $title): string
    {
        return ucwords(str_replace(['site/', '-'], ['', ' '], $path));
    }

    private function link(string $href, string $label): string
    {
        return '<a href="'.e($href).'">'.e($label).'</a>';
    }

    /** @param list<string> $items already-escaped HTML */
    private function ul(array $items): string
    {
        return '<ul>'.implode('', array_map(fn ($i) => '<li>'.$i.'</li>', $items)).'</ul>';
    }
}
