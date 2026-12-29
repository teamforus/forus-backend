<?php

namespace Tests\Feature\AppRequester;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class RequesterAppVoucherPassTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestVoucherPasses;
    use MakesTestVouchers;

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsOwnedAndSharedPassesWithoutVouchers(): void
    {
        [
            'sharedPass' => $sharedPass,
            'targetOwnPass' => $targetOwnPass,
            'target' => $target,
        ] = $this->makeOwnedAndSharedPassesFixture();

        $rows = $this->apiGetRequesterAppPassesRequest($target)->assertOk()->collect('data');

        $this->assertEqualsCanonicalizing([$targetOwnPass->id, $sharedPass->id], $rows->pluck('id')->all());

        $accessTypes = $rows->pluck('access_type', 'id');

        $this->assertSame('owned', $accessTypes[$targetOwnPass->id]);
        $this->assertSame('shared', $accessTypes[$sharedPass->id]);

        $issuer = $rows->firstWhere('id', $sharedPass->id)['organization'];

        $this->assertSame($sharedPass->organization->email, $issuer['email']);
        $this->assertSame($sharedPass->organization->phone, $issuer['phone']);

        $this
            ->apiGetRequesterAppPassRequest($sharedPass, $target)
            ->assertOk()
            ->assertJsonPath('data.code', $sharedPass->code)
            ->assertJsonPath('data.organization.email', $sharedPass->organization->email)
            ->assertJsonPath('data.organization.phone', $sharedPass->organization->phone);

        $this->apiGetRequesterAppPassVouchersRequest($sharedPass, $target)->assertOk()->assertJsonPath('meta.total', 0);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOnlyTheOwnerAndCurrentRecipientRetainAccessAfterRecipientChange(): void
    {
        [
            'sharedPass' => $sharedPass,
            'owner' => $owner,
            'target' => $target,
        ] = $this->makeRequesterPassFixture();

        $newRecipient = $this->makeIdentity();

        $this->apiGetRequesterAppPassRequest($sharedPass, $target)->assertOk();

        $sharedPass->update(['target_identity_id' => $newRecipient->id]);

        $this->apiGetRequesterAppPassesRequest($target)->assertOk()->assertJsonCount(0, 'data');
        $this->apiGetRequesterAppPassRequest($sharedPass, $target)->assertForbidden();
        $this->apiGetRequesterAppPassVouchersRequest($sharedPass, $target)->assertForbidden();
        $this->apiGetRequesterAppPassTransactionsRequest($sharedPass, $target)->assertForbidden();

        $this->apiGetRequesterAppPassRequest($sharedPass, $newRecipient)->assertOk();
        $this->apiGetRequesterAppPassVouchersRequest($sharedPass, $newRecipient)->assertOk();
        $this->apiGetRequesterAppPassTransactionsRequest($sharedPass, $newRecipient)->assertOk();

        $this->apiGetRequesterAppPassRequest($sharedPass, $owner)->assertOk();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDeactivatedPassShowsDetailsButHidesCodeAndDeniesContentAccess(): void
    {
        [
            'sharedPass' => $sharedPass,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $target,
        ] = $this->makeRequesterPassFixture();

        $this->makeTestVoucher($fund, $owner);
        $sharedPass->update(['state' => 'deactivated']);

        $this->apiGetRequesterAppPassesRequest($target)->assertOk()->assertJsonCount(0, 'data');

        $this
            ->apiGetRequesterAppPassesRequest($target, ['state' => 'deactivated'])
            ->assertOk()
            ->assertJsonPath('data.0.id', $sharedPass->id)
            ->assertJsonPath('data.0.code', null);

        $this
            ->apiGetRequesterAppPassRequest($sharedPass, $target)
            ->assertOk()
            ->assertJsonPath('data.code', null)
            ->assertJsonPath('data.state', 'deactivated')
            ->assertJsonPath('data.label', $sharedPass->print_label);

        $this->apiGetRequesterAppPassVouchersRequest($sharedPass, $target)->assertForbidden();
        $this->apiGetRequesterAppPassTransactionsRequest($sharedPass, $target)->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedPassDisplaysOwnerProfileFromIssuingOrganization(): void
    {
        [
            'sharedPass' => $pass,
            'target' => $target,
            'passWithoutOwnerProfile' => $passWithoutOwnerProfile,
        ] = $this->makePassOwnerProfileFixture();

        $this
            ->apiGetRequesterAppPassRequest($pass, $target)
            ->assertOk()
            ->assertJsonPath('data.owner_name', 'Ada van Dijk')
            ->assertJsonPath('data.owner_birth_date', '1990-05-12')
            ->assertJsonPath('data.owner_municipality_code', '0363');

        $this
            ->apiGetRequesterAppPassRequest($passWithoutOwnerProfile, $target)
            ->assertOk()
            ->assertJsonPath('data.owner_name', null)
            ->assertJsonPath('data.owner_birth_date', null)
            ->assertJsonPath('data.owner_municipality_code', null);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPassStyleUsesTypeColorsWithAnExplicitFundOverride(): void
    {
        [
            'sharedPass' => $pass,
            'type' => $type,
            'fund' => $fund,
            'target' => $target,
        ] = $this->makeRequesterPassFixture();

        $colors = [
            'background_color' => '#123456',
            'text_color' => '#ABCDEF',
            'label_background_color' => '#FEDCBA',
            'label_text_color' => '#654321',
        ];

        $type->update([...$colors, 'how_it_works' => 'Show your **pass**.']);
        $pass->explicit_funds()->attach($fund);

        $this
            ->apiGetRequesterAppPassRequest($pass, $target)
            ->assertOk()
            ->assertJsonPath('data.style', $colors)
            ->assertJsonPath('data.how_it_works_html', "<p>Show your <strong>pass</strong>.</p>\n");
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPassLabelPrefersPrintLabelAndFallsBackToTypeName(): void
    {
        [
            'sharedPass' => $passWithPrintLabel,
            'type' => $type,
            'target' => $target,
            'passWithTypeLabel' => $passWithTypeLabel,
            'unlabeledPass' => $unlabeledPass,
        ] = $this->makePassLabelFixture();

        $labelsByPassId = $this
            ->apiGetRequesterAppPassesRequest($target)
            ->assertOk()
            ->collect('data')
            ->pluck('label', 'id');

        $this->assertSame($passWithPrintLabel->print_label, $labelsByPassId[$passWithPrintLabel->id]);
        $this->assertSame($type->name, $labelsByPassId[$passWithTypeLabel->id]);
        $this->assertArrayHasKey($unlabeledPass->id, $labelsByPassId->all());
        $this->assertNull($labelsByPassId[$unlabeledPass->id]);
    }
}
