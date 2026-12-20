<?php

namespace App\Services;

final readonly class CupOfficializationReadiness
{
    /** @param list<CupOfficializationIssue> $issues */
    public function __construct(
        public array $issues,
        public ?CupOfficializationSource $source = null,
        // B4.3b v2 evaluation: ready, archived_category, cup_already_official,
        // no_accredited_draw, missing_draw_provenance, sporting_blocker or technical_failure.
        public string $status = 'sporting_blocker',
        public ?int $nextVersion = null,
    ) {}

    public function isReady(): bool
    {
        return $this->issues === [] && ($this->source !== null || ($this->status === 'ready' && $this->nextVersion !== null));
    }

    /** @return list<string> */
    public function reasonCodes(): array
    {
        return array_values(array_unique(array_map(
            fn (CupOfficializationIssue $issue): string => $issue->code,
            $this->issues,
        )));
    }

    /** @return list<array{code: string, context: array<string, int|string|list<int>>}> */
    public function safeIssues(): array
    {
        return array_map(
            fn (CupOfficializationIssue $issue): array => $issue->toArray(),
            $this->issues,
        );
    }
}
