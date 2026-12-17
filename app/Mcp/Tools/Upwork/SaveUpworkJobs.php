<?php

namespace App\Mcp\Tools\Upwork;

use App\Models\UpworkRun;
use App\Services\Upwork\UpworkIntakeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('save_upwork_jobs')]
#[Description('Save up to 100 Upwork jobs found in this run, with their details and raw data. Required per job: upwork_job_id, title, url, posted_at (ISO 8601). Send the keyword you searched. Jobs are de-duplicated; status or score fields are ignored. Returns counts (received, new, duplicates, rejected) and the reasons for each rejected job.')]
class SaveUpworkJobs extends Tool
{
    use RunsUpworkTool;

    public function schema(JsonSchema $schema): array
    {
        $job = $schema->object([
            'upwork_job_id' => $schema->string()->description('Upwork job id or ciphertext, e.g. ~01abc...')->required(),
            'title' => $schema->string()->required(),
            'url' => $schema->string()->description('https://www.upwork.com/jobs/...')->required(),
            'posted_at' => $schema->string()->description('When the job was posted, ISO 8601.')->required(),
            'keyword' => $schema->string()->description('The plan keyword whose search found this job.'),
            'track' => $schema->string()->enum(['content', 'wordpress']),
            'description' => $schema->string(),
            'job_type' => $schema->string()->enum(['hourly', 'fixed']),
            'hourly_min' => $schema->number(),
            'hourly_max' => $schema->number(),
            'fixed_budget' => $schema->number(),
            'experience_level' => $schema->string()->description('entry_level, intermediate or expert'),
            'duration' => $schema->string(),
            'skills' => $schema->array()->items($schema->string()),
            'proposals_count' => $schema->integer(),
            'connects_required' => $schema->integer(),
            'client_country' => $schema->string(),
            'client_payment_verified' => $schema->boolean()->description('Leave out when unknown.'),
            'client_total_spent' => $schema->number(),
            'client_hire_rate' => $schema->number()->description('Percent, 0 to 100.'),
            'client_rating' => $schema->number()->description('0 to 5.'),
            'client_reviews_count' => $schema->integer(),
            'screening_questions' => $schema->array()->items($schema->string())->description('Send [] when the job has none; leave out when details were not fetched.'),
            'raw' => $schema->object()->description('The job data as Upwork returned it.'),
        ]);

        return [
            'run_id' => $schema->integer()->required(),
            'jobs' => $schema->array()->items($job)->max((int) config('upwork.discovery.max_jobs_per_call', 100))->required(),
        ];
    }

    public function handle(Request $request, UpworkIntakeService $intake)
    {
        return $this->runTool('save_upwork_jobs', function () use ($request, $intake): array {
            $max = (int) config('upwork.discovery.max_jobs_per_call', 100);
            $data = Validator::make($request->all(), [
                'run_id' => ['required', 'integer', 'min:1'],
                'jobs' => ['present', 'array', 'list', "max:{$max}"],
            ], ['jobs.max' => "Send at most {$max} jobs per call."])->validate();

            $run = $intake->openRun((int) $data['run_id']);

            return [$run, $intake->saveJobs($run, $request->get('jobs', []))];
        }, fn () => UpworkRun::query()->find((int) $request->get('run_id')));
    }
}
