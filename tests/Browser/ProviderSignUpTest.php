<?php

namespace Tests\Browser;

use App\Models\Identity;
use App\Models\Implementation;
use App\Services\MailDatabaseLoggerService\Traits\AssertsSentEmails;
use Facebook\WebDriver\Exception\ElementClickInterceptedException;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;
use Illuminate\Support\Carbon;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasSignUpActions;
use Tests\DuskTestCase;
use Tests\Traits\MakesTestIdentities;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class ProviderSignUpTest extends DuskTestCase
{
    use AssertsSentEmails;
    use HasFrontendActions;
    use HasSignUpActions;
    use MakesTestIdentities;
    use MakesTestOrganizations;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        static::closeAll();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderSignupEmailFlow(): void
    {
        $startTime = Carbon::now();
        $implementation = Implementation::where('key', 'nijmegen')->first();

        $this->browse(function (Browser $browser) use ($startTime, $implementation) {
            $browser->visit($implementation->urlProviderDashboard('aanmelden'));
            $email = $this->makeUniqueEmail('provider');

            $this->signUpWithEmail($browser, $email, $startTime);

            $this->fillSignUpOrganizationForm($browser);
            $this->nextSignUpStep($browser);

            $this->addEmployee($browser);

            $browser
                ->waitFor('@finishBtn')
                ->click('@finishBtn');

            $identity = Identity::findByEmail($email);
            $this->assertIdentityAuthenticatedOnProviderDashboard($browser, $identity);
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSeveralOrganizationsAdd(): void
    {
        $startTime = Carbon::now();
        $implementation = Implementation::where('key', 'nijmegen')->first();

        $this->browse(function (Browser $browser) use ($startTime, $implementation) {
            $browser->visit($implementation->urlProviderDashboard('aanmelden'));
            $email = $this->makeUniqueEmail('provider');

            $this->signUpWithEmail($browser, $email, $startTime);

            // create first organization
            $this->fillSignUpOrganizationForm($browser);
            $this->nextSignUpStep($browser);

            // assert visible step EMPLOYEES
            $browser
                ->waitFor('@stepEmployees')
                ->assertVisible('@stepEmployees');

            $this->previousSignUpStep($browser);

            // as we already have organization previous step must be organization select step
            $browser
                ->waitFor('@stepSelectOrganization')
                ->assertVisible('@stepSelectOrganization');

            // assert created organization exists and selectable
            $browser
                ->waitFor('@organizationItem0')
                ->assertVisible('@organizationItem0')
                ->assertMissing('@organizationItem1')
                ->click('@organizationItem0');

            // assert after selecting organization next step is EMPLOYEES
            $browser
                ->waitFor('@stepEmployees')
                ->assertVisible('@stepEmployees');

            $this->previousSignUpStep($browser);

            // go to previous step and add new organization
            $browser
                ->waitFor('@stepSelectOrganization')
                ->assertVisible('@stepSelectOrganization')
                ->waitFor('@addOrganizationBtn')
                ->click('@addOrganizationBtn');

            $this->fillSignUpOrganizationForm($browser);
            $this->nextSignUpStep($browser);

            $browser
                ->waitFor('@stepEmployees')
                ->assertVisible('@stepEmployees');

            $this->previousSignUpStep($browser);

            // go to previous step and accept that two created organization are visible
            $browser
                ->waitFor('@stepSelectOrganization')
                ->assertVisible('@stepSelectOrganization');

            $browser
                ->waitFor('@organizationItem0')
                ->assertVisible('@organizationItem0')
                ->waitFor('@organizationItem1')
                ->assertVisible('@organizationItem1');

            $browser->refresh();
            $this->assertIdentityAuthenticatedOnProviderDashboard($browser, Identity::findByEmail($email));
            $this->logout($browser);

            // assert after logout login page is visible
            $browser
                ->waitFor('@loginPage')
                ->assertVisible('@loginPage');
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOrganizationValidation(): void
    {
        $startTime = Carbon::now();
        $implementation = Implementation::where('key', 'nijmegen')->first();

        $this->browse(function (Browser $browser) use ($startTime, $implementation) {
            $browser->visit($implementation->urlProviderDashboard('aanmelden'));
            $email = $this->makeUniqueEmail('provider');

            $this->signUpWithEmail($browser, $email, $startTime);
            $this->assertSignUpOrganizationFormValidation($browser);
        });
    }

    /**
     * @param Browser $browser
     * @param string $email
     * @param Carbon $startTime
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    protected function signUpWithEmail(Browser $browser, string $email, Carbon $startTime): void
    {
        $browser
            ->waitFor('@stepGeneral')
            ->assertVisible('@stepGeneral');

        $this->nextSignUpStep($browser);

        $browser
            ->waitFor('@stepInfoRequirements')
            ->assertVisible('@stepInfoRequirements');

        $this->nextSignUpStep($browser);

        $browser
            ->waitFor('@stepCreateProfile')
            ->assertVisible('@stepCreateProfile');

        $this->submitSignUpEmailForm($browser, $email, $startTime);
    }

    /**
     * @param Browser $browser
     * @throws \Facebook\WebDriver\Exception\ElementClickInterceptedException
     * @throws \Facebook\WebDriver\Exception\NoSuchElementException
     * @throws \Facebook\WebDriver\Exception\TimeoutException
     * @return void
     */
    protected function addEmployee(Browser $browser): void
    {
        $employeeEmail = $this->makeUniqueEmail('employee');

        $browser
            ->waitFor('@stepEmployees')
            ->assertVisible('@stepEmployees');

        $this->fillSignUpInput($browser, '@emailInput', $employeeEmail);

        $browser
            ->waitFor('@submitEmployeeForm')
            ->click('@submitEmployeeForm');

        $browser
            ->waitFor('@modalNotification')
            ->assertVisible('@modalNotification')
            ->waitFor('@submitBtn')
            ->click('@submitBtn')
            ->waitUntilMissing('@modalNotification');

        $browser->waitForTextIn('@stepEmployees', $employeeEmail);

        $browser
            ->waitFor('@deleteEmployeeBtn0')
            ->click('@deleteEmployeeBtn0');

        $browser->waitUntilMissingText($employeeEmail);
    }
}
