<?php

namespace App\Events\Organizations;

use App\Models\Organization;

class OrganizationOwnershipTransferred extends BaseOrganizationEvent
{
    /**
     * @param Organization $organization
     * @param string|null $previousOwnerEmail
     * @param string|null $newOwnerEmail
     */
    public function __construct(
        Organization $organization,
        protected ?string $previousOwnerEmail,
        protected ?string $newOwnerEmail,
    ) {
        parent::__construct($organization);
    }

    /**
     * @return string|null
     */
    public function getPreviousOwnerEmail(): ?string
    {
        return $this->previousOwnerEmail;
    }

    /**
     * @return string|null
     */
    public function getNewOwnerEmail(): ?string
    {
        return $this->newOwnerEmail;
    }
}
