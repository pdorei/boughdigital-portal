<?php

namespace Tests\Feature\Upwork;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UpworkNavigationTest extends TestCase
{
    public function test_admin_shell_renders_without_querying_upwork_tables(): void
    {
        $admin = new User(['role' => UserRole::SuperAdmin, 'is_active' => true]);
        $admin->setRelation('workspace', null);

        DB::connection()->beforeExecuting(function (string $query): void {
            $this->fail("Rendering the admin shell issued a database query: {$query}");
        });

        $this->withoutVite()->actingAs($admin);

        foreach (['/admin/profile', '/admin/upwork/overview', '/admin/upwork/review', '/admin/upwork/proposals'] as $path) {
            $response = $this->get($path)->assertOk();
            $payload = $response->viewData('boughPayload');

            $this->assertTrue($payload['abilities']['upwork.manage']);
            $this->assertArrayNotHasKey('navBadges', $payload);
        }
    }
}
