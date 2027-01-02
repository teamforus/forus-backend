<?php

namespace App\Console\Commands\Household;

use App\Console\Commands\BaseCommand;
use App\Models\Fund;
use App\Models\RecordType;
use App\Services\FundRequest\HouseholdFormDefinition as Form;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class HouseholdCliCommand extends BaseCommand
{
    protected $signature = 'household:cli {fund?}';
    protected $description = 'Inspect and configure household applications for a fund.';

    /**
     * Keep the selected fund until the operator changes it or quits.
     *
     * @throws Throwable
     * @return void
     */
    public function handle(): void
    {
        if (!$this->input->isInteractive()) {
            $this->warn('This command requires an interactive terminal.');

            return;
        }

        $id = $this->argument('fund');
        $fund = null;

        while (true) {
            if (!$fund) {
                $id ??= $this->ask('Fund ID or q to quit');

                if (strtolower((string) $id) === 'q') {
                    return;
                }

                $fund = ctype_digit((string) $id) ? Fund::find($id) : null;

                if (!$fund) {
                    $this->error('Fund not found.');
                    $id = null;

                    continue;
                }

                $slots = HouseholdRecordTypes::memberSlots($fund);

                $this->summary($fund, $slots ? count($slots) - 2 : null);
            }

            $this->printList([
                '[1] Inspect configuration',
                '[2] Add missing household record types',
                '[3] Add missing questions and rules',
                '[4] Add validator groups',
                '[5] Enable household applications',
                null,
                '[6] Add individual criteria to a secondary fund',
                null,
                '[r] Refresh   [b] Select another fund   [q] Quit',
            ]);

            $action = strtolower(trim((string) $this->ask('Select action', '1')));

            if ($action === 'q') {
                return;
            }

            if ($action === 'b' || $action === 'r') {
                $id = $action === 'b' ? null : $fund->id;
                $fund = null;
            } elseif ($action === '1') {
                $this->inspect(new HouseholdInspection($fund->refresh()));
            } elseif ($action === '2') {
                $this->reviewRecordTypes($fund);
                $fund = null;
            } elseif (in_array($action, ['3', '4', '5', '6'], true)) {
                $this->reviewPlan(new HouseholdInspection($fund->refresh(), individual: $action === '6'), $action);
                $fund = null;
            } else {
                $this->warn('Unknown action.');
            }
        }
    }

    /**
     * @param Fund $fund
     * @param int|null $capacity
     * @return void
     */
    private function summary(Fund $fund, ?int $capacity): void
    {
        $sponsor = $fund->organization;
        $config = $fund->fund_config;
        $date = $fund->effectiveReferenceDate()->toDateString();

        $settings = [
            'Fund' => "#$fund->id $fund->name",
            'Sponsor' => $sponsor ? "#$sponsor->id $sponsor->name" : 'Missing',
            'Municipality code' => $sponsor?->municipality_code === null
                ? 'Entered by the applicant'
                : "$sponsor->municipality_code (applied automatically to all household members)",
            'Implementation' => $config?->implementation?->key ?? 'Missing',
            'Fund state' => $fund->state,
            'Household mode' => $fund->usesHouseholdForm() ? 'Enabled' : 'Disabled',
            'Reference date' => $config?->reference_date ? $date : "Today ($date)",
            'Child capacity' => $capacity ?? 'Unknown',
        ];

        $this->printHeader('Household applications');

        foreach ($settings as $name => $value) {
            $this->line(str_pad($name, 20) . OutputFormatter::escape((string) $value));
        }
    }

    /**
     * Show the checks that need attention and the questions the sponsor added.
     *
     * @param HouseholdInspection $report
     * @return void
     */
    private function inspect(HouseholdInspection $report): void
    {
        $errors = [...$report->formErrors, ...$report->activationErrors];
        $additional = count($report->additional);
        $questions = $report->criteria->count() - $additional;

        $summary = [
            'Fund settings' => 'OK',
            'Sponsor settings' => 'OK',
            'Record types' => 'OK',
            'Household questions' => "$questions configured",
            'Additional questions' => "$additional configured",
            'Dependencies' => "$report->ruleCount configured",
            'Validator groups' => $report->ungrouped ? "$report->ungrouped ungrouped" : 'OK',
            'Pass allocation' => $report->passes ? 'OK' : 'No triggers',
        ];

        foreach ($summary as $section => $value) {
            $errorCount = count($errors[$section] ?? []);
            $missing = count($report->missing[$section] ?? []);
            $warnings = count($report->warnings[$section] ?? []);

            $issues = array_filter([
                $errorCount ? $this->red($errorCount === 1 ? '1 error' : "$errorCount errors") : null,
                $missing ? $this->red("$missing missing") : null,
                $warnings ? $this->yellow($warnings === 1 ? '1 warning' : "$warnings warnings") : null,
            ]);

            $this->line(str_pad($section, 24) . ($issues ? implode(', ', $issues) : $value));
        }

        $missing = Arr::flatten($report->missing);

        if (count($missing) > 20) {
            $missing = ['Use action 3 to preview missing questions and dependencies.'];
        }

        $this->showIssues('Errors', [...Arr::flatten($errors), ...$missing]);
        $this->showIssues('Warnings', Arr::flatten($report->warnings));

        if ($additional) {
            $this->printHeader('Additional questions');

            foreach ($report->additional as $key => $criterion) {
                $answer = $criterion->optional ? 'optional' : 'required';
                $years = $criterion->compare_as_completed_years ? ' years' : '';

                $this->line(OutputFormatter::escape("$key  $criterion->operator $criterion->value$years, $answer"));
            }
        }

        if ($errors || $report->missing) {
            $this->warn($report->fund->usesHouseholdForm()
                ? 'Resolve the configuration errors before accepting applications.'
                : 'Household applications cannot be enabled yet.');
        } else {
            $this->info('Configuration is valid.');
        }
    }

    /**
     * @param string $title
     * @param string[] $messages
     * @return void
     */
    private function showIssues(string $title, array $messages): void
    {
        if ($messages) {
            $this->printHeader($title);

            foreach (array_unique($messages) as $message) {
                $this->line(OutputFormatter::escape($message));
            }
        }
    }

    /**
     * @param Fund $fund
     * @throws Throwable
     * @return void
     */
    private function reviewRecordTypes(Fund $fund): void
    {
        $capacity = null;

        if (!RecordType::where('key', Form::CHILDREN_COUNT)->exists()) {
            $input = $this->ask('Maximum number of children', '10');
            $capacity = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($capacity === false) {
                $this->error('Enter zero or a positive whole number.');

                return;
            }
        }

        $plan = new HouseholdRecordTypes($fund, $capacity);

        $this->printHeader('Household record types');
        $this->line('Child capacity      ' . ($plan->capacity ?? 'Unknown. Child record types skipped.'));
        $this->line('Compatible          ' . count($plan->compatible));
        $this->line('To create           ' . count($plan->additions));
        $this->line('Incompatible        ' . count($plan->incompatible));
        $this->line('Cannot create       ' . count($plan->unavailable));

        $this->showIssues('Existing types to review manually', $plan->incompatible);
        $this->showIssues('Missing types that need manual setup', $plan->unavailable);

        if (!$plan->additions) {
            $this->info('No record types to add.');

            return;
        }

        $rows = [];

        foreach ($plan->additions as $key => $type) {
            $rows[] = [
                $key, $type['name_nl'], $type['type'], $type['control_type'], $type['validation_key']?->value ?? '-',
                $type['organization_id'] ? 'Sponsor' : 'Global',
            ];
        }

        $this->table(['Key', 'Dutch name', 'Type', 'Control', 'Validation preset', 'Scope'], $rows);
        $this->line('Global types are available to all sponsors. Existing types will stay unchanged.');

        if ($this->applyPlan($plan, 'Create the listed record types?')) {
            $this->inspect(new HouseholdInspection($fund->refresh()));
        }
    }

    /**
     * Confirm one action before acquiring any locks.
     *
     * @param HouseholdInspection $report
     * @param string $action
     * @throws Throwable
     * @return void
     */
    private function reviewPlan(HouseholdInspection $report, string $action): void
    {
        $enable = $action === '5';
        $template = $enable ? HouseholdConfiguration::ENABLE : HouseholdConfiguration::VALIDATORS;
        $minAge = $maxAge = null;

        if ($enable && $report->fund->usesHouseholdForm()) {
            $this->info('Household applications are already enabled.');

            return;
        }

        if ($action === '3') {
            $this->printList(['[1] Required household questions', '[2] Full household form', '[b] Back']);
            $this->line('The full form adds optional name and address fields.');

            $template = match ($this->ask('Select template', 'b')) {
                '1' => HouseholdConfiguration::REQUIRED,
                '2' => HouseholdConfiguration::FULL,
                default => null,
            };

            if (!$template) {
                return;
            }
        } elseif ($action === '6') {
            $template = HouseholdConfiguration::INDIVIDUAL;
            $existing = array_keys(array_intersect_key($report->questions, $report->criteria->all()));
            $this->showIssues('Existing individual criteria (unchanged)', $existing ?: ['None']);

            if (!$report->formErrors && !$report->criteria->has('birth_date')) {
                $minAge = $this->ask('Minimum age (optional)');
                $maxAge = $this->ask('Maximum age (optional)');

                foreach ([$minAge, $maxAge] as $age) {
                    if ($age !== null && (!ctype_digit($age) || filter_var($age, FILTER_VALIDATE_INT) === false)) {
                        $this->error('Enter a non-negative whole number or leave the age blank.');

                        return;
                    }
                }

                if ($minAge !== null && $maxAge !== null && $minAge > $maxAge) {
                    $this->error('The minimum age cannot exceed the maximum age.');

                    return;
                }
            }
        }

        $plan = new HouseholdConfiguration($report, $template, $minAge, $maxAge);
        [$confirmedGroups, $correctCriteria] = $this->reviewCorrections($plan);
        $correcting = $confirmedGroups || $correctCriteria;

        if ($correcting) {
            if (!$this->confirmUsage($report, $action)) {
                return;
            }

            if (!$this->saveChanges(fn () => $plan->applyCorrections($confirmedGroups, $correctCriteria))) {
                return;
            }

            $report = new HouseholdInspection($report->fund->refresh());
            $plan = new HouseholdConfiguration($report, $template);
        }

        if ($plan->conflicts) {
            $this->showIssues('Errors', $plan->conflicts);

            return;
        }

        $added = array_sum(array_column($plan->counts, 1));

        if (!$added && !$plan->orderChanges) {
            $this->info($correcting ? 'No further changes needed.' : 'No changes needed.');

            return;
        }

        if (!$correcting && !$this->confirmUsage($report, $action)) {
            return;
        }

        if ($enable) {
            $this->summary($report->fund, $report->capacity);
            $this->line('Questions        ' . $report->criteria->count());
            $this->printHeader('Pass allocation triggers');

            if (!$report->passes) {
                $this->line('No matching pass types.');
            }

            foreach ($report->passes as $type => $funds) {
                $this->line(OutputFormatter::escape("$type  $funds"));
            }
        } elseif ($action === '3') {
            $counts = [];

            foreach ($plan->counts as $name => [$before, $count]) {
                $counts[] = [$name, $before, $count, $before + $count];
            }

            $this->line('New age checks use completed years. Adults 18 and older, children 0 to 17.');
            $this->table(['Section', 'Existing', 'Add', 'Total'], $counts);

            if ($plan->orderChanges) {
                $this->warn(count($plan->orderChanges) . ' existing questions will return to template order.');
            }

            $details = $plan->orderChanges ? 'Show individual changes?' : 'Show individual additions?';

            if ($added + count($plan->orderChanges) <= 20 || $this->confirm($details)) {
                $this->showChanges($plan);
            }

            $this->warn('Household questions block ordinary applications, even when household mode is off.');
        } elseif ($action === '6') {
            $this->printHeader('Missing criteria');
            $this->showChanges($plan);
        } elseif ($action === '4') {
            $groups = [];

            foreach ($plan->validators as $title => $group) {
                $operation = $group['id'] ? 'Extend' : 'Create';
                $groups[] = [OutputFormatter::escape($title), $operation, count($group['keys'])];
            }

            $this->table(['Group', 'Action', 'Fields to add'], $groups);
        }

        $question = $enable ? 'Enable household applications?' : 'Apply the proposed changes?';
        $this->applyPlan($plan, $question, $correcting);
    }

    /**
     * @param HouseholdConfiguration $plan
     * @return array{list<string>, bool}
     */
    private function reviewCorrections(HouseholdConfiguration $plan): array
    {
        $confirmedGroups = [];
        $correctCriteria = false;

        foreach (['required', 'recommended'] as $group) {
            if (empty($plan->typeCorrections[$group])) {
                continue;
            }

            $rows = [];

            foreach ($plan->typeCorrections[$group] as $key => $changes) {
                $type = $plan->report->types->get($key);

                foreach ($changes as $field => $value) {
                    $rows[] = [
                        $key, $type->organization_id ? 'Sponsor' : 'Global',
                        $field === 'name_nl' ? 'Dutch name' : $field,
                        $type->getRawOriginal($field) ?? 'None', $value,
                    ];
                }
            }

            $this->printHeader(ucfirst($group) . ' record type changes');
            $this->table(['Record type', 'Scope', 'Setting', 'Current value', 'New value'], $rows);
            $this->warn('These changes affect every fund that uses the listed record types.');

            if ($this->confirm("Apply the $group record type changes?")) {
                $confirmedGroups[] = $group;
            }
        }

        if ($plan->criterionCorrections) {
            $rows = [];

            foreach ($plan->criterionCorrections as $key => $optional) {
                $rows[] = [$key, $optional ? 'Required' : 'Optional', $optional ? 'Optional' : 'Required'];
            }

            $this->table(['Question', 'Current value', 'New value'], $rows);
            $correctCriteria = $this->confirm('Apply these question corrections to the selected fund?');
        }

        return [$confirmedGroups, $correctCriteria];
    }

    /**
     * @param HouseholdInspection $report
     * @param string $action
     * @return bool
     */
    private function confirmUsage(HouseholdInspection $report, string $action): bool
    {
        if (!$report->usageWarnings) {
            return true;
        }

        $this->showIssues('Warning', $report->usageWarnings);

        if ($action !== '4') {
            $this->warn('Changing the configuration may affect pending applications.');
        }

        if ($this->confirm('Continue anyway?')) {
            return true;
        }

        $this->info('No changes applied.');

        return false;
    }

    /**
     * @param HouseholdConfiguration|HouseholdRecordTypes $plan
     * @param string $question
     * @param bool $correctionsSaved
     * @throws Throwable
     * @return bool
     */
    private function applyPlan(
        HouseholdConfiguration|HouseholdRecordTypes $plan,
        string $question,
        bool $correctionsSaved = false,
    ): bool {
        if (!$this->confirm($question)) {
            $this->info($correctionsSaved ? 'No additional changes applied.' : 'No changes applied.');

            return false;
        }

        return $this->saveChanges($plan->apply(...));
    }

    /**
     * @param Closure $save
     * @throws Throwable
     * @return bool
     */
    private function saveChanges(Closure $save): bool
    {
        try {
            $save();
            $this->info('Configuration saved.');

            return true;
        } catch (ValidationException $error) {
            $this->error('No changes saved. ' . collect($error->errors())->flatten()->first());
        } catch (QueryException) {
            $this->error('No changes saved. Check the database constraints.');
        } catch (RuntimeException $error) {
            $this->error('No changes saved. ' . $error->getMessage());
        }

        return false;
    }

    /**
     * @param HouseholdConfiguration $plan
     * @return void
     */
    private function showChanges(HouseholdConfiguration $plan): void
    {
        $rows = [];

        foreach (['Step' => $plan->steps, 'Group' => $plan->groups] as $kind => $items) {
            foreach ($items as $index => $item) {
                $operation = $item['id'] ? 'Reuse #' . $item['id'] : 'Create';
                $rows[] = ["$kind $index", $operation, $item['title'] . ' at ' . $item['order']];
            }
        }

        foreach ($plan->orderChanges as $key => $order) {
            $before = $plan->report->criteria->get($key)->order ?? 'unset';
            $rows[] = ['Reorder', $key, "Order $before to $order"];
        }

        foreach ($plan->questions as $key => $item) {
            $data = $item['attributes'];
            $answer = $data['optional'] ? 'optional' : 'required';
            $rule = $data['operator'] . ' ' . $data['value'];

            if ($data['compare_as_completed_years']) {
                $rule = $data['max'] === null ? "{$data['value']}+ years" : "{$data['value']} to {$data['max']} years";
            }

            $rows[] = [
                isset($item['step']) ? "Step {$item['step']}, group {$item['group']}" : 'Individual',
                $key,
                trim("{$data['title']} {$data['label']}") . "\nOrder {$data['order']}, $answer, $rule",
            ];
        }

        foreach ($plan->rules as ['key' => $key, 'id' => $id, 'rule' => $rule]) {
            $rows[] = [$id ? "Rule on #$id" : 'Rule', $key, implode(' ', $rule)];
        }

        $this->table(['Location', 'Item', 'Proposed configuration'], array_map(static function (array $row) {
            return array_map(OutputFormatter::escape(...), $row);
        }, $rows));
    }
}
