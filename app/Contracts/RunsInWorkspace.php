<?php

namespace App\Contracts;

/** A queued job for one workspace. Its database access is limited to that workspace. */
interface RunsInWorkspace
{
    public function workspaceId(): int;
}
