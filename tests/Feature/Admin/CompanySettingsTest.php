<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Settings\CareersSettings;
use App\Settings\CompanySettings;
use App\Settings\LeaveSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CompanySettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    protected function validCompanyPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Acme IT',
            'legal_name' => null,
            'phone' => null,
            'website' => null,
            'address_line1' => null,
            'address_line2' => null,
            'city' => null,
            'region' => null,
            'postal_code' => null,
            'country' => null,
            'email_domain' => 'example.com',
            'work_day_start_time' => '09:00',
            'work_day_end_time' => '17:00',
        ], $overrides);
    }

    public function test_super_admin_can_view_company_settings(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->get(route('admin.company.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/CompanySettings')
                ->has('company.name')
                ->where('company.work_day_start_time', '09:00')
                ->where('company.work_day_end_time', '17:00'));
    }

    public function test_admin_cannot_view_company_settings(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user)
            ->get(route('admin.company.edit'))
            ->assertForbidden();
    }

    public function test_team_head_cannot_view_company_settings(): void
    {
        $user = User::factory()->teamHead()->withPrimaryTeam()->create();

        $this->actingAs($user)
            ->get(route('admin.company.edit'))
            ->assertForbidden();
    }

    public function test_staff_cannot_view_company_settings(): void
    {
        $user = User::factory()->withPrimaryTeam()->create();

        $this->actingAs($user)
            ->get(route('admin.company.edit'))
            ->assertForbidden();
    }

    public function test_client_cannot_view_company_settings(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->get(route('admin.company.edit'))
            ->assertForbidden();
    }

    public function test_admin_cannot_update_company_settings(): void
    {
        $user = User::factory()->admin()->create();
        $originalName = app(CompanySettings::class)->name;

        $this->actingAs($user)
            ->patch(route('admin.company.update'), $this->validCompanyPayload([
                'name' => 'Updated Org Name',
                'email_domain' => 'example.org',
            ]))
            ->assertForbidden();

        $this->assertSame($originalName, app(CompanySettings::class)->name);
    }

    public function test_super_admin_can_update_company_settings(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->patch(route('admin.company.update'), $this->validCompanyPayload([
                'name' => 'Updated Org Name',
                'email_domain' => 'example.org',
            ]))
            ->assertRedirect(route('admin.company.edit'));

        $settings = app(CompanySettings::class);

        $this->assertSame('Updated Org Name', $settings->name);
        $this->assertSame('example.org', $settings->email_domain);
    }

    public function test_super_admin_can_update_working_hours(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->patch(route('admin.company.update'), $this->validCompanyPayload([
                'work_day_start_time' => '08:30',
                'work_day_end_time' => '18:00',
            ]))
            ->assertRedirect(route('admin.company.edit'));

        $settings = app(CompanySettings::class);

        $this->assertSame('08:30', $settings->work_day_start_time);
        $this->assertSame('18:00', $settings->work_day_end_time);
    }

    public function test_admin_cannot_view_leave_and_careers_settings_and_task_tags(): void
    {
        $user = User::factory()->admin()->withPrimaryTeam()->create();

        $this->actingAs($user)
            ->get(route('admin.leave-settings.edit'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('admin.careers-settings.edit'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('admin.task-tags.index'))
            ->assertForbidden();
    }

    public function test_super_admin_can_view_leave_and_careers_settings_and_task_tags(): void
    {
        $user = User::factory()->superAdmin()->withPrimaryTeam()->create();

        $this->actingAs($user)
            ->get(route('admin.leave-settings.edit'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('admin.careers-settings.edit'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('admin.task-tags.index'))
            ->assertOk();
    }

    public function test_admin_can_still_manage_users_and_job_postings(): void
    {
        $user = User::factory()->admin()->withPrimaryTeam()->create();

        $this->actingAs($user)
            ->get(route('admin.users.index'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('admin.job-postings.index'))
            ->assertOk();
    }

    public function test_admin_cannot_update_leave_and_careers_settings(): void
    {
        $user = User::factory()->admin()->withPrimaryTeam()->create();
        $originalLeaveEmails = app(LeaveSettings::class)->notification_emails;
        $originalCareersEmails = app(CareersSettings::class)->notification_emails;

        $this->actingAs($user)
            ->patch(route('admin.leave-settings.update'), [
                'notification_emails_text' => 'blocked-leave@example.com',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->patch(route('admin.careers-settings.update'), [
                'notification_emails_text' => 'blocked-careers@example.com',
            ])
            ->assertForbidden();

        $this->assertSame($originalLeaveEmails, app(LeaveSettings::class)->notification_emails);
        $this->assertSame($originalCareersEmails, app(CareersSettings::class)->notification_emails);
    }

    public function test_company_settings_rejects_end_before_start(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->patch(route('admin.company.update'), $this->validCompanyPayload([
                'work_day_start_time' => '17:00',
                'work_day_end_time' => '09:00',
            ]))
            ->assertSessionHasErrors('work_day_end_time');
    }

    public function test_company_settings_update_validates_email_domain(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->patch(route('admin.company.update'), $this->validCompanyPayload([
                'email_domain' => 'not a domain! ',
            ]))
            ->assertSessionHasErrors('email_domain');
    }

    public function test_guest_cannot_view_company_settings(): void
    {
        $this->get(route('admin.company.edit'))
            ->assertRedirect(route('login'));
    }
}
