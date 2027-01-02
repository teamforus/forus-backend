<?php

namespace Tests\Traits;

use App\Enums\RecordValidationKey;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundFormula;
use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\RecordType;
use App\Models\Role;
use App\Modules\VoucherPass\Models\VoucherPassType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Throwable;

trait MakesTestHouseholdApplications
{
    use MakesTestFundRequestPrefills;
    use MakesTestFundRequests;
    use MakesTestVoucherPasses;

    /**
     * @param string[] $attachments
     * @param Implementation|null $implementation
     * @param string|null $municipalityCode
     * @throws Throwable
     * @return array{
     *     sponsor: Organization, validator: Employee, applicant: Identity, bsns: array<string, string>,
     *     adult: Fund, youth: Fund, adultType: VoucherPassType, youthType: VoucherPassType
     * }
     */
    protected function makeHouseholdFixture(
        array $attachments = [],
        ?Implementation $implementation = null,
        ?string $municipalityCode = null,
    ): array {
        // Dusk uses the server clock, storage and the existing record catalog.
        if (!$implementation) {
            $this->travelTo(Carbon::parse('2027-03-15 12:00:00'));
            Http::preventStrayRequests();
            Config::set('mail.default', 'array');
            Config::set('forus.mail.log_storage_driver', 'household-mail');
            Config::set('file.filesystem_driver', 'household-files');
            Storage::fake('household-mail');
            Storage::fake('household-files');
        }

        $sponsor = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'is_sponsor' => true,
            'municipality_code' => $municipalityCode,
            'bsn_enabled' => true,
            'allow_profiles' => true,
            'allow_voucher_passes' => true,
            'allow_requester_imports' => false,
            'allow_fund_request_record_edit' => true,
            'fund_request_resolve_policy' => Organization::FUND_REQUEST_POLICY_AUTO_REQUESTED,
        ]);

        $useCatalog = $implementation !== null;

        if ($useCatalog) {
            $roles = Role::where('key', 'validation')->pluck('id')->all();
            $validator = $sponsor->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $roles);
        } else {
            $validator = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::VALIDATE_RECORDS]);
        }

        $implementation ??= $this->makeTestImplementation($sponsor);
        $config = ['reference_date' => '2027-01-01', 'partner_deny' => false];

        $adult = $this->makeTestFund($sponsor, ['name' => 'Adult'], [
            ...$config,
            'allow_fund_request_household_profiles' => true,
        ], $implementation);

        $youth = $this->makeTestFund($sponsor, ['name' => 'Youth'], [
            ...$config,
            'allow_fund_requests' => false,
            'allow_direct_requests' => false,
        ], $implementation);

        $this->makeHouseholdCriteria($adult, $attachments, $useCatalog);

        $this->makeFundCriteria($youth, [[
            ...$this->makeCriterion('birth_date', '18', '<'),
            'compare_as_completed_years' => true,
        ]]);

        $adult->fund_formulas()->delete();
        $adult->fund_formulas()->create(['type' => FundFormula::TYPE_FIXED, 'amount' => 200]);
        $youth->fund_formulas()->delete();
        $birthDate = RecordType::where('key', 'birth_date')->sole();

        foreach (['<' => 100, '>=' => 335] as $operator => $amount) {
            $formula = $youth->fund_formulas()->create(['type' => FundFormula::TYPE_FIXED, 'amount' => $amount]);

            $formula->conditions()->create([
                'record_type_id' => $birthDate->id,
                'compare_as_completed_years' => true,
                'operator' => $operator,
                'value' => '4',
            ]);
        }

        $adult->refresh();
        $youth->refresh();
        $adultType = $this->makeVoucherPassType($sponsor, 'Gelrepas', [$adult->id]);
        $youthType = $this->makeVoucherPassType($sponsor, 'Gelrepas Kind', [$youth->id]);
        $adultType->funds()->updateExistingPivot($adult->id, ['auto_allocate' => true]);
        $youthType->funds()->updateExistingPivot($youth->id, ['auto_allocate' => true]);

        $bsns = [];

        foreach (['applicant', 'partner', 'child_1', 'child_2'] as $slot) {
            do {
                $bsn = $this->makeUniqueBsn(leadingZero: $slot === 'child_1');
            } while (in_array($bsn, $bsns, true));

            $bsns[$slot] = $bsn;
        }

        $applicant = $this->makeIdentity($this->makeUniqueEmail(), $bsns['applicant']);

        return compact('sponsor', 'validator', 'applicant', 'bsns', 'adult', 'youth', 'adultType', 'youthType');
    }

    /**
     * @param Fund $fund
     * @param string[] $attachments
     * @param bool $useCatalog
     * @return void
     */
    protected function makeHouseholdCriteria(Fund $fund, array $attachments = [], bool $useCatalog = false): void
    {
        $personal = ['given_name', 'initials', 'family_name_prefix', 'family_name', 'birth_date'];
        $address = ['street', 'house_number', 'house_letter', 'house_number_addition', 'postal_code', 'city'];
        $residence = $fund->organization->municipality_code === null ? ['municipality_code', ...$address] : $address;
        $controls = ['has_different_mailing_address', 'household_has_partner', 'household_children_count'];
        $relative = ['bsn', ...$personal, 'has_different_address', ...$residence];
        $optional = ['household_children_count', 'family_name_prefix', 'house_letter', 'house_number_addition'];

        $options = [
            'municipality_code' => ['2020', '2021'],
            'household_children_count' => ['0', '1', '2'],
        ];

        $validation = [
            'bsn' => RecordValidationKey::BSN,
            'given_name' => RecordValidationKey::PERSON_NAME,
            'initials' => RecordValidationKey::NAME_PART,
            'family_name_prefix' => RecordValidationKey::NAME_PART,
            'family_name' => RecordValidationKey::PERSON_NAME,
            'birth_date' => RecordValidationKey::BIRTH_DATE,
            'street' => RecordValidationKey::STREET_NAME,
            'house_number' => RecordValidationKey::HOUSE_NUMBER,
            'house_letter' => RecordValidationKey::HOUSE_LETTER,
            'house_number_addition' => RecordValidationKey::HOUSE_ADDITION,
            'postal_code' => RecordValidationKey::POSTCODE,
            'city' => RecordValidationKey::CITY_NAME,
        ];

        $sections = [
            'applicant' => [...$personal, ...$residence, ...$controls],
            'mailing' => $address,
            'partner' => $relative,
        ];

        $children = $useCatalog
            ? RecordType::where('key', 'household_children_count')->sole()->record_type_options->max('value')
            : 2;

        for ($i = 1; $i <= $children; $i++) {
            $sections["child_$i"] = $relative;
        }

        $criteria = [];

        foreach ($sections as $slot => $fields) {
            $group = $this->makeCriteriaGroup($fund, $slot, order: count($criteria) + 1);
            $ageOperator = str_starts_with($slot, 'child_') ? '<' : '>=';

            $prefix = match ($slot) {
                'applicant' => '',
                'mailing' => 'mailing_',
                default => "household_{$slot}_",
            };

            $dependencies = match ($slot) {
                'applicant' => [],
                'mailing' => [[
                    'record_type_key' => 'has_different_mailing_address',
                    'operator' => '=',
                    'value' => 'Ja',
                ]],
                'partner' => [['record_type_key' => 'household_has_partner', 'operator' => '=', 'value' => 'Ja']],
                default => [[
                    'record_type_key' => 'household_children_count',
                    'operator' => '>=',
                    'value' => substr($slot, 6),
                ]],
            };

            foreach ($fields as $field) {
                $key = $prefix . $field;

                [$type, $control] = match ($field) {
                    'birth_date' => [RecordType::TYPE_DATE, RecordType::CONTROL_TYPE_DATE],
                    'municipality_code' => [RecordType::TYPE_SELECT, RecordType::CONTROL_TYPE_SELECT],
                    'household_children_count' => [RecordType::TYPE_SELECT_NUMBER, RecordType::CONTROL_TYPE_SELECT],
                    'household_has_partner', 'has_different_address',
                    'has_different_mailing_address' => [RecordType::TYPE_BOOL, RecordType::CONTROL_TYPE_CHECKBOX],
                    default => [RecordType::TYPE_STRING, RecordType::CONTROL_TYPE_TEXT],
                };

                if (!$useCatalog) {
                    $recordType = $this->makeRecordTypeForKey($fund->organization, $key, $type, $control);
                    $this->assertContains($recordType->organization_id, [null, $fund->organization_id], $key);
                    $this->assertSame($type, $recordType->type, $key);

                    $recordType->fill([
                        'criteria' => true,
                        'control_type' => $control,
                        'validation_key' => $validation[$field] ?? null,
                        'profile_records' => in_array($slot, ['applicant', 'mailing']) && !in_array($field, $controls),
                    ]);

                    if (!$recordType->translation) {
                        $recordType->translateOrNew(app()->getLocale())->fill(['name' => $key]);
                    }

                    $recordType->save();

                    if ($field === 'household_children_count') {
                        $recordType->record_type_options()->whereNotIn('value', $options[$field])->delete();
                    }

                    foreach ($options[$field] ?? [] as $value) {
                        $option = $recordType->record_type_options()->firstOrCreate(['value' => $value]);

                        if (!$option->translation) {
                            $option->translateOrNew(app()->getLocale())->fill(['name' => $value]);
                            $option->save();
                        }
                    }
                }

                $rules = $dependencies;

                if (str_starts_with($prefix, 'household_') && in_array($field, $residence)) {
                    $rules[] = [
                        'record_type_key' => $prefix . 'has_different_address',
                        'operator' => '=',
                        'value' => 'Ja',
                    ];
                }

                $checkbox = $type === RecordType::TYPE_BOOL;
                $birthDate = $field === 'birth_date';

                $criterion = $birthDate
                    ? $this->makeCriterion($key, '18', $ageOperator)
                    : $this->makeCriterion($key, $checkbox ? 'Ja' : '', '*');

                $criteria[] = [
                    ...$criterion,
                    'compare_as_completed_years' => $birthDate,
                    'show_attachment' => in_array($key, $attachments, true),
                    'optional' => $checkbox || in_array($field, $optional),
                    'fund_criteria_group_id' => $group->id,
                    'step' => $slot,
                    'order' => count($criteria) + 1,
                    'rules' => $rules,
                ];
            }
        }

        $this->makeFundCriteria($fund, $criteria);
        $fund->load('criteria');
    }

    /**
     * @return array{home: array, partnerHome: array, postal: array, people: array}
     */
    protected function householdDetails(): array
    {
        $home = [
            'municipality_code' => '2020',
            'street' => 'Markt',
            'house_number' => '12',
            'postal_code' => '6811CG',
            'city' => 'Arnhem',
        ];

        $partnerHome = [
            'municipality_code' => '2021',
            'street' => 'Kerkstraat',
            'house_number' => '34',
            'postal_code' => '6971AB',
            'city' => 'Brummen',
        ];

        $postal = [
            'mailing_street' => 'Stationsweg',
            'mailing_house_number' => '56',
            'mailing_postal_code' => '6512AB',
            'mailing_city' => 'Nijmegen',
        ];

        $people = [
            'applicant' => [
                'given_name' => 'Ada',
                'initials' => 'A',
                'family_name' => 'Jansen',
                'birth_date' => '1985-05-10',
            ],
            'partner' => [
                'given_name' => 'Bram',
                'initials' => 'B',
                'family_name' => 'Bakker',
                'birth_date' => '1987-06-08',
            ],
            'child_1' => [
                'given_name' => 'Clara',
                'initials' => 'C',
                'family_name' => 'Jansen',
                'birth_date' => '2023-06-01',
            ],
            'child_2' => [
                'given_name' => 'Daan',
                'initials' => 'D',
                'family_name' => 'Jansen',
                'birth_date' => '2014-06-01',
            ],
        ];

        return compact('home', 'partnerHome', 'postal', 'people');
    }

    /**
     * @param array<string, string> $bsns
     * @param bool $mailing
     * @param bool $separatePartner
     * @return array<string, string>
     */
    protected function householdAnswers(array $bsns = [], bool $mailing = false, bool $separatePartner = false): array
    {
        [
            'home' => $home,
            'partnerHome' => $partnerHome,
            'postal' => $postal,
            'people' => $people,
        ] = $this->householdDetails();

        $children = array_intersect_key($bsns, array_flip(['child_1', 'child_2']));
        $answers = [
            ...$people['applicant'],
            'family_name_prefix' => '',
            ...$home,
            'house_letter' => '',
            'house_number_addition' => '',
            'has_different_mailing_address' => $mailing ? 'Ja' : 'Nee',
        ];

        if ($mailing) {
            $answers = [...$answers, ...$postal, 'mailing_house_letter' => '', 'mailing_house_number_addition' => ''];
        }

        $answers['household_has_partner'] = isset($bsns['partner']) ? 'Ja' : 'Nee';
        $answers['household_children_count'] = (string) count($children);

        foreach (['partner', 'child_1', 'child_2'] as $slot) {
            if (!isset($bsns[$slot])) {
                continue;
            }

            $prefix = "household_{$slot}_";
            $separate = $slot === 'partner' && $separatePartner;
            $answers[$prefix . 'bsn'] = $bsns[$slot];
            $answers[$prefix . 'family_name_prefix'] = '';
            $answers[$prefix . 'has_different_address'] = $separate ? 'Ja' : 'Nee';

            foreach ($people[$slot] as $field => $value) {
                $answers[$prefix . $field] = $value;
            }

            if ($separate) {
                foreach ($partnerHome as $field => $value) {
                    $answers[$prefix . $field] = $value;
                }

                $answers[$prefix . 'house_letter'] = '';
                $answers[$prefix . 'house_number_addition'] = '';
            }
        }

        return $answers;
    }

    /**
     * @param Fund $fund
     * @param Identity $applicant
     * @param Employee $validator
     * @param array<string, string> $answers
     * @throws Throwable
     * @return FundRequest
     */
    protected function submitAndAssignHousehold(
        Fund $fund,
        Identity $applicant,
        Employee $validator,
        array $answers,
    ): FundRequest {
        $response = $this->postHouseholdAnswers($fund, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();

        return $request->refresh();
    }

    /**
     * @param Fund $fund
     * @param array<string, string> $answers
     * @param array<string, string> $files
     * @return array
     */
    protected function householdRecords(Fund $fund, array $answers, array $files = []): array
    {
        $records = [];

        foreach ($answers as $key => $value) {
            $record = $this->makeRequestCriterionValue($fund, $key, $value);

            if (isset($files[$key])) {
                $record['files'] = [$files[$key]];
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param Fund $fund
     * @param Identity $applicant
     * @param array<string, string> $answers
     * @param array<string, string> $files
     * @param bool $validate
     * @return TestResponse
     */
    protected function postHouseholdAnswers(
        Fund $fund,
        Identity $applicant,
        array $answers,
        array $files = [],
        bool $validate = false,
    ): TestResponse {
        return $this->apiMakeFundRequestRequest(
            $applicant,
            $fund,
            ['records' => $this->householdRecords($fund, $answers, $files)],
            $validate,
            $this->makeWebshopHeaders($applicant, $fund),
        );
    }
}
