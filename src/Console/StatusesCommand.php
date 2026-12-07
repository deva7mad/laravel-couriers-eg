<?php

namespace Deva7mad\LaravelCouriersEg\Console;

use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Illuminate\Console\Command;

/** Lists the carrier status codes nobody mapped yet, with a suggestion and the override lines to paste. */
class StatusesCommand extends Command
{
    protected $signature = 'couriers:statuses {carrier? : only this carrier} {--forget : clear what was learned}';

    protected $description = 'Carrier status codes that mapped to "unknown", with suggested mappings';

    public function handle(StatusLearner $learner): int
    {
        $carrier = $this->argument('carrier');
        if ($this->option('forget')) {
            $learner->forget($carrier);
            $this->components->info('Forgotten.');

            return self::SUCCESS;
        }

        $rows = $learner->unknown($carrier);
        if ($rows === []) {
            $this->components->info('No unknown carrier statuses seen.');

            return self::SUCCESS;
        }

        $this->table(['Carrier', 'Code', 'Seen', 'Last seen', 'Carrier says', 'Suggestion'], array_map(fn (array $r) => [
            $r['carrier'], $r['code'], $r['count'], $r['last_seen'], $r['note'] ?? '', $r['suggestion'] ?? '?',
        ], $rows));

        $this->newLine();
        $this->line("Check the suggestions, then add to config/couriers-eg.php → 'status_overrides':");
        foreach (collect($rows)->groupBy('carrier') as $name => $codes) {
            $this->line("    '{$name}' => [");
            foreach ($codes as $r) {
                $this->line('        '.var_export($r['code'], true).' => '.var_export($r['suggestion'] ?? 'unknown', true).',');
            }
            $this->line('    ],');
        }

        return self::SUCCESS;
    }
}
