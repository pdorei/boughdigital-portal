<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Upwork\FinishUpworkRun;
use App\Mcp\Tools\Upwork\GetProposalForSubmission;
use App\Mcp\Tools\Upwork\GetUpworkDiscoveryPlan;
use App\Mcp\Tools\Upwork\ReportProposalSubmission;
use App\Mcp\Tools\Upwork\SaveUpworkJobs;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * /mcp/upwork: the Claude discovery and apply tasks report back here. Exactly
 * these five tools; future platform tools get their own endpoint and token.
 */
#[Name('Bough Upwork')]
#[Version('1.0.0')]
#[Instructions('Bough Digital Upwork intake. Discovery: get_upwork_discovery_plan, save_upwork_jobs, finish_upwork_run. Apply: get_proposal_for_submission, then report_proposal_submission. On any error from these tools, stop and do nothing more on Upwork.')]
class UpworkServer extends Server
{
    protected array $tools = [
        GetUpworkDiscoveryPlan::class,
        SaveUpworkJobs::class,
        FinishUpworkRun::class,
        GetProposalForSubmission::class,
        ReportProposalSubmission::class,
    ];
}
