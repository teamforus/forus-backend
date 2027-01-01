<?php

namespace Tests\Browser;

use App\Models\Identity;
use App\Models\Implementation;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\DuskTestCase;
use Throwable;

class EmailSetupModalTest extends DuskTestCase
{
    use HasFrontendActions;

    /**
     * @throws Throwable
     */
    public function testRequesterCanGoBackAndContinueWithoutEmail(): void
    {
        $this->browse(function (Browser $browser) {
            $identity = $this->makeIdentity();
            $this->openEmailSetup($browser, $identity);

            $browser->waitFor('@modalEmailSetup')->assertVisible('#emailSetupForm');
            $browser->click('@emailSetupSkip')->waitFor('@emailSetupContinue')->assertMissing('#emailSetupForm');
            $browser->click('@emailSetupBack')->waitFor('#emailSetupForm');

            $browser->click('@emailSetupSkip')->waitFor('@emailSetupContinue')->click('@emailSetupContinue');
            $browser->waitUntilMissing('@modalEmailSetup')->refresh();

            $this->assertIdentityAuthenticatedOnWebshop($browser, $identity);
            $browser->waitFor('#main-content')->assertMissing('@modalEmailSetup');
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     */
    public function testPrimaryEmailSkipsEmailSetup(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openEmailSetup($browser, $this->makeIdentity($this->makeUniqueEmail()));
            $browser->assertMissing('@modalEmailSetup');
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     */
    public function testPendingEmailShowsConfirmationInsteadOfForm(): void
    {
        $this->browse(function (Browser $browser) {
            $identity = $this->makeIdentity();
            $email = $identity->addEmail($this->makeUniqueEmail());

            $this->openEmailSetup($browser, $identity);
            $browser->waitFor('@emailSetupSent')->assertSeeIn('@emailSetupSent', $email->email);
            $browser->assertMissing('#emailSetupForm')->click('@modalEmailSetup .modal-close');
            $browser->waitUntilMissing('@modalEmailSetup');
            $this->logout($browser);
        });
    }

    /**
     * @param Browser $browser
     * @param Identity $identity
     * @throws Throwable
     * @return void
     */
    protected function openEmailSetup(Browser $browser, Identity $identity): void
    {
        $implementation = Implementation::byKey('nijmegen');

        $browser->visit($implementation->urlWebshop());
        $this->loginIdentity($browser, $identity);
        $this->assertIdentityAuthenticatedOnWebshop($browser, $identity);

        $browser->visit($implementation->urlWebshop('/', ['email_setup' => 1]));
        $browser->waitUntil("!window.location.href.includes('email_setup=')");
        $browser->waitFor('#main-content');
    }
}
