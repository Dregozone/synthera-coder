<?php

use App\Services\SecuritySearcher;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Each test reviews its own temporary project and writes reports to its own
 * folder, and opencode is faked: nothing here reaches a model.
 */
beforeEach(function (): void {
    $project = sys_get_temp_dir().DIRECTORY_SEPARATOR.'synthera-security-'.uniqid();
    temporaryProjects($project);

    $files = [
        'app/Services/Uploads.php' => "<?php\n\nnamespace App\\Services;\n\nuse App\\Models\\Upload;\nuse Illuminate\\Support\\Str;\n\nclass Uploads {}\n",
        'app/Services/Mailer.php' => "<?php\n\nclass Mailer {}\n",
        'app/Services/notes.txt' => 'not code',
        'app/Models/Upload.php' => "<?php\n\nclass Upload { protected \$guarded = []; }\n",
        'app/Http/Shell.php' => "<?php\n\nshell_exec(\$a);\nexec(\$b);\n",
        'routes/web.php' => "<?php\n",
        '.env' => 'APP_KEY=secret',
        'auth.json' => '{}',
    ];

    foreach ($files as $relative => $contents) {
        File::ensureDirectoryExists(dirname($project.'/'.$relative));
        File::put($project.'/'.$relative, $contents);
    }

    config([
        'synthera-coder.security_searcher.project_path' => $project,
        'synthera-coder.security_searcher.reports_path' => $project.'/reports',
        'synthera-coder.security_searcher.binary' => 'opencode',
    ]);
});

afterEach(function (): void {
    foreach (temporaryProjects() as $dir) {
        File::deleteDirectory($dir);
    }
});

it('picks the used classes, the flagged files and the neighbours after the starting file', function (): void {
    Process::fake();

    $this->artisan('synthera:security-search', ['start' => 'app/Services/Uploads.php', '--dry-run' => true])
        ->expectsOutputToContain('Starting file: app/Services/Uploads.php')
        ->expectsOutputToContain('4 files')
        ->assertSuccessful();

    expect((new SecuritySearcher)->batch('app/Services/Uploads.php'))->toBe([
        'app/Services/Uploads.php',
        'app/Models/Upload.php',
        'app/Http/Shell.php',
        'app/Services/Mailer.php',
    ]);

    Process::assertNothingRan();
});

it('reviews only the hand-picked files, up to the limit', function (): void {
    $searcher = new SecuritySearcher;

    expect($searcher->batch('routes/web.php', ['app/Http/Shell.php', 'routes/web.php', 'app/Services/Mailer.php'], 2))
        ->toBe(['routes/web.php', 'app/Http/Shell.php']);
});

it('runs the opencode agent over the batch and saves its findings as a report', function (): void {
    Process::fake(['*' => Process::result("# Security search: app/Http/Shell.php\n\n## Findings\n\n### 1. Command injection")]);

    $this->artisan('synthera:security-search', [
        'start' => 'app/Http/Shell.php',
        '--file' => ['routes/web.php'],
        '--model' => 'openrouter/z-ai/glm-5.3-flash',
    ])->expectsOutputToContain('Report saved to')->assertSuccessful();

    Process::assertRan(function (PendingProcess $process): bool {
        $command = $process->command;

        return $process->path === config('synthera-coder.security_searcher.project_path')
            && array_slice($command, 0, 2) === ['opencode', 'run']
            && str_contains($command[2], "Starting file: app/Http/Shell.php\n\nBatch:\n- routes/web.php")
            && array_slice($command, 3) === [
                '--agent', 'security-searcher',
                '--model', 'openrouter/z-ai/glm-5.3-flash',
                '--file', 'app/Http/Shell.php',
                '--file', 'routes/web.php',
            ];
    });

    $reports = File::files(config('synthera-coder.security_searcher.reports_path'));

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->getFilename())->toEndWith('-app-http-shell-php.md')
        ->and(File::get($reports[0]->getPathname()))
        ->toContain('Model: openrouter/z-ai/glm-5.3-flash')
        ->toContain("- app/Http/Shell.php\n- routes/web.php")
        ->toContain('### 1. Command injection');
});

it('leaves the model to opencode.json when none is given', function (): void {
    $command = (new SecuritySearcher)->command(['routes/web.php']);

    expect($command)->not->toContain('--model');
});

it('saves no report when opencode fails', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'No API key for openrouter', exitCode: 1)]);

    $this->artisan('synthera:security-search', ['start' => 'routes/web.php'])
        ->expectsOutputToContain('No API key for openrouter')
        ->assertFailed();

    expect(File::isDirectory(config('synthera-coder.security_searcher.reports_path')))->toBeFalse();
});

it('refuses a starting file that is missing, outside the project or a secret', function (string $start): void {
    Process::fake();

    $this->artisan('synthera:security-search', ['start' => $start])->assertFailed();

    Process::assertNothingRan();
})->with(['missing.php', '../outside.php', '.env', 'auth.json']);

it('refuses a secret among the hand-picked files', function (): void {
    Process::fake();

    $this->artisan('synthera:security-search', ['start' => 'routes/web.php', '--file' => ['.env']])
        ->expectsOutputToContain('.env holds secrets')
        ->assertFailed();

    Process::assertNothingRan();
});
