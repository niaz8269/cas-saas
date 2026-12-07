<?php

use App\Models\Program;
use App\Models\University;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['seo.site_url' => 'https://example.test', 'seo.index_path' => '/nonexistent']);
    cache()->flush();
});

it('builds the MBBS in China guide from the catalog: fee table, ranges and written sections', function () {
    $cheap = University::factory()->create(['name' => 'Cheap Medical University', 'slug' => 'cheap-med', 'status' => 'active', 'moe_listed' => true, 'city' => 'Nantong', 'province' => 'Jiangsu']);
    $dear = University::factory()->create(['name' => 'Dear Medical University', 'slug' => 'dear-med', 'status' => 'active', 'moe_listed' => true, 'city' => 'Shanghai', 'province' => 'Shanghai']);
    $hidden = University::factory()->create(['name' => 'Hidden Fee University', 'slug' => 'hidden-med', 'status' => 'active', 'moe_listed' => true, 'city' => 'Harbin', 'province' => 'Heilongjiang']);
    University::factory()->create(['name' => 'Not Approved University', 'slug' => 'not-approved', 'status' => 'active', 'moe_listed' => false]);

    $mbbs = ['name' => 'Clinical Medicine (MBBS)', 'level' => 'bachelor', 'teaching_language' => 'English', 'status' => 'active', 'registry_only' => false, 'currency' => 'CNY'];
    $public = ['tuition_fee' => ['public', 'student', 'agent', 'counselor']];
    Program::factory()->create($mbbs + ['university_id' => $cheap->id, 'tuition_fee' => 26000, 'visibility' => $public]);
    Program::factory()->create($mbbs + ['university_id' => $dear->id, 'tuition_fee' => 75000, 'visibility' => $public]);
    // A Chinese-taught course and a fee the catalog hides from the public never reach the table.
    Program::factory()->create(['teaching_language' => 'Chinese', 'tuition_fee' => 9000, 'visibility' => $public] + $mbbs + ['university_id' => $dear->id]);
    Program::factory()->create($mbbs + ['university_id' => $hidden->id, 'tuition_fee' => 12000, 'visibility' => ['tuition_fee' => ['agent']]]);

    $data = getJson('/api/v1/public/mbbs-guide')->assertOk()->json('data');
    expect(array_column($data['universities'], 'slug'))->toBe(['cheap-med', 'dear-med', 'hidden-med'])
        ->and(array_column($data['universities'], 'tuition'))->toBe([26000, 75000, null])
        ->and($data['intro'])->toContain('the 3 approved universities')
        ->and($data['fees']['p'][1])->toContain('26,000 CNY to 75,000 CNY')
        ->and($data['fees']['unpriced'])->toContain('other 1 approved');

    $html = get('/site/mbbs-in-china')->assertOk()->getContent();
    expect($html)->toContain('<h2>MBBS in China fee structure 2027</h2>')
        ->toContain('<td><a href="/site/universities/cheap-med">Cheap Medical University</a></td><td>Nantong, Jiangsu</td><td>26,000</td>')
        ->toContain('<td>Shanghai</td><td>75,000</td>')
        ->toContain('<h2>Other approved universities</h2>')
        ->toContain('Hidden Fee University')
        ->toContain('<h2>Drawbacks to weigh before you decide</h2>')
        ->toContain('/site/mbbs-in-china-for-pakistani-students')
        ->not->toContain('12,000')
        ->not->toContain('Not Approved University');
});

it('leaves the fee sentences out when no tuition is published', function () {
    University::factory()->create(['slug' => 'only-med', 'status' => 'active', 'moe_listed' => true]);

    $data = getJson('/api/v1/public/mbbs-guide')->assertOk()->json('data');
    expect($data['fees']['p'])->toBe([])->and(json_encode($data))->not->toContain('0 to 0');
});
