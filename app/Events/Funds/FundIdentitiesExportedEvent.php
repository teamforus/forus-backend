<?php

namespace App\Events\Funds;

use App\Models\Fund;

class FundIdentitiesExportedEvent extends BaseFundEvent
{
    /**
     * @param Fund $fund
     * @param array $fields
     * @param string $dataFormat
     * @param int $count
     */
    public function __construct(
        Fund $fund,
        protected array $fields,
        protected string $dataFormat,
        protected int $count,
    ) {
        parent::__construct($fund);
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
