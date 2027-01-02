<?php

namespace App\Console\Commands\Household;

use App\Models\Fund;
use App\Models\FundCriterionRule;
use App\Models\RecordGroup;
use App\Models\RecordGroupRecordType;
use App\Models\RecordType;
use App\Services\FundRequest\HouseholdFormDefinition as Form;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class HouseholdConfiguration
{
    public const string ENABLE = 'Enable household applications';
    public const string REQUIRED = 'Gelrepas required questions';
    public const string FULL = 'Gelrepas full form';
    public const string VALIDATORS = 'Gelrepas validator groups';
    public const string INDIVIDUAL = 'Gelrepas individual criteria';

    public array $conflicts = [];
    public array $steps = [];
    public array $groups = [];
    public array $questions = [];
    public array $orderChanges = [];
    public array $rules = [];
    public array $validators = [];
    public array $typeCorrections = [];
    public array $criterionCorrections = [];
    public array $counts;

    private readonly array $configuration;

    /**
     * Prepare changes for review without updating the fund or any shared record type.
     *
     * @param HouseholdInspection $report
     * @param string $action
     * @param string|null $minAge
     * @param string|null $maxAge
     */
    public function __construct(
        public readonly HouseholdInspection $report,
        public readonly string $action,
        private readonly ?string $minAge = null,
        private readonly ?string $maxAge = null,
    ) {
        $fund = $report->fund;

        // Compare the inputs to the confirmed plan even when the inspection found no issues.
        $attributes = static fn (Model $model) => $model->getRawOriginal();

        $this->configuration = [
            $fund->getRawOriginal(),
            $fund->fund_config?->getRawOriginal(),
            $fund->organization?->name,
            $fund->organization?->municipality_code,
            $fund->effectiveReferenceDate()->toDateString(),
            $report->passes,
            $report->assignments,
            $report->usageWarnings,
            $fund->criteria_steps->map($attributes)->all(),
            $fund->criteria_groups->map($attributes)->all(),
            $fund->criteria->map($attributes)->all(),
            $report->validatorGroups->map($attributes)->all(),
            $fund->criteria->pluck('fund_criterion_rules')->collapse()->map($attributes)->all(),
            $report->types->map($attributes)->all(),
            $report->types->pluck('record_type_options')->collapse()->map($attributes)->all(),
        ];

        $this->conflicts = Arr::flatten($report->formErrors);

        if ($action === self::ENABLE) {
            $this->conflicts = Arr::flatten([$this->conflicts, $report->missing, $report->activationErrors]);
            $this->counts = ['Household mode' => [(int) $fund->usesHouseholdForm(), (int) !$fund->usesHouseholdForm()]];

            return;
        }

        if (!$fund->organization || !$fund->fund_config) {
            $this->conflicts[] = 'The sponsor and fund settings must exist.';
        } elseif (in_array($action, [self::REQUIRED, self::FULL], true)) {
            $this->criterionCorrections = $report->criterionCorrections;

            foreach ($report->typeCorrections as $key => $groups) {
                if (!$report->criteria->has($key) && !$this->includesQuestion($report->questions[$key]['field'])) {
                    continue;
                }

                foreach ($groups as $group => $changes) {
                    $this->typeCorrections[$group][$key] = $changes;
                }
            }
        }

        if ($action === self::VALIDATORS) {
            $this->conflicts = [...$this->conflicts, ...Arr::flatten($report->missing)];
        }

        if (!$this->conflicts) {
            match ($action) {
                self::VALIDATORS => $this->planValidatorGroups(),
                self::REQUIRED, self::FULL => $this->planQuestions(),
                self::INDIVIDUAL => $this->planIndividualCriteria(),
            };
        }

        $this->counts = $action === self::VALIDATORS ? [
            'Validator groups' => [
                $report->validatorGroups->where('fund_id', $fund->id)->count(),
                collect($this->validators)->whereNull('id')->count(),
            ],
            'Validator fields' => [
                count(array_filter($report->assignments, static fn ($groups) => isset($groups['fund']))),
                array_sum(array_map(static fn ($group) => count($group['keys']), $this->validators)),
            ],
        ] : [
            'Steps' => [$fund->criteria_steps->count(), collect($this->steps)->whereNull('id')->count()],
            'Form groups' => [$fund->criteria_groups->count(), collect($this->groups)->whereNull('id')->count()],
            'Questions' => [$fund->criteria->count(), count($this->questions)],
            'Dependencies' => [$report->ruleCount, count($this->rules)],
        ];
    }

    /**
     * @param list<string> $confirmedGroups
     * @param bool $correctCriteria
     * @throws Throwable
     * @return void
     */
    public function applyCorrections(array $confirmedGroups, bool $correctCriteria): void
    {
        $types = [];

        foreach ($confirmedGroups as $group) {
            $types = array_replace_recursive($types, $this->typeCorrections[$group]);
        }

        DB::transaction(function () use ($types, $correctCriteria) {
            $fund = $this->lockFund();

            if ($types) {
                RecordType::whereIn('key', array_keys($types))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');
            }

            $current = $this->rebuild($fund);

            if (
                $current->configuration !== $this->configuration ||
                $current->typeCorrections !== $this->typeCorrections
            ) {
                throw new RuntimeException('The configuration changed. Review the new plan.');
            }

            foreach ($types as $key => $changes) {
                $type = $current->report->types->get($key);

                if (isset($changes['name_nl'])) {
                    HouseholdRecordTypes::saveDutchName($type, $changes['name_nl']);
                    unset($changes['name_nl']);
                }

                if ($changes && !$type->update($changes)) {
                    throw new RuntimeException("Could not update record type $key.");
                }
            }

            if ($correctCriteria) {
                foreach ($current->criterionCorrections as $key => $optional) {
                    if (!$current->report->criteria->get($key)->update(['optional' => $optional])) {
                        throw new RuntimeException("Could not update question $key.");
                    }
                }
            }
        });
    }

    /**
     * Rebuild the confirmed plan under lock. No operator input is needed inside the transaction.
     *
     * @throws Throwable
     * @return void
     */
    public function apply(): void
    {
        if ($this->conflicts || (!$this->orderChanges && !array_sum(array_column($this->counts, 1)))) {
            return;
        }

        DB::transaction(function () {
            $fund = $this->lockFund();
            $current = $this->rebuild($fund);

            if (
                $current->conflicts ||
                $current->changes() !== $this->changes() ||
                $current->configuration !== $this->configuration
            ) {
                throw new RuntimeException('The configuration changed. Review the new plan.');
            }

            if ($this->action === self::ENABLE) {
                $fund->fund_config->allow_fund_request_household_profiles = true;
                $fund->fund_config->save();

                Form::forReview($fund->refresh());

                return;
            }

            if ($this->action === self::VALIDATORS) {
                $current->saveValidatorGroups();
            } else {
                $current->saveQuestions();
            }

            $after = $this->rebuild($fund->refresh());

            foreach ($this->counts as $section => [$before, $added]) {
                if ($after->counts[$section] !== [$before + $added, 0] || $after->conflicts || $after->orderChanges) {
                    throw new RuntimeException('The saved configuration does not match the plan.');
                }
            }
        });
    }

    /**
     * @param Fund $fund
     * @return self
     */
    private function rebuild(Fund $fund): self
    {
        $report = new HouseholdInspection($fund, $this->action === self::INDIVIDUAL);

        return new self($report, $this->action, $this->minAge, $this->maxAge);
    }

    /**
     * @return void
     */
    private function planIndividualCriteria(): void
    {
        $order = (int) $this->report->fund->criteria->max('order');

        foreach (array_diff_key($this->report->questions, $this->report->criteria->all()) as $key => $question) {
            $order += 10;
            $this->questions[$key] = ['attributes' => $this->attributes($key, $question, $order)];
        }
    }

    /**
     * Keep the Gelrepas display order independent of the order used for validation.
     *
     * @return array<string, array{array{int, string}, array{int, string}, int, string}>
     */
    private function layout(): array
    {
        $name = ['given_name', 'initials', 'family_name_prefix', 'family_name'];
        $personal = ['birth_date', 'gender'];
        $address = ['street', 'house_number', 'house_letter', 'house_number_addition', 'postal_code', 'city'];

        $residence = isset($this->report->questions['municipality_code'])
            ? ['municipality_code', ...$address]
            : $address;

        $sections = [
            ['Uw persoonsgegevens', 'Naam', 'Aanvrager', 'applicant', $name],
            ['Uw persoonsgegevens', 'Persoonsgegevens', 'Aanvrager', 'applicant', $personal],
            ['Uw adres', 'Woonadres', 'Woonadres', 'applicant', [...$residence, Form::HAS_DIFFERENT_MAILING_ADDRESS]],
            ['Uw adres', 'Postadres', 'Postadres', 'mailing', $address],
            ['Uw huishouden', 'Uw huishouden', 'Huishouden', 'applicant', [Form::HAS_PARTNER, Form::CHILDREN_COUNT]],
        ];

        for ($number = 0; $number <= $this->report->capacity; $number++) {
            $slot = $number ? "child_$number" : 'partner';
            $person = $number ? "kind $number" : 'uw partner';
            $step = ucfirst($person);
            $validator = $number ? $step : 'Partner';

            $sections[] = [$step, "Naam van $person", $validator, $slot, $name];

            $sections[] = [
                $step, "Persoonsgegevens van $person", $validator, $slot,
                ['bsn', ...$personal, Form::HAS_DIFFERENT_ADDRESS],
            ];

            $sections[] = [$step, "Woonadres van $person", $validator, $slot, $residence];
        }

        $layout = [];
        $steps = [];
        $keys = [];

        foreach ($this->report->questions as $key => $question) {
            $keys[$question['slot']][$question['field']] = $key;
        }

        foreach ($sections as $index => [$step, $group, $validator, $slot, $fields]) {
            $steps[$step] ??= count($steps) + 1;

            foreach ($fields as $field) {
                $key = $keys[$slot][$field];
                $layout[$key] = [[$steps[$step], $step], [$index + 1, $group], count($layout) + 1, $validator];
            }
        }

        return $layout;
    }

    /**
     * @param string $field
     * @return bool
     */
    private function includesQuestion(string $field): bool
    {
        return $field !== 'gender' && ($this->action === self::FULL || !in_array($field, Form::OPTIONAL_FIELDS, true));
    }

    /**
     * Apply the template order within the existing steps and groups. Sponsor questions keep their positions.
     *
     * @return void
     */
    private function planQuestions(): void
    {
        $report = $this->report;
        $layout = $this->layout();
        $positions = $report->positions;
        $occupied = [];

        foreach ($report->additional as $key => $criterion) {
            $occupied[$criterion->fund_criteria_step_id][$criterion->order] = $key;
        }

        foreach ($layout as $key => [$step, $group, $position]) {
            $question = $report->questions[$key];
            $criterion = $report->criteria->get($key);
            $field = $question['field'];
            $order = $position * 10;

            if ($criterion) {
                $stepId = $criterion->fund_criteria_step_id;

                if ($criterion->order !== $order) {
                    $this->orderChanges[$key] = $order;
                    $positions[$key][2] = $order;
                }
            } else {
                if (!$this->includesQuestion($field)) {
                    continue;
                }

                if (isset($report->invalidSources[$key])) {
                    $this->conflicts[] = $report->invalidSources[$key];

                    continue;
                }

                $this->place($layout, $step, true);
                $this->place($layout, $group, false);

                $stepId = $this->steps[$step[0]]['id'];
                $groupId = $this->groups[$group[0]]['id'];

                $members = $report->criteria->where('fund_criteria_group_id', $groupId);

                if ($groupId && $members->where('fund_criteria_step_id', '!=', $stepId)->isNotEmpty()) {
                    $this->conflicts[] = "Group #$groupId belongs to another step.";
                }

                $positions[$key] = [$this->steps[$step[0]]['order'], $this->groups[$group[0]]['order'], $order];

                $this->questions[$key] = [
                    'step' => $step[0],
                    'group' => $group[0],
                    'attributes' => $this->attributes($key, $question, $order),
                ];
            }

            if (($criterion || $stepId) && $criterion?->order !== $order && isset($occupied[$stepId][$order])) {
                $other = $occupied[$stepId][$order];
                $location = $stepId ? "in step #$stepId" : 'among questions without a step';
                $this->conflicts[] = "Position $order for $key is occupied by $other $location.";
            }

            $missing = $criterion ? ($report->missingRules[$key] ?? []) : $question['rules'];

            foreach ($question['rules'] as [$source]) {
                if (!$missing && !isset($this->questions[$source])) {
                    continue;
                }

                if (isset($positions[$source]) && $positions[$source] >= $positions[$key]) {
                    $this->conflicts[] = "Place $source before $key manually.";
                }
            }

            foreach ($missing as $rule) {
                $this->rules[] = ['key' => $key, 'id' => $criterion?->id, 'rule' => $rule];
            }
        }

        foreach ($report->additional as $key => $criterion) {
            foreach ($criterion->fund_criterion_rules as $rule) {
                $source = $rule->record_type_key;

                if (!isset($positions[$source])) {
                    $this->conflicts[] = "Missing source $source for $key.";
                } elseif (
                    (isset($this->questions[$source]) || isset($this->orderChanges[$source])) &&
                    $positions[$source] >= $positions[$key]
                ) {
                    $this->conflicts[] = "Place $source before $key manually.";
                }
            }
        }
    }

    /**
     * Reuse the location of related questions. Leave ambiguous or occupied positions to staff.
     *
     * @param array<string, array{array{int, string}, array{int, string}, int, string}> $layout
     * @param array{int, string} $target
     * @param bool $step
     * @return void
     */
    private function place(array $layout, array $target, bool $step): void
    {
        [$order, $title] = $target;
        $locations = $step ? $this->steps : $this->groups;

        if (isset($locations[$order])) {
            return;
        }

        $fund = $this->report->fund;
        $items = $step ? $fund->criteria_steps : $fund->criteria_groups;
        $column = $step ? 'fund_criteria_step_id' : 'fund_criteria_group_id';
        $index = $step ? 0 : 1;

        $keys = array_keys(array_filter($layout, static fn ($item) => $item[$index][0] === $order));
        $ids = $fund->criteria->whereIn('record_type_key', $keys)->pluck($column)->unique();
        $matches = $items->filter(static fn ($item) => $item->order === $order || $item->title === $title);
        $item = $ids->isNotEmpty() ? $items->find($ids->first()) : $matches->first();

        $occupied = $item && $fund->criteria->contains($column, $item->id);

        $ambiguous = $ids->isNotEmpty()
            ? $ids->count() > 1 || !$item
            : $item && ($occupied || $matches->count() > 1 || $item->order !== $order || $item->title !== $title);

        if ($ambiguous || ($item->required ?? false)) {
            $this->conflicts[] = "Choose a unique, non-required location for $title manually.";
        }

        $location = ['id' => $item?->id, 'title' => $item?->title ?? $title, 'order' => $item?->order ?? $order];

        if ($step) {
            $this->steps[$order] = $location;
        } else {
            $this->groups[$order] = $location;
        }
    }

    /**
     * @param string $key
     * @param array $question
     * @param int $order
     * @return array<string, mixed>
     */
    private function attributes(string $key, array $question, int $order): array
    {
        ['field' => $field, 'slot' => $slot, 'type' => $type] = $question;
        $checkbox = $type === RecordType::TYPE_BOOL;
        $child = str_starts_with($slot, 'child_');
        $individual = $this->action === self::INDIVIDUAL;
        $minAge = $individual ? $this->minAge : ($child ? '0' : '18');
        $maxAge = $individual ? $this->maxAge : ($child ? '17' : null);
        $years = $field === 'birth_date' && ($minAge !== null || $maxAge !== null);

        $label = match ($field) {
            Form::HAS_PARTNER => 'Ik heb een partner.',
            Form::HAS_DIFFERENT_MAILING_ADDRESS => 'Ik wil de passen op een ander adres ontvangen.',
            Form::HAS_DIFFERENT_ADDRESS => $child
                ? 'Dit kind woont op een ander adres.'
                : 'Mijn partner woont op een ander adres.',
            default => null,
        };

        $recordType = $this->report->types->get($key);
        $title = $recordType->translate('nl')?->getAttribute('name') ?: $recordType->name;

        if (blank($title)) {
            $this->conflicts[] = "Missing question title for $key.";
        }

        return [
            'record_type_key' => $key,
            'title' => $title,
            'label' => $label,
            'order' => $order,
            'operator' => $years ? '>=' : '*',
            'compare_as_completed_years' => $years,
            'value' => $years ? ($minAge ?? '0') : ($checkbox ? RecordType::TYPE_BOOL_OPTION_YES : ''),
            'max' => $years ? $maxAge : null,
            'optional' => $checkbox || $key === Form::CHILDREN_COUNT || ($individual && $field === 'initials') ||
                in_array($field, Form::OPTIONAL_FIELDS, true),
            'show_attachment' => false,
        ];
    }

    /**
     * Group only unassigned fields. Leave inherited groups and custom assignments in place.
     *
     * @return void
     */
    private function planValidatorGroups(): void
    {
        $report = $this->report;
        $existing = $report->validatorGroups->where('fund_id', $report->fund->id);
        $order = (int) $existing->max('order');
        $sections = [];

        foreach ($this->layout() as $key => [, , , $validator]) {
            if ($report->criteria->has($key)) {
                $sections[$validator][] = $key;
            }
        }

        foreach ($sections as $title => $keys) {
            $missing = array_diff($keys, array_keys($report->assignments));

            if (!$missing) {
                continue;
            }

            $matches = $existing->where('title', $title);
            $group = $matches->first();
            $assigned = $group?->record_group_record_types->pluck('record_type_key')->all() ?? [];

            if ($matches->count() > 1 || ($group && (!$assigned || array_diff($assigned, $keys)))) {
                $this->conflicts[] = "Ambiguous validator group $title.";

                continue;
            }

            $this->validators[$title] = [
                'id' => $group?->id,
                'order' => $group?->order ?? ++$order,
                'keys' => array_values($missing),
            ];
        }
    }

    /**
     * @return list<array>
     */
    private function changes(): array
    {
        return [
            $this->steps, $this->groups, $this->questions, $this->orderChanges,
            $this->rules, $this->validators, $this->counts,
        ];
    }

    /**
     * Follow the sponsor lock order used when editing a household form.
     *
     * @return Fund
     */
    private function lockFund(): Fund
    {
        $original = $this->report->fund;
        $sponsor = $original->organization()->lockForUpdate()->firstOrFail();
        $fund = $sponsor->funds()->lockForUpdate()->findOrFail($original->id);

        $fund->setRelation('organization', $sponsor);
        $fund->setRelation('fund_config', $fund->fund_config()->lockForUpdate()->firstOrFail());

        foreach (['criteria_steps', 'criteria_groups', 'criteria'] as $relation) {
            $fund->$relation()->orderBy('id')->lockForUpdate()->pluck('id');
        }

        FundCriterionRule::whereIn('fund_criterion_id', $fund->criteria()->select('id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($this->action === self::VALIDATORS) {
            $ids = RecordGroup::where('fund_id', $fund->id)->orderBy('id')->lockForUpdate()->pluck('id');

            RecordGroupRecordType::whereIn('record_group_id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }

        return $fund;
    }

    /**
     * Update existing questions in place. A full criteria sync deletes omitted questions.
     *
     * @return void
     */
    private function saveQuestions(): void
    {
        $fund = $this->report->fund;
        $steps = [];
        $groups = [];
        $questions = [];

        foreach ($this->orderChanges as $key => $order) {
            $this->report->criteria->get($key)->update(['order' => $order]);
        }

        foreach ($this->steps as $index => ['id' => $id, 'title' => $title, 'order' => $order]) {
            $steps[$index] = $id ?? $fund->criteria_steps()->forceCreate(compact('title', 'order'))->id;
        }

        foreach ($this->groups as $index => ['id' => $id, 'title' => $title, 'order' => $order]) {
            $groups[$index] = $id ?? $fund->criteria_groups()->forceCreate([
                'title' => $title,
                'order' => $order,
                'required' => false,
            ])->id;
        }

        foreach ($this->questions as $key => $item) {
            $attributes = $item['attributes'];

            if (isset($item['step'])) {
                $attributes['fund_criteria_step_id'] = $steps[$item['step']];
                $attributes['fund_criteria_group_id'] = $groups[$item['group']];
            }

            $questions[$key] = $fund->criteria()->create($attributes);
        }

        foreach ($this->rules as ['key' => $key, 'rule' => [$source, $operator, $value]]) {
            $criterion = $questions[$key] ?? $this->report->criteria->get($key);

            $criterion->fund_criterion_rules()->forceCreate([
                'record_type_key' => $source,
                'operator' => $operator,
                'value' => $value,
            ]);
        }
    }

    /**
     * @return void
     */
    private function saveValidatorGroups(): void
    {
        $fund = $this->report->fund;

        foreach ($this->validators as $title => $item) {
            $group = $this->report->validatorGroups->firstWhere('id', $item['id']) ?? RecordGroup::create([
                'organization_id' => $fund->organization_id,
                'fund_id' => $fund->id,
                'title' => $title,
                'order' => $item['order'],
            ]);

            foreach ($item['keys'] as $key) {
                $group->record_group_record_types()->create(['record_type_key' => $key]);
            }
        }
    }
}
