<?php

namespace App\Events\Funds;

use App\Models\Fund;

class FundBackofficeUpdatedEvent extends BaseFundEvent
{
    /**
     * @param Fund $fund
     * @param bool $previousEnabled
     * @param string|null $previousUrl
     * @param string|null $previousCertificate
     */
    public function __construct(
        Fund $fund,
        protected bool $previousEnabled,
        protected ?string $previousUrl,
        protected ?string $previousCertificate,
    ) {
        parent::__construct($fund);
    }

    /**
     * @return bool
     */
    public function getPreviousEnabled(): bool
    {
        return $this->previousEnabled;
    }

    /**
     * @return string|null
     */
    public function getPreviousUrl(): ?string
    {
        return $this->previousUrl;
    }

    /**
     * @return string|null
     */
    public function getPreviousCertificate(): ?string
    {
        return $this->previousCertificate;
    }
}
