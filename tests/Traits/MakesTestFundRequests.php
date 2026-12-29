<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\FundCriteriaGroup;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\RecordType;
use App\Traits\DoesTesting;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Throwable;

trait MakesTestFundRequests
{
    use DoesTesting;

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param mixed $records
     * @param bool $validate
     * @param array $headers
     * @param array $data
     * @throws Throwable
     * @return TestResponse
     */
    protected function makeFundRequest(
        Identity $identity,
        Fund $fund,
        mixed $records,
        bool $validate,
        array $headers = [],
        array $data = [],
    ): TestResponse {
        $url = "/api/v1/platform/funds/$fund->id/requests" . ($validate ? '/validate' : '');
        $proxy = $this->makeIdentityProxy($identity);
        $identity->setBsnRecord($identity->bsn ?: (string) $this->randomFakeBsn());

        return $this->postJson($url, [...compact('records'), ...$data], $this->makeApiHeaders($proxy, $headers));
    }

    /**
     * @param Fund $fund
     * @param string $title
     * @param string|null $description
     * @param int $order
     * @param bool $required
     * @return FundCriteriaGroup
     */
    protected function makeCriteriaGroup(
        Fund $fund,
        string $title = 'Criteria group',
        ?string $description = null,
        int $order = 1,
        bool $required = false,
    ): FundCriteriaGroup {
        return $fund->criteria_groups()->forceCreate([
            'title' => $title,
            'description' => $description,
            'order' => $order,
            'required' => $required,
        ]);
    }

    /**
     * @param Organization $organization
     * @param string $type
     * @param string $controlType
     * @param string|null $key
     * @return RecordType
     */
    protected function makeCriteriaRecordType(
        Organization $organization,
        string $type,
        string $controlType,
        ?string $key = null,
    ): RecordType {
        return RecordType::create([
            'key' => $key ?? token_generator()->generate(16),
            'type' => $type,
            'criteria' => true,
            'control_type' => $controlType,
            'organization_id' => $organization->id,
        ]);
    }

    /**
     * @param Fund $fund
     * @return array{RecordType, RecordType}
     */
    protected function makeAgeDependentCriteria(Fund $fund): array
    {
        $birthDate = $this->makeCriteriaRecordType(
            $fund->organization,
            RecordType::TYPE_DATE,
            RecordType::CONTROL_TYPE_DATE,
        );

        $answer = $this->makeCriteriaRecordType(
            $fund->organization,
            RecordType::TYPE_STRING,
            RecordType::CONTROL_TYPE_TEXT,
        );

        $this->makeFundCriteria($fund, [[
            'record_type_key' => $birthDate->key,
            'title' => 'Birth date',
            'show_attachment' => false,
            'operator' => '*',
            'value' => '',
            'compare_as_completed_years' => true,
            'min' => '0',
            'max' => '6',
            'step' => 'Application details',
        ], [
            'record_type_key' => $answer->key,
            'title' => 'Answer for under sixes',
            'show_attachment' => false,
            'operator' => '*',
            'value' => '',
            'step' => 'Application details',
            'rules' => [[
                'record_type_key' => $birthDate->key,
                'compare_as_completed_years' => true,
                'operator' => '<',
                'value' => '6',
            ]],
        ]]);

        return [$birthDate, $answer];
    }

    /**
     * @param FundRequest $fundRequest
     * @param FundRequestRecord $fundRequestRecord
     * @param string|int $value
     * @return TestResponse
     */
    protected function updateFundRequestRecordRequest(
        FundRequest $fundRequest,
        FundRequestRecord $fundRequestRecord,
        string|int $value,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/records/$fundRequestRecord->id",
            ['value' => $value],
            $this->makeApiHeaders($organization->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @param array $headers
     * @return void
     */
    protected function assertFundRequestCreateEmailLog(
        Organization $organization,
        FundRequest $fundRequest,
        array $headers = [],
    ): void {
        $data = $this
            ->apiGetOrganizationEmailLogsRequest($organization, ['fund_request_id' => $fundRequest->id], $headers)
            ->assertSuccessful()
            ->json('data');

        self::assertCount(1, $data);
        self::assertCount(1, Arr::where($data, function ($item) {
            return $item['type'] == 'fund_request_created';
        }));
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @param array $headers
     * @return string
     */
    protected function requestFundRequestClarification(
        Organization $organization,
        FundRequest $fundRequest,
        array $headers = [],
    ): string {
        $questionToken = token_generator()->generate(200);
        $fundRequestRecord = $fundRequest->records[0];

        // assert email log exists
        $response = $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/clarifications",
            [
                'fund_request_record_id' => $fundRequestRecord->id,
                'files_requirement' => 'required',
                'text_requirement' => 'required',
                'question' => $questionToken,
            ],
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity), [
                'Accept' => 'application/json',
                'client_type' => 'webshop',
                ...$headers,
            ]),
        );

        $response->assertSuccessful();

        return $questionToken;
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @param array $headers
     * @return void
     */
    protected function assertFundRequestClarificationEmailLog(
        Organization $organization,
        FundRequest $fundRequest,
        array $headers = [],
    ): void {
        $data = $this
            ->apiGetOrganizationEmailLogsRequest(
                $organization,
                ['fund_request_id' => $fundRequest->id],
                ['Accept' => 'application/json', 'client_type' => 'webshop', ...$headers],
            )
            ->assertSuccessful()
            ->json('data');

        self::assertCount(2, $data);
        self::assertCount(1, Arr::where($data, function ($item) {
            return $item['type'] == 'fund_request_feedback_requested';
        }));
    }

    /**
     * @param Identity $requester
     * @param Fund $fund
     * @param array $records
     * @throws Throwable
     * @return FundRequest
     */
    protected function setCriteriaAndMakeFundRequest(Identity $requester, Fund $fund, array $records): FundRequest
    {
        $recordsList = collect($records)->map(function (string|int $value, string $key) use ($fund) {
            return $this->makeRequestCriterionValue($fund, $key, $value);
        });

        $response = $this->makeFundRequest($requester, $fund, $recordsList, false);
        $response->assertSuccessful();

        $fundRequest = FundRequest::find($response->json('data.id'));
        $this->assertNotNull($fundRequest);

        return $fundRequest;
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @throws Throwable
     * @return FundRequest
     */
    protected function makeFundRequestForIdentity(Fund $fund, Identity $identity): FundRequest
    {
        $records = [[
            'fund_criterion_id' => $fund->criteria[0]?->id,
            'value' => 5,
            'files' => [],
        ]];

        $response = $this->makeFundRequest($identity, $fund, $records, false);
        $response->assertSuccessful();

        $fundRequest = FundRequest::find($response->json('data.id'));
        $this->assertNotNull($fundRequest);

        return $fundRequest;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param string $recordTypeKey
     * @param string|int $value
     * @param array $criteria
     * @throws Throwable
     * @return FundRequest
     */
    protected function makeFundRequestWithRecord(
        Identity $identity,
        Fund $fund,
        string $recordTypeKey,
        string|int $value,
        array $criteria = ['children_nth' => 3],
    ): FundRequest {
        $fundRequest = $this->setCriteriaAndMakeFundRequest($identity, $fund, $criteria);

        $fundRequest->records()->create([
            'record_type_key' => $recordTypeKey,
            'value' => $value,
        ]);

        return $fundRequest;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param string $recordTypeKey
     * @param string|int $value
     * @return void
     */
    protected function makeValidatedIdentityRecordForFund(
        Identity $identity,
        Fund $fund,
        string $recordTypeKey,
        string|int $value,
    ): void {
        $identity
            ->makeRecord(RecordType::findByKey($recordTypeKey), $value)
            ->makeValidationRequest()
            ->approve($fund->organization->identity, $fund->organization);
    }
}
