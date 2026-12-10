<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesRouteModels;
use App\Models\Employee;
use App\Models\Identity;
use App\Models\IdentityProxy;
use App\Models\Implementation;
use App\Models\Organization;
use App\Rules\BsnRule;
use App\Rules\MarkdownTextLengthRule;
use App\Services\Forus\Notification\NotificationService;
use App\Traits\ThrottleWithMeta;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Psr\Log\LoggerInterface;

class BaseFormRequest extends \Illuminate\Foundation\Http\FormRequest
{
    use ThrottleWithMeta;
    use ResolvesRouteModels;

    protected string $message;

    /**
     * @return array
     * @noinspection PhpUnused
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param string $message
     * @throws AuthorizationException
     * @noinspection PhpUnused
     */
    public function deny(string $message): void
    {
        $this->message = $message;
        $this->failedAuthorization();
    }

    /**
     * @return string|null
     */
    public function auth_address(): ?string
    {
        return $this->identity()?->address;
    }

    /**
     * @return int|null
     */
    public function auth_id(): ?int
    {
        return $this->identity()?->id;
    }

    /**
     * @param string|null $default
     * @return string|null
     * @noinspection PhpUnused
     */
    public function client_type(?string $default = null): ?string
    {
        return $this->header('Client-Type', $default);
    }

    /**
     * @param int|null $default
     * @return int|null
     * @noinspection PhpUnused
     */
    public function client_version(?int $default = null): ?int
    {
        return $this->header('Client-Version', $default);
    }

    /**
     * @return string|null
     * @noinspection PhpUnused
     */
    public function implementation_key(): ?string
    {
        return $this->header('Client-Key', Implementation::KEY_GENERAL);
    }

    /**
     * @return Implementation|null
     */
    public function implementation(): ?Implementation
    {
        return Implementation::findAndMemo($this->implementation_key());
    }

    /**
     * @return bool
     */
    public function isAuthenticated(): bool
    {
        return (bool) $this->auth_address();
    }

    /**
     * @return NotificationService
     * @noinspection PhpUnused
     */
    public function notification_repo(): NotificationService
    {
        return resolve('forus.services.notification');
    }

    /**
     * @param int $max
     * @return string
     */
    public function qRule(int $max = 400): string
    {
        return "nullable|string|max:$max";
    }

    /**
     * @param int $max
     * @return string
     */
    public function perPageRule(int $max = 100): string
    {
        return "sometimes|integer|min:0|max:$max";
    }

    /**
     * @return string
     */
    public function pageRule(): string
    {
        return 'sometimes|integer|min:1';
    }

    /**
     * @param ...$columns
     * @return array
     */
    public function orderByRules(...$columns): array
    {
        return [
            'order_by' => ['nullable', 'string', Rule::in($columns)],
            'order_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ];
    }

    /**
     * @return array
     */
    public function emailRules(): array
    {
        return [
            'string',
            'max:191',
            'email:strict,filter_unicode',
        ];
    }

    /**
     * @param bool $required
     * @param int $min
     * @param int $max
     * @return array
     */
    public function noteRules(bool $required = false, int $min = 0, int $max = 2000): array
    {
        return array_values(array_filter([
            $required ? 'required' : 'nullable',
            'string',
            $min > 0 ? "min:$min" : null,
            "max:$max",
        ]));
    }

    /**
     * @return array
     */
    public function bsnRules(): array
    {
        return [
            new BsnRule(),
        ];
    }

    /**
     * @param int $perPage
     * @param array $columns
     * @return array
     */
    public function sortableResourceRules(int $perPage = 100, array $columns = []): array
    {
        return array_merge([
            'q' => $this->qRule(),
            'per_page' => $this->perPageRule($perPage),
        ], $this->orderByRules(...$columns));
    }

    /**
     * @param array|string $types
     * @return array
     */
    public function resourceTypeRule(array|string $types = 'default'): array
    {
        return [
            'nullable',
            'string',
            Rule::in($types),
        ];
    }

    /**
     * @param $abilityOrRules
     * @param array $arguments
     * @return bool
     */
    public function gateAllows($abilityOrRules, array $arguments = []): bool
    {
        if (is_array($abilityOrRules)) {
            foreach ($abilityOrRules as $ability => $arguments) {
                if (!Gate::allows($ability, $arguments)) {
                    return false;
                }
            }

            return true;
        }

        return Gate::allows($abilityOrRules, $arguments);
    }

    /**
     * @return bool
     */
    public function isMeApp(): bool
    {
        return in_array($this->client_type(), config('forus.clients.mobile'));
    }

    /**
     * @param Organization $organization
     * @return Employee|null
     */
    public function employee(Organization $organization): ?Employee
    {
        return $organization->findEmployee($this->auth_address());
    }

    /**
     * @return LoggerInterface
     */
    public function logger(): LoggerInterface
    {
        return logger();
    }

    /**
     * @return Identity|null
     */
    public function identity(): ?Identity
    {
        return $this->user() instanceof Identity ? $this->user() : null;
    }

    /**
     * @return IdentityProxy|Model|null
     */
    public function identityProxy(): IdentityProxy|Model|null
    {
        return $this->identity()?->proxies->where('access_token', $this->bearerToken())->first();
    }

    /**
     * @return bool
     */
    public function identityProxy2FAConfirmed(): bool
    {
        return $this->identityProxy()?->is2FAConfirmed();
    }

    /**
     * @return bool
     */
    public function isWebshop(): bool
    {
        return $this->client_type() == $this->implementation()::FRONTEND_WEBSHOP;
    }

    /**
     * @return bool
     */
    public function isSponsorDashboard(): bool
    {
        return $this->client_type() == $this->implementation()::FRONTEND_SPONSOR_DASHBOARD;
    }

    /**
     * @return bool
     */
    public function isProviderDashboard(): bool
    {
        return $this->client_type() == $this->implementation()::FRONTEND_PROVIDER_DASHBOARD;
    }

    /**
     * @return bool
     */
    public function isValidatorDashboard(): bool
    {
        return $this->client_type() == $this->implementation()::FRONTEND_VALIDATOR_DASHBOARD;
    }

    /**
     * @return bool
     */
    public function isDashboard(): bool
    {
        return $this->isSponsorDashboard() || $this->isProviderDashboard() || $this->isValidatorDashboard();
    }

    /**
     * @return array
     */
    public function attributes(): array
    {
        $attributes = trans('validation.attributes');
        $attributes = is_array($attributes) ? $attributes : [];
        $keys = [];

        foreach (array_keys($attributes) as $key) {
            $keys[$key] = trans("validation.attributes.$key");
        }

        return $keys;
    }

    /**
     * Handle a failed authorization attempt.
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return void
     * @noinspection PhpUnused
     */
    protected function failedAuthorization(): void
    {
        throw new AuthorizationException($this->message ?? null);
    }

    /**
     * @return string[]
     */
    protected function uploadedCSVFileRules(): array
    {
        return [
            'file' => 'nullable|array|size:6',
            'file.name' => 'required_with:file|string',
            'file.content' => 'required_with:file|string',
            'file.total' => 'required_with:file|numeric',
            'file.chunk' => 'required_with:file|numeric',
            'file.chunks' => 'required_with:file|numeric',
            'file.chunkSize' => 'required_with:file|numeric',
        ];
    }

    /**
     * @param array $fields
     * @param string[] $formats
     * @return array
     */
    protected function exportableResourceRules(array $fields, array $formats = ['xls', 'csv']): array
    {
        return [
            'fields' => 'nullable|array',
            'fields.*' => ['nullable', Rule::in($fields)],
            'data_format' => ['nullable', Rule::in($formats)],
        ];
    }

    /**
     * @param int $minLength
     * @param int $maxLength
     * @param int $max
     * @return array
     */
    protected function markdownRules(int $minLength, int $maxLength, int $max = 25000): array
    {
        return ['bail', 'string', "max:$max", new MarkdownTextLengthRule(minLength: $minLength, maxLength: $maxLength)];
    }
}
