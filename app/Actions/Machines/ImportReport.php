<?php

declare(strict_types=1);

namespace App\Actions\Machines;

use App\Enums\ReportKind;
use App\Models\Machine;
use App\Models\Report;
use App\Models\User;
use App\Services\Reports\ParsedReport;
use App\Services\Reports\ReportParser;
use App\Services\Reports\ReportRedactor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ImportReport
{
    public function __construct(private readonly AnalyseReport $analyse) {}

    public function handle(User $user, string $markdown): Report
    {
        if (! mb_check_encoding($markdown, 'UTF-8')) {
            throw ValidationException::withMessages(['report' => 'The report is not valid UTF-8 text.']);
        }

        $markdown = $this->normalise($markdown);
        // The checksum is of the text as the scanner wrote it, so a re-upload of the same scan is
        // still a duplicate and a "before checksum" taken from an original still matches.
        $checksum = hash('sha256', $markdown);
        $markdown = (new ReportRedactor)->redact($markdown);
        $parsed = (new ReportParser)->parse($markdown);
        $identity = $parsed->identityKey();

        if ($identity === null) {
            throw ValidationException::withMessages([
                'report' => 'The report has no usable serial number or hardware UUID, so it cannot be matched to a machine.',
            ]);
        }

        try {
            return DB::transaction(fn (): Report => $this->store($user, $markdown, $checksum, $parsed, $identity));
        } catch (UniqueConstraintViolationException) {
            // A double submit raced us to the same machine or report, so the retry finds it.
            return DB::transaction(fn (): Report => $this->store($user, $markdown, $checksum, $parsed, $identity));
        }
    }

    // A byte order mark, CRLF and trailing whitespace are what an editor, a Windows shell
    // or the paste box adds to the same text, so none may make an identical report look new.
    private function normalise(string $markdown): string
    {
        $markdown = preg_replace('/^\x{FEFF}/u', '', $markdown) ?? $markdown;

        return trim(str_replace(["\r\n", "\r"], "\n", $markdown))."\n";
    }

    private function store(User $user, string $markdown, string $checksum, ParsedReport $parsed, string $identity): Report
    {
        $machine = $user->machines()->withTrashed()->where('identity_key', $identity)->first();
        $existing = $machine?->reports()->withTrashed()->where('checksum', $checksum)->first();

        // Re-importing a report we already hold must not roll the machine back to what an
        // older report said about it.
        if ($machine !== null && ! $machine->trashed() && $existing !== null && ! $existing->trashed()) {
            return $existing;
        }

        $machine = $this->saveMachine($machine ?? (new Machine)->forceFill(['user_id' => $user->id, 'identity_key' => $identity]), $parsed);

        if ($existing !== null) {
            return tap($existing)->restore();
        }

        return $this->analyse->handle($machine->reports()->create([
            'markdown' => $markdown,
            'checksum' => $checksum,
            'format_version' => $parsed->formatVersion,
            'kind' => $parsed->kind,
            'before_report_id' => $this->beforeReportId($machine, $parsed),
            'flags' => $parsed->flags,
            'fixes' => $parsed->fixes,
            'benchmark' => $parsed->benchmark,
            'ran_as_admin' => $parsed->ranAsAdmin,
        ]), $machine->device_type);
    }

    private function beforeReportId(Machine $machine, ParsedReport $parsed): ?int
    {
        if ($parsed->kind !== ReportKind::AfterFix || $parsed->beforeChecksum === null) {
            return null;
        }

        $before = $machine->reports()
            ->where('checksum', $parsed->beforeChecksum)
            ->where('kind', ReportKind::Audit)
            ->first();

        return $before?->id;
    }

    private function saveMachine(Machine $machine, ParsedReport $parsed): Machine
    {
        $machine->forceFill([
            'serial' => $parsed->usableSerial() ?? $machine->serial,
            'hardware_uuid' => $parsed->usableUuid() ?? $machine->hardware_uuid,
            'name' => $parsed->name ?? $machine->name,
            'os' => $parsed->os ?? $machine->os,
            'device_type' => $parsed->deviceType ?? $machine->device_type,
            'model' => $parsed->model ?? $machine->model,
            'rustdesk_id' => $parsed->rustdeskId ?? $machine->rustdesk_id,
            'deleted_at' => null,
        ])->save();

        return $machine;
    }
}
