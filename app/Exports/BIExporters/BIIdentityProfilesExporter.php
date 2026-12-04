<?php

namespace App\Exports\BIExporters;

use App\Exports\IdentityProfilesExport;
use App\Models\Identity;
use App\Scopes\Builders\IdentityQuery;
use App\Searches\Sponsor\IdentitiesSearch;
use App\Services\BIConnectionService\Exporters\BaseBIExporter;
use Illuminate\Support\Arr;

class BIIdentityProfilesExporter extends BaseBIExporter
{
    protected string $key = 'profiles';
    protected string $name = 'Profiles';

    /**
     * @return array
     */
    public function toArray(): array
    {
        $search = new IdentitiesSearch(
            ['organization_id' => $this->organization->id],
            IdentityQuery::relatedToOrganization(Identity::query(), $this->organization->id)
        );

        $export = new IdentityProfilesExport(
            $search->query(),
            Arr::pluck(IdentityProfilesExport::getExportFields($this->organization), 'key'),
            $this->organization
        );

        return $this->transformExportRows($export);
    }
}
