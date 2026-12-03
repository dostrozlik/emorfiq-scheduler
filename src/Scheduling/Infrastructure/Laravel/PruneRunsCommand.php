<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Application\RunHistoryRetention;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class PruneRunsCommand extends Command
{
    protected $signature = 'scheduler:prune-runs'
        . ' {--days= : Keep the runs of this many days, 1 to 36500 (default scheduler.retention.days)}'
        . ' {--batch= : Id range per DELETE, so at most that many rows, 100 to 50000 (default scheduler.retention.batch_size)}';

    protected $description = 'Delete runs older than the retention period from the run history';

    public function handle(): int
    {
        try {
            // Built here, so an invalid scheduler.retention.* setting is reported like an invalid option.
            $retention = $this->laravel->make(RunHistoryRetention::class);
            $deleted = $retention->prune($this->integerOption('days'), $this->integerOption('batch'));
        } catch (\InvalidArgumentException $e) {
            $this->output->getErrorStyle()->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::INVALID;
        }

        $this->line(sprintf('Deleted %d runs.', $deleted));

        return self::SUCCESS;
    }

    private function integerOption(string $name): ?int
    {
        $value = $this->option($name);

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d{1,9}$/D', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('--%s must be a whole number, got "%s".', $name, is_string($value) ? $value : get_debug_type($value)));
        }

        return (int) $value;
    }
}
