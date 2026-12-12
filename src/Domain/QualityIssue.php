<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

final readonly class QualityIssue
{
    public function __construct(
        public int $rowNumber,
        public string $recordId,
        public IssueCode $code,
        public IssueSeverity $severity,
        public string $field,
        public string $value,
        public string $message,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'row_number' => $this->rowNumber,
            'record_id' => $this->recordId,
            'code' => $this->code->value,
            'code_label' => $this->code->label(),
            'severity' => $this->severity->value,
            'field' => $this->field,
            'value' => $this->value,
            'message' => $this->message,
        ];
    }
}
