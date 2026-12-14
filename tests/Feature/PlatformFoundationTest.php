<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\Settings;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PlatformFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_and_permissions_are_seeded(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $researcher = User::factory()->create()->assignRole(Role::Researcher->value);

        $this->assertTrue($admin->can('ai.budget.manage'));
        $this->assertTrue($researcher->can('discovery.run'));
        $this->assertFalse($researcher->can('campaigns.approve'));
        $this->assertFalse($researcher->can('ai.budget.manage'));
    }

    public function test_deactivated_users_cannot_log_in(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        Volt::test('pages.auth.login')
            ->set('form.email', $user->email)
            ->set('form.password', 'password')
            ->call('login')
            ->assertHasErrors();

        $this->assertGuest();
    }

    public function test_successful_login_records_last_login(): void
    {
        $user = User::factory()->create();

        Volt::test('pages.auth.login')
            ->set('form.email', $user->email)
            ->set('form.password', 'password')
            ->call('login');

        $this->assertAuthenticated();
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_settings_fall_back_to_config_and_can_be_overridden(): void
    {
        $this->assertSame(0.10, Settings::get('ai.claude.daily_budget_usd'));
        $this->assertSame(100, array_sum(Settings::get('scoring.weights')));

        Settings::set('ai.claude.daily_budget_usd', 0.05);

        $this->assertSame(0.05, Settings::get('ai.claude.daily_budget_usd'));
    }

    public function test_activity_logger_records_actor_and_subject(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        app(ActivityLogger::class)->log('user.updated', $user, ['field' => 'name']);

        $log = ActivityLog::firstOrFail();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('user.updated', $log->action);
        $this->assertTrue($log->subject->is($user));
        $this->assertSame(['field' => 'name'], $log->properties);
    }

    public function test_env_check_command_runs(): void
    {
        // phpunit.xml uses sync queue / array cache; check against the production drivers.
        config(['queue.default' => 'database', 'cache.default' => 'database']);

        $this->artisan('guild:env-check')->assertSuccessful();
    }

    public function test_env_check_flags_redis_queue(): void
    {
        config(['queue.default' => 'redis']);

        $this->artisan('guild:env-check')->assertFailed();
    }
}
