<?php

namespace App\Modules\DecisionTree\Commands;

use App\Models\Implementation;
use App\Modules\DecisionTree\Models\DecisionTree;
use Illuminate\Console\Command;

class ValidateDecisionTrees extends Command
{
    protected $signature = 'decision-tree:validate {implementation_id}';

    protected $description = 'Check decision trees for missing nodes, malformed nodes and unreachable nodes';

    /**
     * @return int
     */
    public function handle(): int
    {
        $id = (string) $this->argument('implementation_id');

        if (!ctype_digit($id)) {
            $this->error('Provide a numeric implementation ID.');

            return self::FAILURE;
        }

        $result = DecisionTree::validate(Implementation::findOrFail($id));

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        foreach ($result['errors'] as $error) {
            $this->error($error);
        }

        if ($result['errors']) {
            $this->newLine();
            $this->error(count($result['errors']) . ' error(s) found.');

            return self::FAILURE;
        }

        $this->info('Decision trees are valid.');

        return self::SUCCESS;
    }
}
