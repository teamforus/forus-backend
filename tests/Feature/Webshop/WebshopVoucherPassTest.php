<?php

namespace Tests\Feature\Webshop;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class WebshopVoucherPassTest extends TestCase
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
            'fund' => $fund,
        ] = $this->makeOwnedAndSharedPassesFixture();

        $targetHeaders = $this->makeWebshopHeaders($target, $fund);
        $rows = $this->apiGetWebshopPassesRequest($targetHeaders)->assertOk()->collect('data');

        $this->assertEqualsCanonicalizing([$targetOwnPass->id, $sharedPass->id], $rows->pluck('id')->all());

        $accessTypes = $rows->pluck('access_type', 'id');

        $this->assertSame('owned', $accessTypes[$targetOwnPass->id]);
        $this->assertSame('shared', $accessTypes[$sharedPass->id]);

        $this
            ->apiGetWebshopPassRequest($sharedPass, $targetHeaders)
            ->assertOk()
            ->assertJsonPath('data.code', $sharedPass->code)
            ->assertJsonPath('data.organization.email', $sharedPass->organization->email)
            ->assertJsonPath('data.organization.phone', $sharedPass->organization->phone);

        $this->apiGetWebshopPassVouchersRequest($sharedPass, $targetHeaders)->assertOk()->assertJsonPath('meta.total', 0);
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
            'targetHeaders' => $targetHeaders,
            'fund' => $fund,
        ] = $this->makeSharedVoucherPassFixture();

        $newRecipient = $this->makeIdentity();
        $newRecipientHeaders = $this->makeWebshopHeaders($newRecipient, $fund);

        $this->apiGetWebshopPassRequest($sharedPass, $targetHeaders)->assertOk();

        $sharedPass->update(['target_identity_id' => $newRecipient->id]);

        $this->apiGetWebshopPassesRequest($targetHeaders)->assertOk()->assertJsonCount(0, 'data');
        $this->apiGetWebshopPassRequest($sharedPass, $targetHeaders)->assertForbidden();
        $this->apiGetWebshopPassVouchersRequest($sharedPass, $targetHeaders)->assertForbidden();
        $this->apiGetWebshopPassTransactionsRequest($sharedPass, $targetHeaders)->assertForbidden();

        $this->apiGetWebshopPassRequest($sharedPass, $newRecipientHeaders)->assertOk();
        $this->apiGetWebshopPassVouchersRequest($sharedPass, $newRecipientHeaders)->assertOk();
        $this->apiGetWebshopPassTransactionsRequest($sharedPass, $newRecipientHeaders)->assertOk();

        $this->apiGetWebshopPassRequest($sharedPass, $this->makeWebshopHeaders($owner, $fund))->assertOk();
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
            'targetHeaders' => $targetHeaders,
        ] = $this->makeSharedVoucherPassFixture();

        $this->makeTestVoucher($fund, $owner);
        $sharedPass->update(['state' => 'deactivated']);

        $this->apiGetWebshopPassesRequest($targetHeaders)->assertOk()->assertJsonCount(0, 'data');

        $this
            ->apiGetWebshopPassesRequest($targetHeaders, ['state' => 'deactivated'])
            ->assertOk()
            ->assertJsonPath('data.0.id', $sharedPass->id)
            ->assertJsonPath('data.0.code', null);

        $this
            ->apiGetWebshopPassRequest($sharedPass, $targetHeaders)
            ->assertOk()
            ->assertJsonPath('data.code', null)
            ->assertJsonPath('data.state', 'deactivated')
            ->assertJsonPath('data.label', $sharedPass->print_label);

        $this->apiGetWebshopPassVouchersRequest($sharedPass, $targetHeaders)->assertForbidden();
        $this->apiGetWebshopPassTransactionsRequest($sharedPass, $targetHeaders)->assertForbidden();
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
            'fund' => $fund,
            'passWithoutOwnerProfile' => $passWithoutOwnerProfile,
        ] = $this->makePassOwnerProfileFixture();

        $headers = $this->makeWebshopHeaders($target, $fund);

        $this
            ->apiGetWebshopPassRequest($pass, $headers)
            ->assertOk()
            ->assertJsonPath('data.owner_name', 'Ada van Dijk')
            ->assertJsonPath('data.owner_birth_date', '1990-05-12')
            ->assertJsonPath('data.owner_municipality_code', '0363');

        $this
            ->apiGetWebshopPassRequest($passWithoutOwnerProfile, $headers)
            ->assertOk()
            ->assertJsonPath('data.owner_name', null)
            ->assertJsonPath('data.owner_birth_date', null)
            ->assertJsonPath('data.owner_municipality_code', null);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPassStyleFallsBackForMissingColorsAndUntypedPasses(): void
    {
        [
            'sharedPass' => $pass,
            'unlabeledPass' => $untypedPass,
            'target' => $target,
            'fund' => $fund,
            'type' => $type,
        ] = $this->makePassLabelFixture();

        $headers = $this->makeWebshopHeaders($target, $fund);
        $type->update(['text_color' => '#123456']);

        $defaultColors = [
            'background_color' => '#1600B8',
            'text_color' => '#FFFFFF',
            'label_background_color' => '#FF5A20',
            'label_text_color' => '#000000',
        ];

        $rows = $this->apiGetWebshopPassesRequest($headers)->assertOk()->collect('data')->keyBy('id');

        $this->assertSame($defaultColors, $rows[$untypedPass->id]['style']);
        $this->assertNull($rows[$untypedPass->id]['how_it_works_html']);
        $this->assertNull($rows[$pass->id]['how_it_works_html']);
        $this->assertSame([...$defaultColors, 'text_color' => '#123456'], $rows[$pass->id]['style']);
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
            'fund' => $fund,
            'passWithTypeLabel' => $passWithTypeLabel,
            'unlabeledPass' => $unlabeledPass,
        ] = $this->makePassLabelFixture();

        $headers = $this->makeWebshopHeaders($target, $fund);

        $labelsByPassId = $this
            ->apiGetWebshopPassesRequest($headers)
            ->assertOk()
            ->collect('data')
            ->pluck('label', 'id');

        $this->assertSame($passWithPrintLabel->print_label, $labelsByPassId[$passWithPrintLabel->id]);
        $this->assertSame($type->name, $labelsByPassId[$passWithTypeLabel->id]);
        $this->assertArrayHasKey($unlabeledPass->id, $labelsByPassId->all());
        $this->assertNull($labelsByPassId[$unlabeledPass->id]);
    }
}
