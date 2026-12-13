<?php

namespace App\PartnerReports;

/** What a file does (preview) or did (import) to the stored report. */
class ImportResult
{
    public function __construct(
        public readonly string $sha256,
        public readonly bool $stale,
        public readonly bool $unchanged,
        public readonly ?int $importId,
        public readonly int $rowCount,
        /** @var list<array{day: string, before: ?array, after: array, removed_codes: list<string>, unassigned_codes: list<string>}> */
        public readonly array $days,
        /** Identifies the stored rows a preview was made against; null after an import. */
        public readonly ?string $stateToken = null,
    ) {}

    /** The HTTP representation (contracts/api.md). */
    public function toArray(): array
    {
        return [
            'file_sha256' => $this->sha256,
            ...($this->stateToken === null ? [] : ['state_token' => $this->stateToken]),
            'stale' => $this->stale,
            'unchanged' => $this->unchanged,
            'import_id' => $this->importId,
            'days' => $this->days,
        ];
    }
}
