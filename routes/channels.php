<?php

use App\Models\User;
use App\Services\Realtime\RealtimeSignals;
use Illuminate\Support\Facades\Broadcast;

/*
| Who may listen. Checked when a page subscribes; the messages carry no data,
| and what a page then loads is authorized again. See
| docs/realtime-infrastructure.md.
*/
Broadcast::channel('user.{id}', fn (User $user, string $id) => $user->is_active && (string) $user->id === $id);
Broadcast::channel('platform.upwork', fn (User $user) => $user->can('manage-upwork'));
Broadcast::channel('workspace.{workspace}.client.{client}', fn (User $user, string $workspace, string $client) => ctype_digit($workspace.$client) && RealtimeSignals::mayHearClient($user, (int) $workspace, (int) $client));
Broadcast::channel('workspace.{workspace}.{topic}', fn (User $user, string $workspace, string $topic) => ctype_digit($workspace) && RealtimeSignals::mayHear($user, (int) $workspace, $topic));
