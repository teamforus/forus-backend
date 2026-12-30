<?php

namespace Tests\Browser;

use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\FundRequestClarification;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\RecordGroup;
use App\Models\Role;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Services\DigIdService\Models\DigIdSession;
use App\Services\EventLogService\Models\EventLog;
use App\Services\FileService\Models\File;
use App\Services\MailDatabaseLoggerService\MailDatabaseLogger;
use Facebook\WebDriver\Exception\ElementClickInterceptedException;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasFundRequestFormActions;
use Tests\Browser\Traits\NavigatesFrontendDashboard;
use Tests\Browser\Traits\RollbackModelsTrait;
use Tests\DuskTestCase;
use Tests\Traits\MakesApiRequests;
use Tests\Traits\MakesTestFundRequests;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestHouseholdApplications;
use Tests\Traits\MakesTestRecords;
use Throwable;

class FundRequestValidatorTest extends DuskTestCase
{
    use WithFaker;
    use MakesTestFunds;
    use MakesApiRequests;
    use HasFrontendActions;
    use HasFundRequestFormActions;
    use RollbackModelsTrait;
    use MakesTestFundRequests;
    use MakesTestHouseholdApplications;
    use MakesTestRecords;
    use NavigatesFrontendDashboard;

    private const array HOUSEHOLD_AMOUNTS = ['applicant' => 200, 'partner' => 200, 'child_1' => 100, 'child_2' => 335];

    /**
     * Tests the assignment of a partner BSN to a fund request.
     *
     * @throws Throwable
     * @return void
     */
    public function testFundRequestAssignPartnerBsn(): void
    {
        $fund = $this->setupNewFundAndCriteria();
        $partnerBsn = 123456782;
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $this->apiFundRequestAssignRequest(
            $fundRequest,
            $fund->organization->findEmployee($fund->organization->identity),
        )->assertSuccessful();

        $this->rollbackModels([
            [$fund->organization, $fund->organization->only(['bsn_enabled'])],
        ], function () use ($partnerBsn, $fundRequest) {
            $this->browse(function (Browser $browser) use ($partnerBsn, $fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);

                $browser
                    ->waitFor('@addPartnerBsnBtn')
                    ->click('@addPartnerBsnBtn');

                $browser
                    ->waitFor('@modalFundRequestRecordCreate')
                    ->within('@modalFundRequestRecordCreate', function (Browser $browser) use ($partnerBsn) {
                        $browser->waitFor('@partnerBsnInput');
                        $browser->type('@partnerBsnInput', $partnerBsn);
                        $browser->click('@verifyBtn');
                        $browser->waitFor('@submitBtn');
                        $browser->click('@submitBtn');
                    });

                $this->assertAndCloseSuccessNotification($browser);

                $record = $fundRequest->records()->where('record_type_key', 'partner_bsn')->first();

                $browser
                    ->waitFor('@toggleCollapseBtn')
                    ->click('@toggleCollapseBtn');

                $browser
                    ->waitFor("@tableFundRequestRecordRow$record->id")
                    ->assertSeeIn("@tableFundRequestRecordRow$record->id", $record->record_type->name)
                    ->assertSeeIn("@tableFundRequestRecordRow$record->id", $partnerBsn);

                $this->logout($browser);
            });
        }, function () use ($fundRequest) {
            $fundRequest?->fund && $this->deleteFund($fundRequest?->fund);
        });
    }

    /**
     * Check that fund-request can be accepted, refused or dismissed.
     *
     * @throws Throwable
     */
    public function testFundRequestResolving()
    {
        $fund = $this->setupNewFundAndCriteria();

        $this->rollbackModels([], function () use ($fund) {
            $this->browse(function (Browser $browser) use ($fund) {
                $fundRequest1 = $this->makeIdentityAndFundRequest($fund);

                $this->signInAndOpenFundRequestPage($browser, $fundRequest1, $fundRequest1->fund->organization->identity);

                // assign the employee and approve the fund request
                $this->assignFundRequestAsValidator($browser);
                $this->approveFundRequest($browser);
                $this->assertEquals(FundRequest::STATE_APPROVED, $fundRequest1->fresh()->state);

                // create new fund request, assign employee and assert disregarded
                $fundRequest2 = $this->makeIdentityAndFundRequest($fund);
                $this->goToFundRequestPage($browser, $fundRequest2);
                $this->assignFundRequestAsValidator($browser);
                $this->disregardFundRequest($browser);
                $this->assertEquals(FundRequest::STATE_DISREGARDED, $fundRequest2->fresh()->state);

                // create new fund request, assign employee and assert declined
                $fundRequest3 = $this->makeIdentityAndFundRequest($fund);
                $this->goToFundRequestPage($browser, $fundRequest3);
                $this->assignFundRequestAsValidator($browser);
                $this->declineFundRequest($browser);
                $this->assertEquals(FundRequest::STATE_DECLINED, $fundRequest3->fresh()->state);

                $this->logout($browser);
            });
        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * Tests the access permissions for employees based on their role and organization affiliation.
     *
     * @throws Throwable
     */
    public function testFundRequestAccessibleByEmployees()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $this->rollbackModels([], function () use ($fund, $fundRequest) {
            $this->browse(function (Browser $browser) use ($fund, $fundRequest) {
                $roles = Role::pluck('id')->toArray();

                // assert access for organization employee with correct permissions
                $employees1 = $fund->organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $roles);
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $employees1->identity);
                $this->logout($browser);

                // assert no permissions page for organization employee without correct permissions
                $employees2 = $fund->organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()));
                $this->loginIdentity($browser, $employees2->identity);
                $browser->waitFor('@noPermissionsPageContent');
                $this->logout($browser);

                // assert a missing fund request in the list for employee with correct permissions from another organization
                $otherOrganization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
                $employees3 = $otherOrganization->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $roles);
                $this->loginIdentity($browser, $employees3->identity);
                $this->assertIdentityAuthenticatedOnValidatorDashboard($browser, $employees3->identity);
                $this->goToFundRequestsPage($browser, true);

                $browser->waitFor('@tableFundRequestSearch');
                $this->typeSearchInput($browser, '@tableFundRequestSearch', $fundRequest->identity->email);
                $this->assertRowsCount($browser, 0, '@fundRequestsPageContent');
            });
        }, function () use ($fund) {
            $this->deleteFund($fund);
            $fund->organization->employees()->where('created_at', '>=', $this->testStartDateTime)->forceDelete();
        });
    }

    /**
     * Check that the employee can assign (when not already assigned) and resign (when already assigned) himself.
     * Check that employee managers can assign (when not already assigned) and
     * resign (when already assigned) other employees with the correct permissions.
     * @throws Throwable
     * @return void
     */
    public function testFundRequestAssignEmployee()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $this->rollbackModels([], function () use ($fund, $fundRequest, &$employees) {
            $this->browse(function (Browser $browser) use ($fund, $fundRequest, &$employees) {
                $rolesValidator = Role::where('key', 'validation')->pluck('id')->toArray();
                $rolesSupervisor = Role::where('key', 'supervisor_validator')->pluck('id')->toArray();

                $employeeValidator = $fund->organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $rolesValidator);
                $employeeSupervisor = $fund->organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $rolesSupervisor);

                $browser->visit($fund->urlValidatorDashboard());

                // Authorize identity and self-assign fund request
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $employeeValidator->identity);
                $this->assignFundRequestAsValidator($browser);
                $this->resignEmployee($browser);
                $this->logout($browser);

                // Authorize supervisor employee and assign validator employee
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $employeeSupervisor->identity);
                $this->assignFundRequestAsValidatorAsManager($browser, $employeeValidator);
                $this->resignEmployee($browser);
                $this->logout($browser);
            });
        }, function () use ($fund, $employees) {
            $this->deleteFund($fund);
            $fund->organization->employees()->where('created_at', '>=', $this->testStartDateTime)->forceDelete();
        });
    }

    /**
     * Tests the visibility of fund requests based on different state groups.
     *
     * @throws Throwable
     */
    public function testFundRequestFilterByState()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);
        $organization = $fundRequest->fund->organization;

        $this->rollbackModels([], function () use ($fundRequest, $organization) {
            $this->browse(function (Browser $browser) use ($fundRequest, $organization) {
                $this->signInAndOpenFundRequestsPage($browser, $organization, $organization->identity);
                $browser->waitFor('@tableFundRequestSearch');
                $this->typeSearchInput($browser, '@tableFundRequestSearch', $fundRequest->identity->email);
                $this->assertExistInList($browser, $fundRequest, 'all', true);

                // pending
                $this->assertExistInList($browser, $fundRequest, 'pending', true);
                $this->assertExistInList($browser, $fundRequest, 'assigned', false);
                $this->assertExistInList($browser, $fundRequest, 'resolved', false);
                $this->assertExistInList($browser, $fundRequest, 'expired', false);

                // assigned
                $this->goToFundRequestPage($browser, $fundRequest);
                $this->assignFundRequestAsValidator($browser);
                $browser->back();
                $browser->waitFor('@tableFundRequestSearch');

                $this->assertExistInList($browser, $fundRequest, 'pending', false);
                $this->assertExistInList($browser, $fundRequest, 'assigned', true);
                $this->assertExistInList($browser, $fundRequest, 'resolved', false);
                $this->assertExistInList($browser, $fundRequest, 'expired', false);

                // resolved
                $this->goToFundRequestPage($browser, $fundRequest);
                $this->approveFundRequest($browser);
                $browser->back();
                $browser->waitFor('@tableFundRequestSearch');

                $this->assertExistInList($browser, $fundRequest, 'pending', false);
                $this->assertExistInList($browser, $fundRequest, 'assigned', false);
                $this->assertExistInList($browser, $fundRequest, 'resolved', true);
                $this->assertExistInList($browser, $fundRequest, 'expired', false);

                // expired
                $fundRequest->update(['expire_at' => now()->subDay()]);
                $browser->refresh();
                $browser->waitFor('@tableFundRequestSearch');

                $this->assertExistInList($browser, $fundRequest, 'pending', false);
                $this->assertExistInList($browser, $fundRequest, 'assigned', false);
                $this->assertExistInList($browser, $fundRequest, 'resolved', false);
                $this->assertExistInList($browser, $fundRequest, 'expired', true);

                $this->logout($browser);
            });
        }, function () use ($fund, $fundRequest) {
            $this->deleteFund($fund);
        });
    }

    /**
     * Check that employee can create and remove their own notes.
     *
     * @throws Throwable
     */
    public function testFundRequestEmployeeNote()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $this->rollbackModels([], function () use ($fundRequest) {
            $this->browse(function (Browser $browser) use ($fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);
                $this->assignFundRequestAsValidator($browser);

                // add note
                $browser->waitFor('@addNoteBtn');
                $browser->click('@addNoteBtn');
                $browser->waitFor('@modalAddNote');

                $noteDescription = $this->faker->text();
                $browser->within('@modalAddNote', function (Browser $browser) use ($noteDescription) {
                    $browser->type('@noteInput', $noteDescription);
                    $browser->click('@submitBtn');
                });

                $this->assertAndCloseSuccessNotification($browser);

                // assert note created
                $notes = $fundRequest->notes()->get();
                $this->assertCount(1, $notes);
                $note = $notes[0];
                $this->assertEquals($noteDescription, $note->description);

                // assert see note in table
                $browser->waitFor("@noteRow$note->id");
                $browser->assertSeeIn("@noteRow$note->id", $noteDescription);

                // delete note
                $browser->waitFor("@noteMenuBtn$note->id");
                $browser->click("@noteMenuBtn$note->id");
                $browser->waitFor('@deleteNoteBtn');
                $browser->click('@deleteNoteBtn');

                // approve note delete
                $browser->waitFor('@modalDangerZone');
                $browser->waitFor('@btnDangerZoneSubmit');
                $browser->press('@btnDangerZoneSubmit');
                $browser->waitUntilMissing('@modalDangerZone');

                $browser->waitUntilMissing("@noteRow$note->id");
                $this->assertCount(0, $fundRequest->notes()->get());

                $this->logout($browser);
            });
        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * Check that the record can be edited (and it is only possible to change it to a valid value in terms of criteria).
     *
     * @throws Throwable
     */
    public function testFundRequestRecordEdit()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $this->rollbackModels([
            [$fund->organization, $fund->organization->only('allow_fund_request_record_edit')],
        ], function () use ($fundRequest) {
            $fundRequest->fund->organization
                ->forceFill(['allow_fund_request_record_edit' => true])
                ->save();

            $this->browse(function (Browser $browser) use ($fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);
                $this->assignFundRequestAsValidator($browser);
                $this->assertUpdateFundRequestRecord($browser, $fundRequest);
                $this->logout($browser);
            });
        }, function () use ($fund) {
            $this->deleteFund($fund);
        });
    }

    /**
     * Check that files/history/clarification are available.
     * @throws Throwable
     */
    public function testFundRequestRecordTabs()
    {
        $fund = $this->setupNewFundAndCriteria(true);
        $fundRequest = $this->makeIdentityAndFundRequest($fund, 2);

        $this->rollbackModels([
            [$fund->organization, $fund->organization->only('allow_fund_request_record_edit')],
        ], function () use ($fundRequest) {
            $fundRequest->fund->organization
                ->forceFill(['allow_fund_request_record_edit' => true])
                ->save();

            $this->browse(function (Browser $browser) use ($fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);
                $this->assignFundRequestAsValidator($browser);

                $fundRequest->refresh();

                $clarification = $this->requestClarification($fundRequest);
                $this->answerOnFundRequestClarification($fundRequest, $clarification);

                $clarification->refresh();

                // make record update action so the tab with history will be visible too
                $record = $this->assertUpdateFundRequestRecord($browser, $fundRequest);

                // assert files tab
                $browser
                    ->waitFor("@fundRequestRecordToggleCollapse$record->id");

                if (!$browser->element("@fundRequestRecordTabs$record->id")) {
                    $browser->click("@fundRequestRecordToggleCollapse$record->id");
                }

                $browser->waitFor("@fundRequestRecordTabs$record->id @fundRequestRecordFilesTab");
                $browser->click("@fundRequestRecordTabs$record->id @fundRequestRecordFilesTab");

                $browser->within(
                    "@fundRequestRecordTabs$record->id",
                    function (Browser $browser) use ($record) {
                        $files = $record->files()->get()->pluck('original_name')->toArray();
                        $browser->waitFor('@attachmentsTabContent');
                        array_map(fn ($file) => $browser->assertSee($file), $files);
                    }
                );

                // assert clarification tab
                $browser->waitFor("@fundRequestRecordTabs$record->id @fundRequestRecordClarificationsTab");
                $browser->click("@fundRequestRecordTabs$record->id @fundRequestRecordClarificationsTab");

                $browser->within(
                    "@fundRequestRecordTabs$clarification->fund_request_record_id",
                    function (Browser $browser) use ($clarification) {
                        $browser->waitFor('@clarificationsTabContent');
                        $browser->assertSee($clarification->question);
                        $browser->assertSee($clarification->answer);
                    }
                );

                // assert history tab
                $browser->waitFor("@fundRequestRecordTabs$record->id @fundRequestRecordHistoryTab");
                $browser->click("@fundRequestRecordTabs$record->id @fundRequestRecordHistoryTab");
                $browser->within(
                    "@fundRequestRecordTabs$record->id",
                    function (Browser $browser) use ($record) {
                        /** @var EventLog $log */
                        $log = $record->historyLogs()->first();
                        $this->assertNotNull($log);

                        $browser->waitFor('@historyTabContent');
                        $browser->waitFor("@recordHistoryRow$log->id");
                        $browser->assertSeeIn("@recordHistoryRow$log->id", 5);
                        $browser->assertSeeIn("@recordHistoryRow$log->id", $record->value);
                    }
                );

                $this->logout($browser);
            });
        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * Check that the acceptance with presets is working and only allows predefined values.
     *
     * @throws Throwable
     * @return void
     */
    public function testFundRequestAmountPresets()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $fund->updateFundsConfig([
            'allow_preset_amounts_validator' => true,
        ]);

        $fund->amount_presets()->create([
            'name' => 'AMOUNT OPTION 1',
            'amount' => 100,
        ]);

        $this->rollbackModels([], function () use ($fundRequest) {
            $this->browse(function (Browser $browser) use ($fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);
                $this->assignFundRequestAsValidator($browser);

                $amountPreset = $fundRequest->fund->amount_presets[0];
                $optionValue = $amountPreset->name . ' ' . currency_format_locale($amountPreset->amount);

                $this->assertVisibleAmountTypesWhenApproveRequest($browser, false);

                $fundRequest->fund->updateFundsConfig([
                    'allow_custom_amounts_validator' => true,
                    'custom_amount_min' => 100,
                    'custom_amount_max' => 200,
                ]);

                $browser->refresh();
                $this->assertVisibleAmountTypesWhenApproveRequest($browser, true);
                $this->approveFundRequestCustomAmount($browser, 'predefined', $optionValue);

                $this->assertEquals(FundRequest::STATE_APPROVED, $fundRequest->fresh()->state);
                $this->assertEquals($amountPreset->amount, $fundRequest->vouchers()->first()->amount);

                $this->logout($browser);
            });
        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * Check that the acceptance allows custom values within defined ranges.
     *
     * @throws Throwable
     * @return void
     */
    public function testFundRequestCustomAmounts()
    {
        $fund = $this->setupNewFundAndCriteria();
        $fundRequest = $this->makeIdentityAndFundRequest($fund);

        $fund->updateFundsConfig(['allow_preset_amounts_validator' => true]);
        $fund->amount_presets()->create([
            'name' => 'AMOUNT OPTION 1',
            'amount' => 100,
        ]);

        $fund->updateFundsConfig([
            'allow_custom_amounts_validator' => true,
            'custom_amount_min' => 100,
            'custom_amount_max' => 200,
        ]);

        $this->rollbackModels([], function () use ($fundRequest) {
            $this->browse(function (Browser $browser) use ($fundRequest) {
                $this->signInAndOpenFundRequestPage($browser, $fundRequest, $fundRequest->fund->organization->identity);
                $this->assignFundRequestAsValidator($browser);

                $this->approveFundRequestCustomAmount($browser, 'custom', 150);
                $this->assertEquals(FundRequest::STATE_APPROVED, $fundRequest->fresh()->state);
                $this->assertEquals(150, $fundRequest->vouchers()->first()->amount);

                $this->logout($browser);
            });
        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * Show the quantity error during preview and the answer error when the age requirement changes before approval.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdReviewShowsFieldErrorsOnPreviewAndApproval(): void
    {
        $fixture = DB::transaction(function (): array {
            $fixture = $this->makeHouseholdFixture(
                implementation: Implementation::byKey('nijmegen'),
                municipalityCode: '2020',
            );

            $product = $this->makeTestProduct($fixture['sponsor']);

            $fixture['adult']->fund_formula_products()->create([
                'product_id' => $product->id,
                'price' => $product->price,
                'record_type_key_multiplier' => 'adults_nth',
            ]);

            return [...$fixture, 'product' => $product];
        });

        try {
            ['adult' => $adult, 'applicant' => $applicant, 'validator' => $validator] = $fixture;

            $answers = $this->householdAnswers();
            unset($answers['municipality_code']);

            $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
            $this->makeValidatedIdentityRecordForFund($applicant, $adult, 'adults_nth', '101');

            $this->browse(function (Browser $browser) use ($request, $validator, $applicant, $adult) {
                $this->signInAndOpenFundRequestPage($browser, $request, $validator->identity);

                $preview = $this
                    ->apiFundRequestHouseholdPreviewRequest($request, $validator)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('adults_nth');

                $browser
                    ->waitFor('@fundRequestApproveBtn')
                    ->click('@fundRequestApproveBtn')
                    ->waitFor('@dangerNotification')
                    ->assertSeeIn('@dangerNotification', $preview->json('errors.adults_nth.0'))
                    ->waitUntilMissing('@householdReview');

                $this->assertAndCloseDangerNotification($browser);
                $this->makeValidatedIdentityRecordForFund($applicant, $adult, 'adults_nth', '1');
                $browser->click('@fundRequestApproveBtn')->waitFor('@householdReview @householdDelivery');

                $birthDate = $request->records->sole('record_type_key', 'birth_date');
                $birthDate->fund_criterion->update(['min' => '60']);
                $key = "records.$birthDate->id.value";

                $errors = $this
                    ->apiFundRequestHouseholdPreviewRequest($request, $validator)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors($key)
                    ->json('errors');

                $browser
                    ->click('@householdReview @submitBtn')
                    ->waitFor('@dangerNotification')
                    ->assertSeeIn('@dangerNotification', $errors[$key][0])
                    ->waitUntilMissing('@householdReview')
                    ->assertMissing('@householdHistory')
                    ->assertEnabled('@fundRequestApproveBtn');

                $this->assertTrue($request->refresh()->isPending());
                $this->assertFalse($request->vouchers()->exists());
                $this->logout($browser);
            });
        } finally {
            $fixture['adult']->fund_formula_products()->delete();
            $fixture['product']->forceDelete();
            $this->deleteHouseholdFixture($fixture);
        }
    }

    /**
     * Submit an application for two adults and two children, then check each member's profile, voucher and pass.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdApprovalGivesTheApplicantAccessToAllFourPasses(): void
    {
        $implementation = Implementation::byKey('nijmegen');

        $settings = [
            'digid_enabled' => true,
            'digid_required' => true,
            'digid_connection_type' => DigIdSession::CONNECTION_TYPE_CGI,
            'digid_app_id' => 'test',
            'digid_shared_secret' => 'test',
            'digid_a_select_server' => 'test',
        ];

        $fixture = DB::transaction(function () use ($implementation) {
            $fixture = $this->makeHouseholdFixture(['household_partner_given_name'], $implementation, '2020');
            $adult = $fixture['adult'];

            // The validator dashboard can group answers differently from the webshop.
            foreach ($adult->criteria_groups as $group) {
                $records = RecordGroup::create([
                    'title' => $group->title,
                    'organization_id' => $adult->organization_id,
                    'fund_id' => $adult->id,
                    'order' => $group->order,
                ]);

                $criteria = $adult->criteria->where('fund_criteria_group_id', $group->id);
                $records->record_group_record_types()->createMany($criteria->map->only('record_type_key'));
            }

            return $fixture;
        });

        $original = $implementation->only(array_keys($settings));

        $this->rollbackModels([[$implementation, $original]], function () use ($implementation, $settings, $fixture) {
            $implementation->forceFill($settings)->save();

            $this->browse(function (Browser $browser) use ($implementation, $fixture) {
                ['adult' => $adult, 'applicant' => $applicant, 'validator' => $validator, 'bsns' => $bsns] = $fixture;

                $this->openFundRequestFormByDigiD($browser, $implementation, $adult, $applicant);
                $this->submitHouseholdInWebshop($browser, $adult, $bsns);
                $this->logout($browser);

                $request = $adult->fund_requests()->where('identity_id', $applicant->id)->sole();
                $this->assertTrue($request->is_household && $request->isPending());
                $this->assertNull($request->employee_id);
                $this->signInAndOpenFundRequestPage($browser, $request, $validator->identity);
                $this->assignFundRequestAsValidator($browser);

                $browser
                    ->waitFor('@fundRequestApproveBtn')
                    ->assertEnabled('@fundRequestApproveBtn')
                    ->assertMissing('@addPartnerBsnBtn');

                $this->assertSame($validator->id, $request->refresh()->employee_id);

                $records = $request->records->keyBy('record_type_key');
                $this->assertCount(1, $records['household_partner_given_name']->files);

                foreach (RecordGroup::where('fund_id', $adult->id)->get() as $group) {
                    $slot = $group->title;

                    if (!isset($bsns[$slot])) {
                        continue;
                    }

                    $prefix = $slot === 'applicant' ? '' : "household_{$slot}_";
                    $name = $records[$prefix . 'given_name'];
                    $row = "@tableFundRequestRecordGroupRow$group->id";
                    $browser->waitFor($row)->assertSeeIn($row, $slot)->click($row);

                    $browser
                        ->waitFor("@tableFundRequestRecordRow$name->id")
                        ->assertSeeIn("@tableFundRequestRecordRow$name->id", $name->value);

                    if ($prefix) {
                        $record = $records[$prefix . 'bsn'];
                        $this->assertSame($bsns[$slot], $record->value);
                        $browser->assertSeeIn("@tableFundRequestRecordRow$record->id", $bsns[$slot]);
                    }
                }

                $browser->click('@fundRequestApproveBtn')->waitFor('@householdReview @householdDelivery');
                $browser->within('@householdReview', function (Browser $modal) use ($fixture) {
                    $this->assertHouseholdTable($modal, $fixture, true);
                    $modal->assertSeeIn('@householdDelivery', 'Ada Jansen');
                    $modal->assertSeeIn('@householdDelivery', 'Stationsweg 56, 6512AB NIJMEGEN');
                    $modal->assertChecked('@householdPrintRequested input');
                    $modal->click('@submitBtn');
                });

                $browser
                    ->waitUntilMissing('@householdReview')
                    ->waitFor('@householdHistory @householdMemberapplicant')
                    ->assertMissing('@fundRequestApproveBtn');

                $this->assertTrue($request->refresh()->isApproved());
                $this->goToFundRequestPage($browser, $request);
                $browser->whenAvailable('@householdHistory', function (Browser $history) use ($fixture) {
                    $this->assertHouseholdTable($history, $fixture, false);
                });

                $this->logout($browser);
                $this->assertHouseholdAwards($request, $fixture);
            });
        }, function () use ($fixture) {
            $this->deleteHouseholdFixture($fixture);
        });
    }

    /**
     * @param Browser $browser
     * @param FundRequest $fundRequest
     * @param bool $validator
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function goToFundRequestPage(Browser $browser, FundRequest $fundRequest, bool $validator = true): void
    {
        $this->goToFundRequestsPage($browser, $validator);
        $this->searchTable($browser, '@tableFundRequest', $fundRequest->identity->email, $fundRequest->id);

        $browser->click("@tableFundRequestRow$fundRequest->id");
        $browser->waitFor('@fundRequestPageContent');
    }

    /**
     * TODO: replace with dusk implementation.
     *
     * @param FundRequest $fundRequest
     * @return FundRequestClarification
     */
    protected function requestClarification(
        FundRequest $fundRequest
    ): FundRequestClarification {
        $questionData = [
            'question' => $this->faker()->text(),
            'files_requirement' => 'required',
            'text_requirement' => 'required',
            'fund_request_record_id' => $fundRequest->records[0]->id,
        ];

        $response = $this->apiMakeFundRequestClarificationRequest($fundRequest, $fundRequest->employee, $questionData)
            ->assertSuccessful()
            ->assertJsonPath('data.question', $questionData['question']);

        return FundRequestClarification::find($response->json('data.id'));
    }

    /**
     * TODO: replace with dusk implementation.
     *
     * @param FundRequest $fundRequest
     * @param FundRequestClarification $clarification
     * @return void
     */
    protected function answerOnFundRequestClarification(
        FundRequest $fundRequest,
        FundRequestClarification $clarification
    ): void {
        $answerData = ['answer' => $this->faker()->text()];
        $answerFileData = ['file' => UploadedFile::fake()->image('doc.jpg'), 'type' => 'fund_request_clarification_proof'];

        // upload files for clarification request
        $answerData['files'] = (array) $this->apiUploadFileRequest($fundRequest->identity, $answerFileData)
            ->assertSuccessful()
            ->json('data.uid');

        $this->apiRespondFundRequestClarificationRequest($clarification, $fundRequest->identity, $answerData)
            ->assertSuccessful()
            ->assertJsonPath('data.answer', $answerData['answer'])
            ->assertJsonPath('data.fund_request_record_id', $fundRequest->records[0]->id)
            ->assertJsonPath('data.state', $fundRequest->clarifications[0]::STATE_ANSWERED);
    }

    /**
     * @param Browser $browser
     * @param FundRequest $fundRequest
     * @throws TimeoutException
     * @throws \Facebook\WebDriver\Exception\ElementClickInterceptedException
     * @throws \Facebook\WebDriver\Exception\NoSuchElementException
     * @return FundRequestRecord
     */
    protected function assertUpdateFundRequestRecord(
        Browser $browser,
        FundRequest $fundRequest
    ): FundRequestRecord {
        // the first record is children_nth, and it can be an int and >= 2.
        // the value for the current fund request record is 5
        $record = $fundRequest->records()->first();

        $browser
            ->waitFor('@toggleCollapseBtn')
            ->click('@toggleCollapseBtn');

        $browser->waitFor("@fundRequestRecordMenuBtn$record->id");
        $browser->click("@fundRequestRecordMenuBtn$record->id");

        $browser->waitFor('@fundRequestRecordEditBtn');
        $browser->click('@fundRequestRecordEditBtn');

        $browser->waitFor('@modalFundRequestRecordEdit');

        $browser->within('@modalFundRequestRecordEdit', function (Browser $browser) {
            // assert validation errors because value can be >= 2
            $this->clearField($browser, '@numberInput');
            $browser->type('@numberInput', 1);
            $browser->click('@submitBtn');
            $browser->waitFor('.form-error');
            $browser->assertVisible('.form-error');

            // assert button is disabled because same value as before
            $this->clearField($browser, '@numberInput');
            $browser->type('@numberInput', 5);
            $browser->assertDisabled('@submitBtn');

            $this->clearField($browser, '@numberInput');
            $browser->type('@numberInput', 4);
            $browser->click('@submitBtn');
        });

        $this->assertAndCloseSuccessNotification($browser);
        $this->assertEquals(4, $record->refresh()->value);

        return $record;
    }

    /**
     * @param Browser $browser
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function assignFundRequestAsValidator(Browser $browser): void
    {
        $browser->waitFor('@fundRequestAssignBtn');
        $browser->click('@fundRequestAssignBtn');

        $this->assertAndCloseSuccessNotification($browser);
    }

    /**
     * @param Browser $browser
     * @param Employee $employee
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function assignFundRequestAsValidatorAsManager(Browser $browser, Employee $employee): void
    {
        $browser->waitFor('@fundRequestAssignAsSupervisorBtn');
        $browser->click('@fundRequestAssignAsSupervisorBtn');

        $browser->waitFor('@modalAssignValidator');
        $this->changeSelectControl($browser, '@employeeSelect', $employee->identity->email);

        $browser->click('@submitBtn');
        $this->assertAndCloseSuccessNotification($browser);
    }

    /**
     * @param Browser $browser
     * @throws TimeoutException
     * @throws \Facebook\WebDriver\Exception\ElementClickInterceptedException
     * @throws \Facebook\WebDriver\Exception\NoSuchElementException
     * @return void
     */
    protected function resignEmployee(Browser $browser): void
    {
        $browser->waitFor('@fundRequestResignBtn');
        $browser->click('@fundRequestResignBtn');

        $this->assertAndCloseSuccessNotification($browser);
    }

    /**
     * @param Browser $browser
     * @throws TimeoutException
     * @throws \Facebook\WebDriver\Exception\ElementClickInterceptedException
     * @throws \Facebook\WebDriver\Exception\NoSuchElementException
     * @return void
     */
    protected function approveFundRequest(Browser $browser): void
    {
        $browser->waitFor('@fundRequestApproveBtn');
        $browser->click('@fundRequestApproveBtn');

        $browser->waitFor('@modalNotification');
        $browser->within('@modalNotification', fn (Browser $browser) => $browser->click('@submitBtn'));
        $browser->waitUntilMissing('@modalNotification');
    }

    /**
     * @param Browser $browser
     * @param bool $assertVisible
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function assertVisibleAmountTypesWhenApproveRequest(Browser $browser, bool $assertVisible): void
    {
        $browser->waitFor('@fundRequestApproveBtn');
        $browser->click('@fundRequestApproveBtn');

        $browser->waitFor('@modalApproveFundRequest');
        $browser->within('@modalApproveFundRequest', function (Browser $browser) use ($assertVisible) {
            $browser->waitFor('@toggleRequestAmountType');
            $browser->click('@toggleRequestAmountType');

            if ($assertVisible) {
                $browser->waitFor('@amountOptionsSelect');
            } else {
                $browser->assertMissing('@amountOptionsSelect');
            }

            $browser->click('@closeBtn');
        });

        $browser->waitUntilMissing('@modalApproveFundRequest');
    }

    /**
     * @param Browser $browser
     * @param string $type
     * @param string|int $value
     * @param bool $skipSelectType
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function approveFundRequestCustomAmount(
        Browser $browser,
        string $type,
        string|int $value,
        bool $skipSelectType = false,
    ): void {
        $browser->waitFor('@fundRequestApproveBtn');
        $browser->click('@fundRequestApproveBtn');

        $browser->waitFor('@modalApproveFundRequest');
        $browser->within(
            '@modalApproveFundRequest',
            function (Browser $browser) use ($type, $value, $skipSelectType) {
                $browser->waitFor('@toggleRequestAmountType');
                $browser->click('@toggleRequestAmountType');

                if (!$skipSelectType) {
                    $option = match ($type) {
                        'predefined' => 'Vaste bedragen op basis van categorieën',
                        'custom' => 'Vrij bedrag',
                    };

                    $this->changeSelectControl($browser, '@amountOptionsSelect', $option);
                }

                if ($type === 'predefined') {
                    $this->changeSelectControl($browser, '@amountValueOptionsSelect', $value);
                } else {
                    $browser->waitFor('@amountCustomInput');
                    $browser->type('@amountCustomInput', $value);
                }

                $browser->click('@submitBtn');
            }
        );

        $browser->waitUntilMissing('@modalApproveFundRequest');
    }

    /**
     * @param Browser $browser
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function disregardFundRequest(Browser $browser): void
    {
        $browser->waitFor('@fundRequestDisregardBtn');
        $browser->click('@fundRequestDisregardBtn');

        $browser->waitFor('@modalDisregardFundRequest');
        $browser->within('@modalDisregardFundRequest', fn (Browser $browser) => $browser->click('@submitBtn'));

        $this->assertAndCloseSuccessNotification($browser);
    }

    /**
     * @param Browser $browser
     * @throws TimeoutException
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @return void
     */
    protected function declineFundRequest(Browser $browser): void
    {
        $browser->waitFor('@fundRequestDeclineBtn');
        $browser->click('@fundRequestDeclineBtn');

        $browser->waitFor('@modalDeclineFundRequest');
        $browser->within('@modalDeclineFundRequest', fn (Browser $browser) => $browser->click('@submitBtn'));

        $this->assertAndCloseSuccessNotification($browser);
    }

    /**
     * @param bool $requireFiles
     * @throws Throwable
     * @return Fund
     */
    protected function setupNewFundAndCriteria(bool $requireFiles = false): Fund
    {
        // create sponsor and requester identities
        $organization = Implementation::byKey('nijmegen')->organization;
        $fund = $this->makeTestFund($organization);

        $fund->criteria()->delete();

        $fund->criteria()->create([
            'value' => 2,
            'operator' => '>=',
            'show_attachment' => $requireFiles,
            'record_type_key' => 'children_nth',
        ]);

        return $fund;
    }

    /**
     * @param Fund $fund
     * @param int $filesPerRecord
     * @throws Throwable
     * @return FundRequest
     */
    protected function makeIdentityAndFundRequest(Fund $fund, int $filesPerRecord = 0): FundRequest
    {
        // create sponsor and requester identities
        $identity = $this->makeIdentity(email: $this->makeUniqueEmail(), bsn: $this->randomFakeBsn());

        $records = [[
            'fund_criterion_id' => $fund->criteria[0]?->id,
            'value' => 5,
            'files' => array_map(fn () => $this->apiUploadFileRequest($identity, [
                'file' => UploadedFile::fake()->image('doc.jpg'),
                'type' => 'fund_request_record_proof',
            ])->json('data.uid'), $filesPerRecord > 0 ? range(1, $filesPerRecord) : []),
        ]];

        return FundRequest::find($this
            ->apiMakeFundRequestRequest($identity, $fund, ['records' => $records], false)
            ->assertSuccessful()
            ->json('data.id'));
    }

    /**
     * @param Browser $browser
     * @param FundRequest $fundRequest
     * @param string $state
     * @param bool $assertExists
     * @throws TimeoutException
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @return void
     */
    protected function assertExistInList(
        Browser $browser,
        FundRequest $fundRequest,
        string $state,
        bool $assertExists,
    ): void {
        $browser->click("@fundRequestsStateTab_$state");

        if ($assertExists) {
            $browser->waitFor("@tableFundRequestRow$fundRequest->id");
            $browser->assertVisible("@tableFundRequestRow$fundRequest->id");
        } else {
            $browser->waitUntilMissing("@tableFundRequestRow$fundRequest->id");
            $this->assertRowsCount($browser, 0, '@fundRequestsPageContent');
            $browser->assertNotPresent("@tableFundRequestRow$fundRequest->id");
        }
    }

    /**
     * @param Browser $browser
     * @param FundRequest $fundRequest
     * @param Identity $identity
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function signInAndOpenFundRequestPage(
        Browser $browser,
        FundRequest $fundRequest,
        Identity $identity,
    ): void {
        $browser->visit($fundRequest->fund->urlValidatorDashboard());

        // Authorize identity
        $this->loginIdentity($browser, $identity);
        $this->assertIdentityAuthenticatedOnValidatorDashboard($browser, $identity);
        $this->selectDashboardOrganization($browser, $fundRequest->fund->organization);

        $this->goToFundRequestPage($browser, $fundRequest);
    }

    /**
     * @param Browser $browser
     * @param Organization $organization
     * @param Identity $identity
     * @throws TimeoutException
     * @return void
     */
    protected function signInAndOpenFundRequestsPage(
        Browser $browser,
        Organization $organization,
        Identity $identity,
    ): void {
        $browser->visit(Implementation::general()->urlValidatorDashboard());

        // Authorize identity
        $this->loginIdentity($browser, $identity);
        $this->assertIdentityAuthenticatedOnValidatorDashboard($browser, $identity);
        $this->selectDashboardOrganization($browser, $organization);

        $this->goToFundRequestsPage($browser, true);
    }

    /**
     * @param Browser $browser
     * @param Fund $fund
     * @param array<string, string> $bsns
     * @throws Throwable
     * @return void
     */
    private function submitHouseholdInWebshop(Browser $browser, Fund $fund, array $bsns): void
    {
        $ids = $fund->criteria->pluck('id', 'record_type_key');
        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $answers['household_child_1_bsn'] = substr($bsns['child_1'], 1);
        $answers['household_child_2_bsn'] = $bsns['child_1'];
        $partner = '@fundRequestCriterion' . $ids['household_has_partner'] . ' @controlCheckbox';
        $partnerName = '@fundRequestCriterion' . $ids['household_partner_given_name'] . ' @controlText';
        $childBsn = '@fundRequestCriterion' . $ids['household_child_2_bsn'];

        $browser
            ->waitFor('@criteriaStepsOverview')
            ->assertDontSeeIn('@criteriaStepsOverview', 'partner')
            ->assertDontSeeIn('@criteriaStepsOverview', 'child_1')
            ->click('@nextStepButton');

        $this->fillHouseholdStep($browser, $fund, 'applicant', $answers);
        $this->fillHouseholdStep($browser, $fund, 'mailing', $answers);

        $browser->waitFor($partnerName)->type($partnerName, 'Discarded');
        $this->attachFilesToFileUploader($browser);
        $browser->click('@prevStepButton')->waitFor('#criterion_' . $ids['mailing_street'])->click('@prevStepButton');
        $browser->waitFor($partner)->click($partner)->click('@prevStepButton');

        $browser
            ->waitFor('@criteriaStepsOverview')
            ->assertDontSeeIn('@criteriaStepsOverview', 'partner')
            ->assertSeeIn('@criteriaStepsOverview', 'child_1')
            ->assertSeeIn('@criteriaStepsOverview', 'child_2')
            ->assertDontSeeIn('@criteriaStepsOverview', 'child_3')
            ->click('@nextStepButton');

        $browser->waitFor($partner)->click($partner)->click('@nextStepButton');
        $browser->waitFor('#criterion_' . $ids['mailing_street'])->click('@nextStepButton');
        $browser->waitFor($partnerName)->assertInputValue($partnerName, '')->assertMissing('.file-item');
        $this->attachFilesToFileUploader($browser);
        $this->fillHouseholdStep($browser, $fund, 'partner', $answers);
        $this->fillHouseholdStep($browser, $fund, 'child_1', $answers);
        $this->fillHouseholdStep($browser, $fund, 'child_2', $answers);

        // The children have the same BSN on different steps. Submission checks both answers together.
        $browser->waitFor('@submitButton')->click('@submitButton')->waitFor("$childBsn .form-error");
        $this->assertFalse($fund->fund_requests()->exists());
        $this->clearInputCustom($browser, "$childBsn @controlText");

        $browser
            ->type("$childBsn @controlText", $bsns['child_2'])
            ->assertInputValue("$childBsn @controlText", $bsns['child_2'])
            ->click('@nextStepButton')
            ->waitFor('@submitButton');

        $answers['household_child_2_bsn'] = $bsns['child_2'];

        foreach ([
            'given_name', 'street', 'mailing_street', 'household_partner_given_name', 'household_partner_street',
            'household_partner_bsn', 'household_child_1_given_name', 'household_child_1_bsn',
            'household_child_2_given_name', 'household_child_2_bsn',
        ] as $key) {
            $browser->assertSeeIn('@fundRequestOverview' . $ids[$key], $answers[$key]);
        }

        $browser->click('@submitButton')->waitFor('@fundRequestSuccess');
    }

    /**
     * @param Browser $browser
     * @param Fund $fund
     * @param string $slot
     * @param array<string, string> $answers
     * @throws Throwable
     * @return void
     */
    private function fillHouseholdStep(Browser $browser, Fund $fund, string $slot, array $answers): void
    {
        $group = $fund->criteria_groups->sole('title', $slot);
        $criteria = $fund->criteria->where('fund_criteria_group_id', $group->id)->sortBy('order');
        $browser->waitForTextIn('.preview-item-subtitle', $slot);

        foreach ($criteria as $criterion) {
            $key = $criterion->record_type_key;
            $selector = "@fundRequestCriterion$criterion->id";
            $value = $answers[$key] ?? null;

            if ($value === null) {
                $browser->assertMissing($selector);
                continue;
            }

            if ($value === '' || $value === 'Nee') {
                continue;
            }

            $type = $criterion->record_type;
            $control = $type->control_type;

            if ($control === 'select') {
                $value = $type->record_type_options->sole('value', $value)->getAttribute('name');
            } elseif ($control === 'date') {
                $value = Carbon::parse($value)->format('d-m-Y');
            }

            $input = match ($control) {
                'select' => '@selectControl',
                'checkbox' => '@controlCheckbox',
                'date' => '@controlDate',
                default => '@controlText',
            };

            $browser->within($selector, function (Browser $field) use ($input, $control, $value) {
                $this->fillInput($field, $input, $control, $value);

                if ($control === 'date') {
                    $field->keys('@controlDate input', '{escape}')->waitUntilMissing('.react-datepicker');
                }
            });
        }

        $browser->click('@nextStepButton');
    }

    /**
     * @param Browser $browser
     * @param array $fixture
     * @param bool $preview
     * @throws Throwable
     * @return void
     */
    private function assertHouseholdTable(Browser $browser, array $fixture, bool $preview): void
    {
        $people = $this->householdDetails()['people'];
        $status = $preview ? 'eligible' : 'created';
        $browser->assertCount('[data-dusk^="householdMember"]', 4);

        foreach (self::HOUSEHOLD_AMOUNTS as $slot => $amount) {
            $child = str_starts_with($slot, 'child_');
            $fund = $fixture[$child ? 'youth' : 'adult'];
            $other = $fixture[$child ? 'adult' : 'youth'];
            $type = $fixture[$child ? 'youthType' : 'adultType'];
            $row = "@householdMember$slot";
            $details = "$row + tr";

            $this->assertMatchesRegularExpression('/^1\D+2$/u', $browser->text("$row @householdFundCount"));
            $this->assertSame('1', $browser->text("$row @householdPassCount"));
            $browser->assertAttribute("$row button", 'aria-expanded', 'false')->keys("$row button", '{enter}');
            $browser->waitFor("$details @householdFunds");

            if ($preview) {
                $browser
                    ->assertSeeIn($row, $people[$slot]['given_name'] . ' ' . $people[$slot]['family_name'])
                    ->assertVisible("$row @householdProfileNew")
                    ->keys("$details @householdProfile button", '{enter}');

                $street = $slot === 'partner' ? 'Kerkstraat' : 'Markt';
                $browser->waitForTextIn("$details @householdProfile + tr", $street);
            }

            $award = "$details @householdFund$fund->id";

            $browser
                ->keys("$details @householdFunds button", '{enter}')
                ->waitFor("$award @householdFundStatus_$status")
                ->assertVisible("$details @householdFund$other->id @householdFundReason_unmet_criteria");

            $this->assertMatchesRegularExpression('/^\D*1\D*$/u', $browser->text("$award @householdVoucherCount"));

            $browser
                ->keys("$award button", '{enter}')
                ->waitFor("$award + tr @householdVoucher_main")
                ->assertSeeIn("$award + tr @householdVoucher_main", currency_format_locale($amount))
                ->keys("$details @householdPasses button", '{enter}')
                ->waitForTextIn("$details @householdPasses + tr", $type->name);

            if (!$preview) {
                $browser->assertVisible("$details @householdPasses + tr @householdPassPrintRequested");
            }

            $browser->keys("$row button", '{enter}')->waitUntilMissing("$details @householdFunds");
        }
    }

    /**
     * @param FundRequest $request
     * @param array $fixture
     * @return void
     */
    private function assertHouseholdAwards(FundRequest $request, array $fixture): void
    {
        ['sponsor' => $sponsor, 'applicant' => $applicant, 'bsns' => $bsns] = $fixture;
        $details = $this->householdDetails();
        $members = $request->members()->with(['profile.identity', 'vouchers', 'voucher_passes'])->get();
        $this->assertSame(4, $sponsor->profiles()->count());
        $this->assertSame(4, $sponsor->voucher_passes()->count());
        $this->assertSame(4, $fixture['adult']->vouchers()->count() + $fixture['youth']->vouchers()->count());
        $this->assertFalse($sponsor->voucher_passes()->has('dcp_orders')->exists());

        foreach (self::HOUSEHOLD_AMOUNTS as $slot => $amount) {
            $child = str_starts_with($slot, 'child_');
            $fund = $fixture[$child ? 'youth' : 'adult'];
            $type = $fixture[$child ? 'youthType' : 'adultType'];
            $member = $members->sole('slot', $slot);
            $profile = $member->profile;
            $identity = $profile->identity;
            $this->assertSame($bsns[$slot], $identity->bsn);
            $this->assertSame($sponsor->id, $profile->organization_id);
            $address = $details[$slot === 'partner' ? 'partnerHome' : 'home'];
            $personal = [...$details['people'][$slot], ...$address, 'municipality_code' => $sponsor->municipality_code];

            // Trusted records keep the submitted date format. The profile stores dates as Y-m-d.
            $this->assertTrustedRecords($identity, $fund, [
                ...$personal,
                'birth_date' => Carbon::parse($personal['birth_date'])->format('d-m-Y'),
            ]);

            $values = $profile->active_profile_records()->with('record_type')->get()->pluck('value', 'record_type.key');
            $this->assertEquals([...$personal, ...($slot === 'applicant' ? $details['postal'] : [])], $values->all());

            $voucher = $member->vouchers->sole();
            $this->assertSame($fund->id, $voucher->fund_id);
            $this->assertSame($identity->id, $voucher->identity_id);
            $this->assertEquals($amount, $voucher->amount);

            $pass = $member->voucher_passes->sole();
            $this->assertSame($type->id, $pass->voucher_pass_type_id);
            $this->assertSame($identity->id, $pass->owner_identity_id);
            $this->assertSame($applicant->id, $pass->target_identity_id);
            $this->assertSame(VoucherPass::STATE_ACTIVE, $pass->state);
            $this->assertTrue($pass->print_requested);
        }
    }

    /**
     * Delete only the sponsor, household and accounts created by this test.
     *
     * @param array $fixture
     * @throws Throwable
     * @return void
     */
    private function deleteHouseholdFixture(array $fixture): void
    {
        ['adult' => $adult, 'youth' => $youth, 'sponsor' => $sponsor, 'applicant' => $applicant] = $fixture;
        $funds = [$adult->id, $youth->id];
        $requests = $adult->fund_requests()->pluck('id');
        $profiles = $sponsor->profiles()->get();
        $relatives = DB::table('identities')->where('creator_employee_id', $fixture['validator']->id);

        $addresses = $relatives->pluck('address')->merge([
            $sponsor->identity_address, $fixture['validator']->identity_address, $applicant->address,
        ]);

        File::where('identity_address', $applicant->address)->get()->each->unlink();
        DB::table('voucher_passes')->where('organization_id', $sponsor->id)->delete();
        DB::table('voucher_pass_type_funds')->whereIn('fund_id', $funds)->delete();
        DB::table('voucher_pass_types')->where('organization_id', $sponsor->id)->delete();
        DB::table('vouchers')->whereIn('fund_id', $funds)->delete();
        DB::table('fund_request_members')->whereIn('fund_request_id', $requests)->delete();
        DB::table('profile_records')->whereIn('profile_id', $profiles->modelKeys())->delete();
        DB::table('profiles')->where('organization_id', $sponsor->id)->delete();
        DB::table('records')->whereIn('identity_address', $addresses)->delete();
        DB::table('fund_requests')->whereIn('id', $requests)->delete();

        foreach ([$adult, $youth] as $fund) {
            $fund->fund_formulas()->get()->each(fn ($formula) => $formula->conditions()->delete());
            $fund->criteria()->get()->each(fn ($criterion) => $criterion->fund_criterion_rules()->delete());
            $fund->criteria()->forceDelete();
            $fund->criteria_steps()->forceDelete();
            $fund->criteria_groups()->forceDelete();
        }

        $events = DB::table('event_logs')->whereIn('identity_address', $addresses)->pluck('id');
        $emails = DB::table('email_logs')->whereIn('event_log_id', $events)->pluck('id');
        $attachments = DB::table('email_log_attachments')->whereIn('email_log_id', $emails);
        MailDatabaseLogger::make()->storage()->delete($attachments->pluck('path')->all());
        $attachments->delete();
        DB::table('email_logs')->whereIn('event_log_id', $events)->delete();
        DB::table('notifications')->whereIn('event_id', $events)->orWhere('organization_id', $sponsor->id)->delete();
        DB::table('event_logs')->whereIn('id', $events)->delete();
        DB::table('sessions')->whereIn('identity_address', $addresses)->delete();
        $relatives->delete();
        DB::table('organizations')->where('id', $sponsor->id)->delete();
        DB::table('identities')->whereIn('address', $addresses)->delete();
    }
}
