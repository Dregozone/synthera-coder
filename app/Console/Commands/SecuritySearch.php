<?php

namespace App\Console\Commands;

use App\Services\SecuritySearcher;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use InvalidArgumentException;

/**
 * Runs the security searcher (an opencode agent) over a starting file and a
 * batch of other files, and saves its findings as a report to review.
 */
class SecuritySearch extends Command
{
    protected $signature = 'synthera:security-search
        {start : The file to start from, relative to the project}
        {--file=* : Files to review after it (picks them when none are given)}
        {--limit= : The most files in the batch, the starting file included}
        {--model= : provider/model for this run, over opencode.json\'s}
        {--dry-run : List the files and their size in tokens, without running the model}';

    protected $description = 'Review a starting file and a batch of others for security issues with the opencode security-searcher agent';

    public function handle(): int
    {
        $searcher = new SecuritySearcher;
        $limit = $this->option('limit');
        $model = $this->option('model') ?: null;

        try {
            $files = $searcher->batch((string) $this->argument('start'), $this->option('file'), $limit === null ? null : (int) $limit);
            $tokens = $searcher->estimatedTokens($files);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('<info>Starting file:</info> '.$files[0]);

        foreach (array_slice($files, 1) as $file) {
            $this->line('  '.$file);
        }

        $this->line(sprintf('%d files, about %s tokens before the agent reads further.', count($files), Number::format($tokens)));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $result = $searcher->run($files, $model, function (string $type, string $output): void {
            $this->output->write($output);
        });

        if ($result->failed() || blank($result->output())) {
            $this->error('opencode did not finish the review: '.trim($result->errorOutput() ?: 'it returned nothing.'));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Report saved to '.$searcher->saveReport($files, $result->output(), $model));

        return self::SUCCESS;
    }
}
