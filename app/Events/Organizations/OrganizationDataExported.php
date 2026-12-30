<?php

namespace App\Events\Organizations;

use App\Models\Organization;

class OrganizationDataExported extends BaseOrganizationEvent
{
    /**
     * @param Organization $organization
     * @param string $logEvent
     * @param array $fields
     * @param string $dataFormat
     * @param int|null $count
     */
    public function __construct(
        Organization $organization,
        protected string $logEvent,
        protected array $fields,
        protected string $dataFormat,
        protected ?int $count = null,
    ) {
        parent::__construct($organization);
    }

    /**
     * @return string
     */
    public function getLogEvent(): string
    {
        return $this->logEvent;
    }

    /**
     * @return array
     */
    public function getExportDetails(): array
    {
        return [
            'export_count' => $this->count,
            'export_fields' => $this->fields,
            'export_data_format' => $this->dataFormat,
        ];
    }
}
