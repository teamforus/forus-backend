<?php

namespace App\Events\Organizations;

use App\Models\Organization;

class OrganizationUpdated extends BaseOrganizationEvent
{
    /**
     * @param Organization $organization
     * @param array|null $previousValues
     */
    public function __construct(
        Organization $organization,
        protected ?array $previousValues = null,
    ) {
        parent::__construct($organization);
    }

    /**
     * @return array|null
     */
    public function getPreviousValues(): ?array
    {
        return $this->previousValues;
    }
}
