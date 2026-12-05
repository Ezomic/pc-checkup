<?php

declare(strict_types=1);

use App\Actions\Machines\ImportReport;
use App\Models\Machine;
use App\Models\Report;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

function storedMarkdown(string $freeDisk = '3%'): string
{
    return "# Checkup\n\n- Format: 1\n- Script version: 7\n- Model: MacBook Pro (MacBookPro18,1)\n- macOS: 14.5 (23F79)\n- Memory: 16 GB\n- Free disk: {$freeDisk}\n- Serial: C02STORED111\n\n## Storage (boot volume)\n\n```\n   Solid State:               Yes\n```\n";
}

/**
 * @return array<string, mixed>
 */
function storedAttention(User $user): array
{
    $found = [];

    actingAs($user)->get('/machines')->assertOk()->assertInertia(function ($page) use (&$found): void {
        $found = $page->toArray()['props']['needsAttention'];
    });

    return $found;
}

/**
 * @return array<string, mixed>
 */
function storedHistoryRow(User $user, Machine $machine): array
{
    return actingAs($user)->get("/machines/{$machine->id}/history")->assertOk()->viewData('page')['props']['scans']['data'][0];
}

beforeEach(fn () => CarbonImmutable::setTestNow('2026-11-06 12:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

it('stores the analysis when a report is imported', function () {
    $report = app(ImportReport::class)->handle(User::factory()->create(), storedMarkdown());
    $stored = Report::query()->findOrFail($report->id);

    expect($stored->script_version)->toBe('7')
        ->and($stored->free_disk)->toBe('3%')
        ->and($stored->verdict)->toBe('Repair')
        ->and($stored->attention)->toContain(['level' => 'urgent', 'text' => 'Only 3% of the drive is free', 'filter' => null]);
});

it('reads the stored reasons and verdict without parsing the markdown again', function () {
    $user = User::factory()->create();
    $report = app(ImportReport::class)->handle($user, storedMarkdown());
    DB::table('reports')->where('id', $report->id)->update([
        'markdown' => 'not a report',
        'verdict' => 'Replace',
        'attention' => json_encode([['level' => 'soon', 'text' => 'Stored reason', 'filter' => 'backup']]),
    ]);

    $attention = storedAttention($user);

    expect($attention['rows'][0]['reasons'])->toBe([['level' => 'soon', 'text' => 'Stored reason']])
        ->and(collect($attention['filters'])->firstWhere('key', 'backup')['count'])->toBe(1);

    $machine = Machine::query()->findOrFail($report->machine_id);
    expect(storedHistoryRow($user, $machine))->toMatchArray(['verdict' => 'Replace', 'script_version' => '7', 'free_disk' => '3%']);
});

it('analyses a report from before the columns existed on its first read, once', function () {
    $user = User::factory()->create();
    $machine = Machine::factory()->for($user)->create();
    $report = Report::factory()->for($machine)->create(['markdown' => storedMarkdown(), 'created_at' => CarbonImmutable::now()->subDay()]);

    $updated = $report->refresh()->updated_at;
    expect($report->attention)->toBeNull();
    $this->travel(1)->hour();

    expect(storedAttention($user)['rows'][0]['reasons'])->toContain(['level' => 'urgent', 'text' => 'Only 3% of the drive is free'])
        ->and($report->refresh()->attention)->not->toBeNull()
        ->and($report->updated_at?->equalTo($updated))->toBeTrue();
});

it('fills missing history fields on first read', function () {
    $user = User::factory()->create();
    $machine = Machine::factory()->for($user)->create();
    Report::factory()->for($machine)->create(['markdown' => storedMarkdown('42%')]);

    expect(storedHistoryRow($user, $machine))->toMatchArray(['script_version' => '7', 'free_disk' => '42%']);
});

it('backfills reports without a stored analysis, and redoes all of them with --all', function () {
    $machine = Machine::factory()->create(['device_type' => 'laptop']);
    $fresh = Report::factory()->for($machine)->create(['markdown' => storedMarkdown()]);
    $done = Report::factory()->for($machine)->create(['markdown' => storedMarkdown('60%')]);
    $done->forceFill(['attention' => [], 'free_disk' => 'old'])->save();
    $gone = Report::factory()->create(['markdown' => storedMarkdown()]);
    $gone->delete();

    artisan('reports:analyse')->expectsOutputToContain('Analysed 2 reports.')->assertSuccessful();

    expect($fresh->refresh()->free_disk)->toBe('3%')
        ->and(Report::withTrashed()->findOrFail($gone->id)->attention)->not->toBeNull()
        ->and($done->refresh()->free_disk)->toBe('old');

    artisan('reports:analyse --all')->expectsOutputToContain('Analysed 3 reports.')->assertSuccessful();

    expect($done->refresh()->free_disk)->toBe('60%');
});

it('clears the stored analysis when redaction rewrites a report', function () {
    $report = app(ImportReport::class)->handle(User::factory()->create(), storedMarkdown());
    DB::table('reports')->where('id', $report->id)->update(['markdown' => storedMarkdown()."- Password: hunter2\n"]);

    expect($report->refresh()->attention)->not->toBeNull();

    artisan('reports:redact')->assertSuccessful();

    expect($report->refresh()->attention)->toBeNull();
});
