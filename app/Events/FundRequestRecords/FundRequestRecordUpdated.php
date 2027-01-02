<?php

namespace App\Events\FundRequestRecords;

use App\Models\Employee;
use App\Models\FundRequestRecord;
use Illuminate\Support\Facades\Crypt;

class FundRequestRecordUpdated extends BaseFundRequestRecordEvent
{
    private readonly array $changes;

    /**
     * @param FundRequestRecord $fundRequestRecord
     * @param Employee|null $employee
     * @param Employee|null $supervisorEmployee
     * @param string|null $previousValue
     */
    public function __construct(
        FundRequestRecord $fundRequestRecord,
        ?Employee $employee = null,
        ?Employee $supervisorEmployee = null,
        ?string $previousValue = null,
    ) {
        parent::__construct($fundRequestRecord, $employee, $supervisorEmployee);

        $this->changes = $fundRequestRecord->isBsn() ? [
            'fund_request_record_encrypted_change' => Crypt::encrypt([
                'old_value' => (string) $previousValue,
                'new_value' => $fundRequestRecord->value,
            ]),
        ] : [
            'fund_request_record_previous_value' => (string) $previousValue,
        ];
    }

    /**
     * @return array
     */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
