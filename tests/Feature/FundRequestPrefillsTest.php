<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\FundCriterion;
use App\Models\FundRequestRecord;
use App\Models\Record;
use App\Models\RecordType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;
use Tests\Traits\MakesTestFundRequestPrefills;
use Tests\Traits\MakesTestFundRequests;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestIdentities;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class FundRequestPrefillsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestFundRequestPrefills;
    use MakesTestFunds;
    use MakesTestIdentities;
    use MakesTestOrganizations;
    use MakesTestFundRequests;

    protected function setUp(): void
    {
        parent::setUp();

        // Remove only the two test BSNs. Event logs can still reference the identities created by Dusk.
        Record::query()
            ->whereRelation('record_type', 'key', RecordType::KEY_BSN)
            ->whereIn('value', ['999994542', '999993112'])
            ->delete();

        Config::set('forus.person_bsn.fund_prefill_cache_time', 0);
        Cache::flush();
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillsEndpointIncludesPartnerAndChildren(): void
    {
        $this->fakePersonBsnApiResponses();

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
            'key' => 'nijmegen-vi',
        ]);

        // create record types and person-field mapping for prefills
        $prefillKey = token_generator()->generate(16);
        $this->makePrefillRecordType($organization, $prefillKey, 'naam.geslachtsnaam');

        $this->makeRecordTypeForKey(
            $organization,
            Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );
        $this->makeRecordTypeForKey(
            $organization,
            Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $criteria = [[
            'title' => 'Prefill last name',
            'value' => 'any',
            'operator' => '*',
            'optional' => true,
            'record_type_key' => $prefillKey,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ], [
            'title' => 'Partner count',
            'value' => 1,
            'operator' => '>=',
            'optional' => true,
            'record_type_key' => Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ], [
            'title' => 'Children count',
            'value' => 1,
            'operator' => '>=',
            'optional' => true,
            'record_type_key' => Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ]];

        $this->makeFundCriteria($fund, $criteria);

        // request prefills for a BSN with partner and children data
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '999993112');

        $response = $this->getJson(
            "/api/v1/platform/funds/$fund->id/prefills",
            $this->makeApiHeaders($this->makeIdentityProxy($identity)),
        );

        $response->assertSuccessful();
        $this->assertNull($response->json('error'));

        // assert person/partner/children payload values
        $person = collect($response->json('person'));
        $this->assertEquals('Zon', $person->firstWhere('record_type_key', $prefillKey)['value']);

        $partner = $response->json('partner');
        $children = $response->json('children');

        $this->assertNotEmpty($partner);
        $this->assertCount(3, $children);

        // assert children group counts
        $groupCounts = collect($response->json('children_groups_counts'));
        $this->assertEquals(2, (int) $groupCounts->firstWhere('record_type_key', 'children_age_group_4_11')['value']);
        $this->assertEquals(2, (int) $groupCounts->firstWhere('record_type_key', 'children_age_group_12_17_gender_female_partner_female')['value']);
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillsRequiredCriteriaMissing(): void
    {
        $this->fakePersonBsnApiResponses();

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
        ]);

        // create required prefill mapping to a missing field
        $prefillKey = token_generator()->generate(16);
        $this->makePrefillRecordType($organization, $prefillKey, 'missing.path');

        $criteria = [[
            'title' => 'Required missing prefill',
            'value' => 'any',
            'operator' => '*',
            'optional' => false,
            'record_type_key' => $prefillKey,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ]];

        $this->makeFundCriteria($fund, $criteria);

        // assert required prefills error
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '999993112');

        $response = $this->getJson(
            "/api/v1/platform/funds/$fund->id/prefills",
            $this->makeApiHeaders($this->makeIdentityProxy($identity)),
        );

        $response->assertSuccessful();
        // assert required prefill error response
        $this->assertEquals('not_filled_required_criteria', $response->json('error.key'));
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillsTakenByPartner(): void
    {
        $this->fakePersonBsnApiResponses();

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
        ]);

        // create partner-required criterion
        $this->makeRecordTypeForKey(
            $organization,
            Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $criteria = [[
            'title' => 'Partner count',
            'value' => 1,
            'operator' => '>=',
            'optional' => true,
            'record_type_key' => Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ]];

        $this->makeFundCriteria($fund, $criteria);

        // create active voucher for partner BSN
        $partner = $this->makeIdentity($this->makeUniqueEmail(), '999994542');
        $fund->makeVoucher($partner);

        // request prefills for requester with partner voucher
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '999993112');

        $response = $this->getJson(
            "/api/v1/platform/funds/$fund->id/prefills",
            $this->makeApiHeaders($this->makeIdentityProxy($identity)),
        );

        $response->assertSuccessful();
        // assert taken by partner error response
        $this->assertEquals('taken_by_partner', $response->json('error.key'));
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillsNotFound(): void
    {
        $this->fakePersonBsnApiResponses([
            '111111111' => [
                'status' => 404,
                'body' => [],
            ],
        ]);

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
        ]);

        // request prefills for a missing person
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '111111111');

        $response = $this->getJson(
            "/api/v1/platform/funds/$fund->id/prefills",
            $this->makeApiHeaders($this->makeIdentityProxy($identity)),
        );

        $response->assertSuccessful();
        // assert not found error response
        $this->assertEquals('not_found', $response->json('error.key'));
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillsConnectionError(): void
    {
        $this->fakePersonBsnApiResponses([
            '222222222' => [
                'status' => 500,
                'body' => [],
            ],
        ]);

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
        ]);

        // request prefills with a connection error response
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '222222222');

        $response = $this->getJson(
            "/api/v1/platform/funds/$fund->id/prefills",
            $this->makeApiHeaders($this->makeIdentityProxy($identity)),
        );

        $response->assertSuccessful();
        // assert connection error response
        $this->assertEquals('connection_error', $response->json('error.key'));
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestPrefillValueCannotBeModified(): void
    {
        $this->fakePersonBsnApiResponses();

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
        ]);

        // create prefill criterion mapped to last name
        $prefillKey = token_generator()->generate(16);
        $this->makePrefillRecordType($organization, $prefillKey, 'naam.geslachtsnaam');

        $criteria = [[
            'title' => 'Prefill last name',
            'value' => 'any',
            'operator' => '*',
            'optional' => false,
            'record_type_key' => $prefillKey,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ]];

        $this->makeFundCriteria($fund, $criteria);

        // submit a mismatched prefill value
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '999993112');
        $records = [
            $this->makeRequestCriterionValue($fund, $prefillKey, 'Wrong'),
        ];

        $response = $this->makeFundRequestWithBsn($identity, $fund, $records, true, '999993112');
        // assert prefill validation rejects modified value
        $response->assertJsonValidationErrors(['records.0.value']);
    }

    /**
     * @throws Throwable
     */
    public function testFundRequestStoresPrefillsInRecords(): void
    {
        $this->fakePersonBsnApiResponses();

        // create organization and fund with prefills enabled
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $this->enablePersonBsnApiForOrganization($organization);

        $fund = $this->makeTestFund($organization, [
            'type' => 'budget',
        ], [
            'allow_fund_request_prefill' => true,
            'allow_prevalidations' => false,
            'key' => 'nijmegen-vi',
        ]);

        // create record types and mapping for prefills
        $prefillKey = token_generator()->generate(16);
        $manualKey = token_generator()->generate(16);

        $this->makePrefillRecordType($organization, $prefillKey, 'naam.geslachtsnaam');
        $this->makeRecordTypeForKey(
            $organization,
            $manualKey,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );
        $this->makeRecordTypeForKey(
            $organization,
            Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );
        $this->makeRecordTypeForKey(
            $organization,
            Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $criteria = [[
            'title' => 'Prefill last name',
            'value' => 'any',
            'operator' => '*',
            'optional' => true,
            'record_type_key' => $prefillKey,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ], [
            'title' => 'Partner count',
            'value' => 1,
            'operator' => '>=',
            'optional' => true,
            'record_type_key' => Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ], [
            'title' => 'Children count',
            'value' => 1,
            'operator' => '>=',
            'optional' => true,
            'record_type_key' => Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS,
            'show_attachment' => false,
            'fill_type' => FundCriterion::FILL_TYPE_PREFILL,
        ], [
            'title' => 'Manual number',
            'value' => 1,
            'operator' => '>=',
            'optional' => false,
            'record_type_key' => $manualKey,
            'show_attachment' => false,
        ]];

        $this->makeFundCriteria($fund, $criteria);

        // create fund request with manual value and assert prefills persisted
        $identity = $this->makeIdentity($this->makeUniqueEmail(), '999993112');
        $records = [
            $this->makeRequestCriterionValue($fund, $prefillKey, 'Zon'),
            $this->makeRequestCriterionValue($fund, Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS, 2),
            $this->makeRequestCriterionValue($fund, Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS, 3),
            $this->makeRequestCriterionValue($fund, $manualKey, 3),
        ];

        $response = $this->makeFundRequestWithBsn($identity, $fund, $records, false, '999993112');
        $response->assertSuccessful();

        // assert fund request record includes prefills
        $fundRequest = $fund->fund_requests()->find($response->json('data.id'));
        $this->assertNotNull($fundRequest);

        $this->assertFalse($fundRequest->is_household);
        $this->assertFalse($fundRequest->members()->exists());

        $saved = $fundRequest->records;
        $manual = $saved->sole('record_type_key', $manualKey);

        $this->assertSame('3', $manual->value);
        $this->assertSame(FundRequestRecord::SOURCE_FORM, $manual->source);

        $prefills = $this->apiGetFundPrefillsRequest($fund, $identity)->assertOk();
        $partner = $prefills->collect('partner')->sole('record_type_key', 'partner_bsn');
        $child = $prefills->collect('children')->collapse()->sole('record_type_key', 'child_1_first_name');
        $adults = $prefills->collect('children_groups_counts')->sole('record_type_key', 'children_age_group_18_99');

        foreach ([
            $prefillKey => 'Zon',
            Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS => '2',
            Fund::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS => '3',
            'partner_bsn' => $partner['value'],
            'child_1_first_name' => $child['value'],
            'children_age_group_18_99' => (string) $adults['value'],
            'children_age_group_12_17_gender_female_partner_female' => '2',
        ] as $key => $value) {
            $answer = $saved->sole('record_type_key', $key);
            $this->assertSame($value, $answer->value, $key);
            $this->assertSame(FundRequestRecord::SOURCE_BRP, $answer->source, $key);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundRequestRecordEdit()
    {
        $organization = $this->makeTestOrganization($this->makeIdentity(), [
            'allow_fund_request_record_edit' => true,
        ]);

        $employee = $organization->employees()->first();
        $fund = $this->makeTestFund($organization);

        $identity = $this->makeIdentity($this->makeUniqueEmail(), bsn: $this->randomFakeBsn());
        $fundRequest = $this->makeFundRequestForIdentity($fund, $identity);
        $fundRequest->assignEmployee($employee);

        $recordKey = token_generator()->generate(16);

        $this->makeRecordTypeForKey(
            $organization,
            $recordKey,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $record = $fundRequest->records()->firstOrCreate([
            'record_type_key' => $recordKey,
            'value' => 1,
            'source' => FundRequestRecord::SOURCE_BRP,
        ]);

        // collect both records - with criteria (created as test data) and new brp record
        $records = [
            $record,
            ...$fundRequest->records()->get(),
        ];

        /** @var FundRequestRecord $record */
        foreach ($records as $record) {
            // prepare invalid and valid values (brp record has type number)
            $invalid = $record->fund_criterion
                ? ($record->fund_criterion->record_type->type === RecordType::TYPE_NUMBER ? 'invalid_value' : 2)
                : 'invalid_value';

            $valid = $record->fund_criterion
                ? ($record->fund_criterion->record_type->type === RecordType::TYPE_NUMBER ? '2' : 'string')
                : '3';

            $this->updateFundRequestRecordRequest($fundRequest, $record, $invalid)
                ->assertJsonValidationErrorFor('value');

            $this->updateFundRequestRecordRequest($fundRequest, $record, $valid)
                ->assertSuccessful();

            $record->refresh();
            $this->assertEquals($valid, $record->value);
        }

        // create another record with source 'form' and assert that edit of this record
        // gives validation error because record don't have fund criteria and source is 'form'
        $recordKey = token_generator()->generate(16);

        $this->makeRecordTypeForKey(
            $organization,
            $recordKey,
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $recordSourceForm = $fundRequest->records()->firstOrCreate([
            'record_type_key' => $recordKey,
            'value' => 1,
            'source' => FundRequestRecord::SOURCE_FORM,
        ]);

        $this
            ->updateFundRequestRecordRequest($fundRequest, $recordSourceForm, '3')
            ->assertJsonValidationErrorFor('value');
    }
}
