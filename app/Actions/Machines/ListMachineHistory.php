<?php

declare(strict_types=1);

namespace App\Actions\Machines;

use App\Models\Machine;
use App\Models\Report;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @phpstan-type Row array{id: int, created_at: string|null, kind: string, script_version: string|null, ran_as_admin: bool|null, free_disk: string|null, flags_count: int, verdict: string|null}
 */
final readonly class ListMachineHistory
{
    public const int PER_PAGE = 50;

    private const array COLUMNS = ['id', 'machine_id', 'created_at', 'kind', 'ran_as_admin', 'flags', 'script_version', 'free_disk', 'verdict', 'attention'];

    public function __construct(private AnalyseReport $analyse) {}

    /**
     * @return LengthAwarePaginator<int, Row>
     */
    public function handle(Machine $machine): LengthAwarePaginator
    {
        return $machine->reports()->select(self::COLUMNS)->latest()->latest('id')->paginate(self::PER_PAGE)
            ->through(fn (Report $report): array => $this->row($report->attention === null ? $this->analyse->handle($report, $machine->device_type) : $report));
    }

    /**
     * @return Row
     */
    private function row(Report $report): array
    {
        return [
            'id' => $report->id,
            'created_at' => $report->created_at?->toJSON(),
            'kind' => $report->kind->value,
            'script_version' => $report->script_version,
            'ran_as_admin' => $report->ran_as_admin,
            'free_disk' => $report->free_disk,
            'flags_count' => count($report->flags),
            'verdict' => $report->verdict,
        ];
    }
}
