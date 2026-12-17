<?php

namespace App\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The security searcher: picks the files for one review (a starting file and a
 * batch of others), runs the read-only `security-searcher` opencode agent over
 * them and saves what it finds as a Markdown report. The prompt lives in
 * .opencode/agents/security-searcher.md, its model in opencode.json.
 *
 * Secrets (.env, auth.json, keys) are never put in a batch: the files go to
 * whichever provider opencode is set up with.
 */
class SecuritySearcher
{
    /**
     * File names that are never sent to the model (matched against the base name).
     */
    private const array SECRET_FILES = ['.env', '.env.*', 'auth.json', '*.pem', '*.key'];

    /**
     * Secret-looking file names that are fine to send.
     */
    private const array SAFE_FILES = ['.env.example'];

    /**
     * Roughly how many characters make one token, for the estimate before a run.
     */
    private const int CHARACTERS_PER_TOKEN = 4;

    private readonly CodingTools $tools;

    public function __construct(?string $projectRoot = null)
    {
        $this->tools = new CodingTools($projectRoot ?? (string) config('synthera-coder.security_searcher.project_path'));
    }

    /**
     * The files to review, the starting file first. With hand-picked files,
     * those follow it; otherwise the batch is picked: the app classes the
     * starting file uses, then the files the pattern-based security review
     * flags most, then the starting file's neighbours.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public function batch(string $startingFile, array $files = [], ?int $limit = null): array
    {
        $limit = max(1, $limit ?? (int) config('synthera-coder.security_searcher.batch_limit', 12));
        $start = $this->reviewablePath($startingFile);

        if ($files !== []) {
            $batch = array_map($this->reviewablePath(...), $files);
        } else {
            $batch = array_filter(
                [...$this->referencedClasses($start), ...$this->flaggedFiles(), ...$this->neighbours($start)],
                fn (string $path): bool => ! $this->isSecret($path),
            );
        }

        return array_slice(array_values(array_unique([$start, ...$batch])), 0, $limit);
    }

    /**
     * A rough count of the tokens the batch's files come to, before the
     * prompt and the agent's own reading.
     *
     * @param  list<string>  $files
     */
    public function estimatedTokens(array $files): int
    {
        $characters = array_sum(array_map(fn (string $path): int => $this->tools->readFile($path)['size'], $files));

        return (int) ceil($characters / self::CHARACTERS_PER_TOKEN);
    }

    /**
     * The opencode command line for a batch: the message first, as every
     * `--file` after it takes the words that follow.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public function command(array $files, ?string $model = null): array
    {
        $command = [
            (string) config('synthera-coder.security_searcher.binary', 'opencode'),
            'run',
            $this->message($files),
            '--agent',
            (string) config('synthera-coder.security_searcher.agent', 'security-searcher'),
        ];

        if (filled($model)) {
            $command = [...$command, '--model', $model];
        }

        foreach ($files as $path) {
            $command = [...$command, '--file', $path];
        }

        return $command;
    }

    /**
     * Run the agent over a batch, in the project folder.
     *
     * @param  list<string>  $files
     * @param  (callable(string, string): void)|null  $output
     */
    public function run(array $files, ?string $model = null, ?callable $output = null): ProcessResult
    {
        return Process::path($this->tools->root())
            ->timeout((int) config('synthera-coder.security_searcher.timeout', 1800))
            ->run($this->command($files, $model), $output);
    }

    /**
     * Save a run's findings as a Markdown report, headed by when it ran, the
     * model and the files, and return its path.
     *
     * @param  list<string>  $files
     */
    public function saveReport(array $files, string $findings, ?string $model = null): string
    {
        $directory = (string) config('synthera-coder.security_searcher.reports_path');
        $path = $directory.'/'.now()->format('Y-m-d-His').'-'.Str::slug(str_replace(['/', '.'], '-', $files[0])).'.md';

        $header = implode("\n", [
            '<!--',
            'Security search: '.now()->toIso8601String(),
            'Model: '.($model ?: 'from opencode.json (agent.security-searcher.model)'),
            'Files:',
            ...array_map(fn (string $file): string => '- '.$file, $files),
            '-->',
        ]);

        File::ensureDirectoryExists($directory);
        File::put($path, $header."\n\n".trim($findings)."\n");

        return $path;
    }

    /**
     * @param  list<string>  $files
     */
    private function message(array $files): string
    {
        $batch = array_slice($files, 1);

        return implode("\n", [
            "Starting file: {$files[0]}",
            '',
            $batch === [] ? 'Batch: none, review the starting file only.' : 'Batch:',
            ...array_map(fn (string $path): string => "- {$path}", $batch),
            '',
            'The files are attached. Review the starting file first, then the batch, and write the report as your instructions say.',
        ]);
    }

    /**
     * A file the review may read: inside the project, present, and not a secret.
     */
    private function reviewablePath(string $path): string
    {
        $relativePath = $this->tools->readFile($path)['path'];

        if ($this->isSecret($relativePath)) {
            throw new InvalidArgumentException("{$relativePath} holds secrets and is never sent to the model.");
        }

        return $relativePath;
    }

    private function isSecret(string $path): bool
    {
        $name = basename($path);

        if (in_array($name, self::SAFE_FILES, true)) {
            return false;
        }

        return array_any(self::SECRET_FILES, fn (string $pattern): bool => fnmatch($pattern, $name));
    }

    /**
     * The files of the `App\…` classes a file imports.
     *
     * @return list<string>
     */
    private function referencedClasses(string $path): array
    {
        preg_match_all('/^use\s+App\\\\([\w\\\\]+)\s*;/m', $this->tools->readFile($path)['contents'], $matches);

        return array_values(array_filter(
            array_map(fn (string $class): string => 'app/'.str_replace('\\', '/', $class).'.php', $matches[1]),
            fn (string $file): bool => is_file($this->tools->root().'/'.$file),
        ));
    }

    /**
     * Files the pattern-based security review flags, the most flagged first.
     *
     * @return list<string>
     */
    private function flaggedFiles(): array
    {
        $counts = array_count_values(array_column($this->tools->securityReview(), 'path'));
        arsort($counts);

        return array_map(strval(...), array_keys($counts));
    }

    /**
     * The other PHP files in the starting file's folder.
     *
     * @return list<string>
     */
    private function neighbours(string $path): array
    {
        $folder = dirname($path);
        $directory = $this->tools->root().($folder === '.' ? '' : '/'.$folder);

        $files = array_map(
            fn (\SplFileInfo $file): string => ($folder === '.' ? '' : $folder.'/').$file->getFilename(),
            File::files($directory),
        );

        $files = array_filter($files, fn (string $file): bool => str_ends_with($file, '.php'));
        sort($files);

        return $files;
    }
}
