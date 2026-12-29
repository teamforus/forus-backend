<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\Identity;
use App\Models\Organization;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Models\VoucherPassType;
use Random\RandomException;
use Throwable;

trait MakesTestVoucherPasses
{
    use MakesTestFunds;
    use MakesTestRequesterImports;

    /**
     * @throws Throwable
     * @return array
     */
    protected function makePassOwnerProfileFixture(): array
    {
        $fixture = $this->makeRequesterPassFixture();
        ['organization' => $issuingOrganization, 'target' => $target, 'owner' => $owner] = $fixture;

        $otherOrganization = $this->makeTestOrganization($this->makeIdentity());
        $otherOrganization->findOrMakeProfile($owner)->updateRecords(['given_name' => 'Elsewhere']);
        $issuingOrganization->findOrMakeProfile($target)->updateRecords(['given_name' => 'Recipient']);

        $ownerProfile = $issuingOrganization->findOrMakeProfile($owner);
        $ownerProfile->updateRecords(['given_name' => 'Old']);

        $ownerProfile->updateRecords([
            'given_name' => 'Ada',
            'family_name_prefix' => 'van',
            'family_name' => 'Dijk',
            'birth_date' => '1990-05-12',
            'municipality_code' => '0363',
        ]);

        $passWithoutOwnerProfile = $this->makeTestVoucherPass(
            $this->makeTestOrganization($this->makeIdentity()),
            $owner,
            $target,
        );

        return [...$fixture, 'passWithoutOwnerProfile' => $passWithoutOwnerProfile];
    }

    /**
     * @throws Throwable
     * @return array
     */
    protected function makePassLabelFixture(): array
    {
        $fixture = $this->makeRequesterPassFixture();
        [
            'organization' => $org,
            'target' => $target,
            'owner' => $owner,
            'type' => $type,
            'fund' => $fund,
        ] = $fixture;

        $passWithTypeLabel = $this->makeTestVoucherPass($org, $owner, $target, ['print_label' => '']);
        $passWithTypeLabel->type()->associate($type)->save();

        $unlabeledPass = $this->makeTestVoucherPass($org, $owner, $target, ['print_label' => '']);
        $unlabeledPass->explicit_funds()->attach($fund);

        return [...$fixture, 'passWithTypeLabel' => $passWithTypeLabel, 'unlabeledPass' => $unlabeledPass];
    }

    /**
     * @throws Throwable
     * @return array{targetOwnPass: VoucherPass, sharedPass: VoucherPass, target: Identity, fund: Fund}
     */
    protected function makeOwnedAndSharedPassesFixture(): array
    {
        [
            'organization' => $organization,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $target,
            'type' => $type,
        ] = $this->makeVoucherPassFixture();

        $sharedPass = $this->makeTestVoucherPass($organization, $owner, $target);
        $targetOwnPass = $this->makeTestVoucherPass($organization, $target, $target);
        $unrelatedIdentity = $this->makeIdentity();
        $unrelatedPass = $this->makeTestVoucherPass($organization, $unrelatedIdentity, $unrelatedIdentity);

        foreach ([$sharedPass, $targetOwnPass, $unrelatedPass] as $pass) {
            $pass->type()->associate($type)->save();
        }

        return compact('targetOwnPass', 'sharedPass', 'target', 'fund');
    }

    /**
     * @throws Throwable
     * @return array{
     *     organization: Organization, fund: Fund, type: VoucherPassType, owner: Identity, target: Identity,
     *     sharedPass: VoucherPass, targetHeaders: array,
     * }
     */
    protected function makeSharedVoucherPassFixture(): array
    {
        $fixture = $this->makeRequesterPassFixture();

        return [
            ...$fixture,
            'targetHeaders' => $this->makeWebshopHeaders($fixture['target'], $fixture['fund']),
        ];
    }

    /**
     * @throws Throwable
     * @return array{
     *     organization: Organization, fund: Fund, type: VoucherPassType, owner: Identity, target: Identity,
     *     sharedPass: VoucherPass,
     * }
     */
    protected function makeRequesterPassFixture(): array
    {
        $fixture = $this->makeVoucherPassFixture();
        $sharedPass = $this->makeTestVoucherPass($fixture['organization'], $fixture['owner'], $fixture['target']);
        $sharedPass->type()->associate($fixture['type'])->save();

        return [...$fixture, 'sharedPass' => $sharedPass];
    }

    /**
     * @param Organization $organization
     * @param Identity $owner
     * @param Identity $target
     * @param array $attributes
     * @throws RandomException
     * @return VoucherPass
     */
    protected function makeTestVoucherPass(
        Organization $organization,
        Identity $owner,
        Identity $target,
        array $attributes = [],
    ): VoucherPass {
        $pass = new VoucherPass([
            'owner_identity_id' => $owner->id,
            'target_identity_id' => $target->id,
            'code' => VoucherPass::generateCode(),
            'print_label' => 'Family budget',
            'state' => VoucherPass::STATE_ACTIVE,
        ]);

        $pass->forceFill($attributes);
        $organization->voucher_passes()->save($pass);

        return $pass;
    }

    /**
     * @throws Throwable
     * @return array{organization: Organization, fund: Fund, type: VoucherPassType, owner: Identity, target: Identity}
     */
    protected function makeVoucherPassFixture(): array
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'is_sponsor' => true,
            'allow_voucher_passes' => true,
            'allow_profiles' => true,
            'bsn_enabled' => true,
        ]);

        $fund = $this->makeTestFund($organization);
        $type = $this->makeVoucherPassType($organization, 'Family', [$fund->id]);
        $owner = $this->makeVoucherPassParty($organization);
        $target = $this->makeVoucherPassParty($organization);

        return compact('organization', 'fund', 'type', 'owner', 'target');
    }

    /**
     * @param Organization $organization
     * @throws Throwable
     * @return Identity
     */
    protected function makeVoucherPassParty(Organization $organization): Identity
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $profile = $organization->findOrMakeProfile($identity);
        $row = $this->makeRequesterImportRow($organization, ['bsn' => $identity->bsn]);

        $row->update(['profile_id' => $profile->id]);

        return $identity;
    }

    /**
     * @param Organization $organization
     * @param string $name
     * @param array<int, int> $fundIds
     * @return VoucherPassType
     */
    protected function makeVoucherPassType(Organization $organization, string $name, array $fundIds): VoucherPassType
    {
        $type = $organization->voucher_pass_types()->create(['name' => $name]);

        $type->funds()->attach($fundIds);

        return $type;
    }

    /**
     * @param Identity $owner
     * @param Identity $target
     * @param array $attributes
     * @return array
     */
    protected function makeVoucherPassData(Identity $owner, Identity $target, array $attributes = []): array
    {
        return [
            'external_id' => 'pass-1',
            'owner_bsn' => $owner->bsn,
            'target_bsn' => $target->bsn,
            'type_name' => 'Family',
            'fund_ids' => [],
            'print_label' => 'Family budget',
            'state' => 'active',
            'print_requested' => true,
            ...$attributes,
        ];
    }
}
