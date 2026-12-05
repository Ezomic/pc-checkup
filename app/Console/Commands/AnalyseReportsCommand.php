<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Machines\AnalyseReport;
use App\Models\Report;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AnalyseReportsCommand extends Command
{
    protected $signature = 'reports:analyse
        {--all : Also redo reports that were analysed before, after the analysis itself changed}';

    protected $description = 'Store the attention reasons, verdict, script version and free disk of reports, soft deleted ones included';

    public function handle(AnalyseReport $analyse): int
    {
        $count = 0;

        Report::withTrashed()
            ->unless((bool) $this->option('all'), fn (Builder $query): Builder => $query->whereNull('attention'))
            ->with(['machine' => fn (BelongsTo $query): BelongsTo => $query->withTrashed()->select(['id', 'device_type'])])
            ->lazyById(100)
            ->each(function (Report $report) use ($analyse, &$count): void {
                $analyse->handle($report, $report->machine?->device_type);
                $count++;
            });

        $this->components->info("Analysed {$count} reports.");

        return self::SUCCESS;
    }
}
