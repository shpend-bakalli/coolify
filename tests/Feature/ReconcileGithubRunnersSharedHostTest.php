<?php

use App\Enums\GithubRunnerStatus;
use App\Jobs\ReconcileGithubRunnersJob;
use App\Models\GithubApp;
use App\Models\GithubRunnerConfig;
use App\Models\GithubRunnerExecution;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);
    Server::flushIdentityMap();
    Queue::fake();

    $team = Team::factory()->create();
    $rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($rsaKey, $pemKey);
    $privateKey = PrivateKey::create(['name' => 'Runner key', 'private_key' => $pemKey, 'team_id' => $team->id]);
    $this->githubApp = GithubApp::create([
        'name' => 'reconcile-shared-host-app',
        'organization' => 'acme',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'custom_user' => 'git',
        'custom_port' => 22,
        'app_id' => 3333,
        'installation_id' => 3334,
        'webhook_secret' => 'secret',
        'private_key_id' => $privateKey->id,
        'team_id' => $team->id,
        'is_system_wide' => false,
        'runner_group_id' => 7,
    ]);

    $this->servers = collect([1, 2])->map(function () use ($team) {
        $server = Server::factory()->create(['team_id' => $team->id, 'ip' => '10.0.0.10']);
        $server->settings()->update(['is_reachable' => true, 'is_usable' => true, 'server_role' => 'build', 'is_build_server' => true, 'force_disabled' => false]);
        GithubRunnerConfig::create([
            'server_id' => $server->id,
            'github_app_id' => $this->githubApp->id,
            'labels' => ['coolify'],
            'max_runners' => 2,
            'docker_mode' => 'dind',
            'is_enabled' => true,
        ]);

        return $server->fresh();
    });
});

afterEach(function () {
    Server::flushIdentityMap();
});

function sharedHostTestExecution(GithubApp $githubApp, Server $server, int $jobId, GithubRunnerStatus $status): GithubRunnerExecution
{
    return GithubRunnerExecution::create([
        'github_app_id' => $githubApp->id,
        'github_runner_config_id' => $server->githubRunnerConfig->id,
        'server_id' => $server->id,
        'trigger_workflow_job_id' => $jobId,
        'labels' => ['self-hosted', 'coolify'],
        'status' => $status,
        'started_at' => now(),
    ]);
}

function sharedHostTestRemoved(GithubRunnerExecution $execution): Closure
{
    return fn (PendingProcess $process) => str_contains((string) $process->input, 'docker rm -f -v '.$execution->containerName());
}

it('keeps the runners of another server on the same host', function () {
    [$first, $second] = $this->servers->all();
    $firstRunner = sharedHostTestExecution($this->githubApp, $first, 5001, GithubRunnerStatus::Running);
    $secondRunner = sharedHostTestExecution($this->githubApp, $second, 5002, GithubRunnerStatus::Running);
    $finished = sharedHostTestExecution($this->githubApp, $second, 5003, GithubRunnerStatus::Completed);

    $output = collect([$firstRunner, $secondRunner, $finished])
        ->map(fn (GithubRunnerExecution $execution) => "{$execution->uuid} {$execution->containerName()} running")
        ->implode("\n");
    Process::fake(['*' => Process::result(output: $output)]);

    (new ReconcileGithubRunnersJob)->handle();

    Process::assertDidntRun(sharedHostTestRemoved($firstRunner));
    Process::assertDidntRun(sharedHostTestRemoved($secondRunner));
    Process::assertRan(sharedHostTestRemoved($finished));
    expect($firstRunner->fresh()->status)->toBe(GithubRunnerStatus::Running)
        ->and($secondRunner->fresh()->status)->toBe(GithubRunnerStatus::Running);
});
