<?php

declare(strict_types=1);

namespace App\Actions\Machines;

use App\Models\Report;
use App\Services\Reports\ReportAttention;
use App\Services\Reports\ReportFacts;
use App\Services\Reports\ReportParser;

/**
 * Stores what the machine list and the history read from a report, so they never parse the
 * markdown on a page load. A report loaded without its markdown is fetched again in full.
 */
final readonly class AnalyseReport
{
    public function __construct(private ReportAttention $attention, private ReportFacts $facts, private ReportParser $parser) {}

    public function handle(Report $report, ?string $deviceType): Report
    {
        if (! array_key_exists('markdown', $report->getAttributes())) {
            $report = Report::withTrashed()->findOrFail($report->id);
        }

        $assessed = $this->attention->of($report, $deviceType);

        $report->forceFill([
            'script_version' => $this->parser->parse($report->markdown)->scriptVersion,
            'free_disk' => $this->facts->from($report->markdown)['free_disk'],
            'verdict' => $assessed['verdict'],
            'attention' => array_map(fn (array $reason): array => [...$reason, 'filter' => $reason['filter']?->value], $assessed['reasons']),
        ]);

        Report::withoutTimestamps(fn (): bool => $report->save());

        return $report;
    }
}
