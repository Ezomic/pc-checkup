<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\AttentionFilter;
use App\Enums\AttentionLevel;
use App\Enums\FlagSeverity;
use App\Models\Report;
use App\Services\Flags\FlagAdvisor;
use App\Services\NeedsAttention;

/**
 * What one report says needs attention, apart from how long ago it was taken.
 *
 * @phpstan-import-type Card from ReportDetails
 * @phpstan-import-type Tagged from NeedsAttention
 */
final readonly class ReportAttention
{
    public const int URGENT_DISK_FREE_PERCENT = 5;

    public const int SOON_DISK_FREE_PERCENT = 10;

    public const int OLD_MACHINE_YEARS = 7;

    public const string BROKEN_REPORT = 'The latest report looks broken';

    private const string COVERED_FLAGS = '/end of support|out of security support|^Only about \d+% of (?:drive|disk)|^Battery /';

    private const string DRIVE_FLAGS = '/^Disk (?:SMART status|.+? (?:health|status)) is |disk error event|SSD wear is /';

    private const string NO_BACKUP_FLAG = '/^No backup was found/';

    public function __construct(
        private ReportDetails $details,
        private ReportFacts $facts,
        private FlagAdvisor $advisor,
        private ReportHealth $health,
    ) {}

    /**
     * @return array{reasons: list<Tagged>, verdict: string|null}
     */
    public function of(Report $report, ?string $deviceType): array
    {
        $built = $this->details->build($report->markdown, $report->flags, $deviceType);
        $cards = array_column($built['cards'], null, 'id');

        $sections = ReportSections::parse($report->markdown);
        $drives = new ReportDriveHealth;
        $security = new ReportWindowsSecurity;

        $reasons = array_values(array_filter([
            $this->health->problems($report->markdown, $built['failed']) === [] ? null : $this->reason(AttentionLevel::Soon, self::BROKEN_REPORT),
            $this->operatingSystem($report->flags),
            ...$this->battery($cards),
            $this->disk($this->facts->from($report->markdown)['free_disk']),
            $this->verdict($cards),
            $this->backup($cards, $report->flags),
            $this->age($sections),
            ...$this->tagged($drives->reasons($sections), AttentionFilter::Drive),
            ...$this->tagged($security->reasons($sections), null),
            ...$this->tagged((new ReportUpdates)->reasons($sections), null),
            ...$this->tagged((new ReportNetworkSettings)->reasons($sections), null),
            ...$this->tagged((new ReportAntivirusProducts)->reasons($sections), null),
            ...$this->tagged((new ReportRemoteAccess)->reasons($sections), null),
            ...$this->tagged((new ReportActivationBitLocker)->reasons($sections), null),
            ...$this->flags($report->flags, [...$drives->coveredFlags($sections), ...$security->coveredFlags($sections)]),
        ]));

        usort($reasons, fn (array $a, array $b): int => AttentionLevel::from($a['level'])->rank() <=> AttentionLevel::from($b['level'])->rank());

        return ['reasons' => $reasons, 'verdict' => ReportVerdict::outcome($cards['verdict']['rows'] ?? [])];
    }

    /**
     * @param  list<string>  $flags
     * @return Tagged|null
     */
    private function operatingSystem(array $flags): ?array
    {
        $unsupported = array_filter($flags, fn (string $flag): bool => preg_match(FlagAdvisor::UNSUPPORTED_OS, $flag) === 1) !== [];

        return $unsupported ? $this->reason(AttentionLevel::Urgent, 'The operating system no longer gets security updates', AttentionFilter::UnsupportedOs) : null;
    }

    /**
     * @return Tagged|null
     */
    private function age(ReportSections $sections): ?array
    {
        $age = ReportMachineAge::of($sections);

        if ($age === null || $age['years'] < self::OLD_MACHINE_YEARS) {
            return null;
        }

        $text = $age['source'] === 'model' ? "About {$age['years']} years old" : "At least {$age['years']} years old, going by its firmware date";

        return $this->reason(AttentionLevel::Soon, $text, AttentionFilter::Age);
    }

    /**
     * @param  array<string, Card>  $cards
     * @return list<Tagged>
     */
    private function battery(array $cards): array
    {
        $worn = array_filter($cards['battery']['rows'] ?? [], fn (array $row): bool => $row['label'] === 'Condition' && $row['tone'] === 'bad') !== [];
        $weak = array_filter($cards['verdict']['rows'] ?? [], fn (array $row): bool => str_starts_with($row['label'], 'The battery')) !== [];

        return match (true) {
            $worn => [$this->reason(AttentionLevel::Urgent, 'The battery needs service or replacing')],
            $weak => [$this->reason(AttentionLevel::Soon, 'The battery is getting weak')],
            default => [],
        };
    }

    /**
     * @return Tagged|null
     */
    private function disk(?string $freeDisk): ?array
    {
        if ($freeDisk === null || preg_match('/^(\d{1,3})%$/', $freeDisk, $match) !== 1 || (int) $match[1] > 100) {
            return null;
        }

        $free = (int) $match[1];
        $text = "Only {$free}% of the drive is free";

        return match (true) {
            $free < self::URGENT_DISK_FREE_PERCENT => $this->reason(AttentionLevel::Urgent, $text),
            $free < self::SOON_DISK_FREE_PERCENT => $this->reason(AttentionLevel::Soon, $text),
            default => null,
        };
    }

    /**
     * @param  array<string, Card>  $cards
     * @return Tagged|null
     */
    private function verdict(array $cards): ?array
    {
        $verdicts = array_column($cards['verdict']['rows'] ?? [], 'value', 'label');

        return match ($verdicts['Verdict'] ?? null) {
            'Replace' => $this->reason(AttentionLevel::Urgent, 'The scan says this machine is worth replacing'),
            'Repair' => $this->reason(AttentionLevel::Soon, 'The scan says this machine is worth repairing'),
            default => null,
        };
    }

    /**
     * A report from before the backup freshness step only has the flag to go on.
     *
     * @param  array<string, Card>  $cards
     * @param  list<string>  $flags
     * @return Tagged|null
     */
    private function backup(array $cards, array $flags): ?array
    {
        $stale = isset($cards['backups'])
            ? array_filter($cards['backups']['rows'], fn (array $row): bool => $row['label'] === ReportBackups::VERDICT_LABEL && $row['tone'] === 'bad') !== []
            : preg_grep(self::NO_BACKUP_FLAG, $flags) !== [];

        return $stale ? $this->reason(AttentionLevel::Soon, 'No recent backup', AttentionFilter::Backup) : null;
    }

    /**
     * @param  list<string>  $flags
     * @param  list<string>  $covered  Patterns of the flags that the health section already judged.
     * @return list<Tagged>
     */
    private function flags(array $flags, array $covered): array
    {
        $own = array_filter($flags, fn (string $flag): bool => preg_match(self::COVERED_FLAGS, $flag) !== 1 && array_filter($covered, fn (string $pattern): bool => preg_match($pattern, $flag) === 1) === []);
        $reasons = [];

        foreach ($this->advisor->adviseAll(array_values($own)) as $advice) {
            if ($advice->severity === FlagSeverity::High) {
                $drive = preg_match(self::DRIVE_FLAGS, $advice->raw) === 1 || ($reasons[$advice->headline]['filter'] ?? null) === AttentionFilter::Drive;
                $reasons[$advice->headline] = $this->reason(AttentionLevel::Urgent, $advice->headline, $drive ? AttentionFilter::Drive : null);
            }
        }

        return array_values($reasons);
    }

    /**
     * @param  list<array{level: 'urgent'|'soon', text: string}>  $reasons
     * @return list<Tagged>
     */
    private function tagged(array $reasons, ?AttentionFilter $filter): array
    {
        return array_map(fn (array $reason): array => [...$reason, 'filter' => $filter], $reasons);
    }

    /**
     * @return Tagged
     */
    private function reason(AttentionLevel $level, string $text, ?AttentionFilter $filter = null): array
    {
        return ['level' => $level->value, 'text' => $text, 'filter' => $filter];
    }
}
