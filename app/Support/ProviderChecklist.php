<?php

namespace App\Support;

use App\Models\DemoTransaction;
use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\FundQuery;

class ProviderChecklist
{
    /**
     * @param Organization $organization
     * @param Identity $identity
     */
    public function __construct(
        protected Organization $organization,
        protected Identity $identity,
    ) {
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        $steps = array_values(array_filter([
            $this->can(Permission::MANAGE_ORGANIZATION) ? $this->organizationStep() : null,
            $this->can(Permission::MANAGE_OFFICES) ? $this->officesStep() : null,
            $this->can(Permission::MANAGE_EMPLOYEES) ? $this->employeesStep() : null,
            $this->can(Permission::MANAGE_PRODUCTS) ? $this->productsStep() : null,
            $this->can(Permission::SCAN_VOUCHERS) ? $this->appStep() : null,
            $this->can(Permission::MANAGE_PROVIDER_FUNDS) ? $this->fundsStep() : null,
            $this->can(Permission::MANAGE_PRODUCTS) ? $this->fundProductsStep() : null,
        ]));

        $done = array_sum(array_column($steps, 'done'));
        $total = array_sum(array_column($steps, 'total'));

        return [
            'steps' => $steps,
            'done' => $done,
            'total' => $total,
            'percentage' => $total > 0 ? (int) round($done / $total * 100) : 100,
        ];
    }

    /**
     * @return array
     */
    protected function organizationStep(): array
    {
        return $this->makeStep('organization', [
            $this->makePoint('organization', 'logo', $this->organization->logo()->exists()),
            $this->makePoint('organization', 'website', !empty($this->organization->website)),
            $this->makePoint('organization', 'btw', !empty($this->organization->btw)),
        ]);
    }

    /**
     * @return array
     */
    protected function officesStep(): array
    {
        return $this->makeStep('offices', [
            $this->makePoint('offices', 'office', $this->organization->offices()->exists()),
        ]);
    }

    /**
     * @return array
     */
    protected function employeesStep(): array
    {
        return $this->makeStep('employees', [
            $this->makePoint('employees', 'employee', $this->organization->employees()->exists()),
        ]);
    }

    /**
     * @return array
     */
    protected function productsStep(): array
    {
        $hasProducts = $this->organization->products_provider()->exists();
        $hasProductsWithoutPhoto = $this->organization->products_provider()->doesntHave('photos')->exists();

        return $this->makeStep('products', [
            $this->makePoint('products', 'product', $hasProducts),
            $this->makePoint('products', 'photos', $hasProducts && !$hasProductsWithoutPhoto),
        ]);
    }

    /**
     * @return array
     */
    protected function appStep(): array
    {
        $hasDemoTransaction = $this->organization
            ->demo_transactions()
            ->where('state', DemoTransaction::STATE_ACCEPTED)
            ->exists();

        $usesApp = $hasDemoTransaction || $this->hasProviderPayment();

        return $this->makeStep('app', [
            $this->makePoint('app', 'download', $usesApp),
            $this->makePoint('app', 'demo_transaction', $usesApp),
        ]);
    }

    /**
     * @return bool
     */
    protected function hasProviderPayment(): bool
    {
        return $this->organization
            ->voucher_transactions()
            ->where('initiator', VoucherTransaction::INITIATOR_PROVIDER)
            ->where('state', '!=', VoucherTransaction::STATE_CANCELED)
            ->doesntHave('product_reservation')
            ->exists();
    }

    /**
     * @return array
     */
    protected function fundsStep(): array
    {
        $hasAcceptedFund = $this->organization
            ->fund_providers()
            ->where('state', FundProvider::STATE_ACCEPTED)
            ->exists();

        return $this->makeStep('funds', [
            $this->makePoint('funds', 'applied', $this->organization->fund_providers()->exists()),
            $this->makePoint('funds', 'accepted', $hasAcceptedFund),
        ]);
    }

    /**
     * @return array|null
     */
    protected function fundProductsStep(): ?array
    {
        $funds = FundQuery::whereProviderProductsRequired(Fund::query(), $this->organization->id, onlyWithoutProducts: false)
            ->orderBy('name')
            ->get();

        if ($funds->isEmpty()) {
            return null;
        }

        $hasProducts = $this->organization->products()->exists();

        return $this->makeStep('fund_products', $funds->map(fn (Fund $fund) => [
            'key' => "fund_$fund->id",
            'title' => __('provider-checklist.fund_products.points.fund', ['fund' => $fund->name]),
            'done' => $hasProducts,
        ])->all());
    }

    /**
     * @param string $key
     * @param array $points
     * @return array
     */
    protected function makeStep(string $key, array $points): array
    {
        return [
            'key' => $key,
            'title' => __("provider-checklist.$key.title"),
            'description' => __("provider-checklist.$key.description"),
            'button' => __("provider-checklist.$key.button"),
            'points' => $points,
            'done' => count(array_filter($points, fn (array $point) => $point['done'])),
            'total' => count($points),
        ];
    }

    /**
     * @param string $step
     * @param string $key
     * @param bool $done
     * @return array
     */
    protected function makePoint(string $step, string $key, bool $done): array
    {
        return [
            'key' => $key,
            'title' => __("provider-checklist.$step.points.$key"),
            'done' => $done,
        ];
    }

    /**
     * @param string $permission
     * @return bool
     */
    protected function can(string $permission): bool
    {
        return $this->organization->identityCan($this->identity, $permission);
    }
}
