<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Machines\AnalyseReport;
use App\Enums\AttentionFilter;
use App\Enums\AttentionLevel;
use App\Models\Machine;
use App\Models\Report;
use App\Models\User;
use App\Services\Reports\ReportFreshness;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Date;

/**
 * Reads the reasons stored on each newest report when it was imported, so a page load never
 * parses report markdown. A report from before they were stored is analysed once, on first read.
 *
 * @phpstan-type Reason array{level: 'urgent'|'soon', text: string}
 * @phpstan-type Tagged array{level: 'urgent'|'soon', text: string, filter: AttentionFilter|null}
 * @phpstan-type Item array{id: int, name: string, client: array{id: int, name: string}|null, level: 'urgent'|'soon', reasons: list<Reason>, reason_count: int}
 * @phpstan-type Filter array{key: string, label: string, count: int}
 * @phpstan-type Overview array{total: int, urgent: int, rows: list<Item>, showing_all: bool, filter: string|null, filters: list<Filter>}
 */
final readonly class NeedsAttention
{
    public const int RESCAN_AFTER_DAYS = 180;

    public const int NEW_MACHINE_GRACE_DAYS = 7;

    public const int MAX_REASONS = 2;

    public const int LIST_LIMIT = 20;

    public const array REPORT_COLUMNS = ['reports.id', 'reports.machine_id', 'reports.created_at', 'reports.verdict', 'reports.attention'];

    public function __construct(
        private ReportFreshness $freshness,
        private AnalyseReport $analyse,
    ) {}

    /**
     * @return Overview
     */
    public function handle(User $user, bool $all, ?AttentionFilter $filter = null): array
    {
        $items = [];
        $counts = array_fill_keys(array_column(AttentionFilter::cases(), 'value'), 0);

        foreach ($user->machines()->with(['newestReport' => fn (HasOne $query): HasOne => $query->select(self::REPORT_COLUMNS), 'client:id,name'])->get() as $machine) {
            $reasons = $this->analyse($machine, $machine->newestReport)['reasons'];
            $filters = array_unique(array_filter(array_map(fn (array $reason): ?string => $reason['filter']?->value, $reasons)));

            foreach ($filters as $key) {
                $counts[$key]++;
            }

            if ($reasons !== [] && ($filter === null || in_array($filter->value, $filters, true))) {
                $items[] = $this->item($machine, $reasons, $filter);
            }
        }

        usort($items, fn (array $a, array $b): int => [AttentionLevel::from($a['level'])->rank(), $b['reason_count'], mb_strtolower($a['name']), $a['id']]
            <=> [AttentionLevel::from($b['level'])->rank(), $a['reason_count'], mb_strtolower($b['name']), $b['id']]);

        return [
            'total' => count($items),
            'urgent' => count(array_filter($items, fn (array $item): bool => $item['level'] === AttentionLevel::Urgent->value)),
            'rows' => $all ? $items : array_slice($items, 0, self::LIST_LIMIT),
            'showing_all' => $all,
            'filter' => $filter?->value,
            'filters' => array_map(fn (AttentionFilter $case): array => ['key' => $case->value, 'label' => $case->label(), 'count' => $counts[$case->value]], AttentionFilter::cases()),
        ];
    }

    /**
     * @return array{level: 'urgent'|'soon'|'fine', reasons: list<Reason>, reason_count: int, verdict: string|null}
     */
    public function assess(Machine $machine): array
    {
        $analysis = $this->analyse($machine, $machine->newestReport);
        $reasons = $analysis['reasons'];

        return [
            'level' => $reasons[0]['level'] ?? 'fine',
            'reasons' => $this->shown($reasons, null),
            'reason_count' => count($reasons),
            'verdict' => $analysis['verdict'],
        ];
    }

    /**
     * @param  non-empty-list<Tagged>  $reasons
     * @return Item
     */
    private function item(Machine $machine, array $reasons, ?AttentionFilter $filter): array
    {
        return [
            'id' => $machine->id,
            'name' => $machine->name ?? $machine->model ?? 'Unnamed machine',
            'client' => $machine->client?->only(['id', 'name']),
            'level' => $reasons[0]['level'],
            'reasons' => $this->shown($reasons, $filter),
            'reason_count' => count($reasons),
        ];
    }

    /**
     * The reasons that match the filter go first, so a filtered row always shows why it is there.
     *
     * @param  list<Tagged>  $reasons
     * @return list<Reason>
     */
    private function shown(array $reasons, ?AttentionFilter $filter): array
    {
        if ($filter !== null) {
            usort($reasons, fn (array $a, array $b): int => ($b['filter'] === $filter) <=> ($a['filter'] === $filter));
        }

        return array_map(fn (array $reason): array => ['level' => $reason['level'], 'text' => $reason['text']], array_slice($reasons, 0, self::MAX_REASONS));
    }

    /**
     * @return array{reasons: list<Tagged>, verdict: string|null}
     */
    private function analyse(Machine $machine, ?Report $report): array
    {
        if ($report === null) {
            return ['reasons' => $this->unscanned($machine), 'verdict' => null];
        }

        if ($report->attention === null) {
            $report = $this->analyse->handle($report, $machine->device_type);
        }

        $reasons = array_map(fn (array $reason): array => [...$reason, 'filter' => $reason['filter'] === null ? null : AttentionFilter::tryFrom($reason['filter'])], $report->attention ?? []);

        if ($this->freshness->isOlderThan($report, self::RESCAN_AFTER_DAYS)) {
            $reasons[] = ['level' => AttentionLevel::Soon->value, 'text' => 'Last scanned more than 6 months ago', 'filter' => AttentionFilter::Stale];
        }

        usort($reasons, fn (array $a, array $b): int => AttentionLevel::from($a['level'])->rank() <=> AttentionLevel::from($b['level'])->rank());

        return ['reasons' => $reasons, 'verdict' => $report->verdict];
    }

    /**
     * @return list<Tagged>
     */
    private function unscanned(Machine $machine): array
    {
        $grown = $machine->created_at?->lessThan(Date::now()->subDays(self::NEW_MACHINE_GRACE_DAYS));

        return $grown === true ? [['level' => AttentionLevel::Soon->value, 'text' => 'No scan yet', 'filter' => null]] : [];
    }
}
