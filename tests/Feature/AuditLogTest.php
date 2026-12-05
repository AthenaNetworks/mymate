<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The log of changes made through limited roles (GitHub #122): admin-only, newest first, filterable. */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function entry(User $user, string $action, string $at): AuditLog
    {
        $log = AuditLog::create([
            'user_id' => $user->id, 'user_name' => $user->name, 'action' => $action,
            'subject_type' => 'device', 'subject_id' => 7, 'subject_name' => 'rtr',
            'changes' => ['note' => ['from' => null, 'to' => 'x']], 'role_ids' => [1],
        ]);
        $log->created_at = $at;
        $log->save();

        return $log;
    }

    public function test_an_admin_lists_and_filters_the_log(): void
    {
        $field = User::factory()->create();
        $old = $this->entry($field, 'devices.note', '2026-12-01 10:00:00');
        $new = $this->entry($field, 'devices.location', '2026-12-04 10:00:00');

        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/audit-log')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.user_name', $field->name)
            ->assertJsonPath('data.1.changes.note.to', 'x')
            ->assertJsonPath('meta.total', 2);
        $this->getJson('/api/audit-log?since=2026-12-03')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new->id);
        // `since` with an offset is compared in UTC: the newer entry is at 10:00 UTC, so a cutoff a
        // second either side of 05:00-05:00 includes it or not.
        $this->getJson('/api/audit-log?since='.urlencode('2026-12-04T04:59:59-05:00'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new->id);
        $this->getJson('/api/audit-log?since='.urlencode('2026-12-04T05:00:01-05:00'))->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson('/api/audit-log?since='.urlencode('2026-12-04T11:00:00+02:00'))->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson('/api/audit-log?action=devices.note')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
        $this->getJson('/api/audit-log?action=settings')->assertUnprocessable();
    }

    public function test_the_entry_outlives_the_operator(): void
    {
        $field = User::factory()->create(['name' => 'Dana']);
        $this->entry($field, 'devices.note', '2026-12-01 10:00:00');
        $field->delete();

        $this->actingAs(User::factory()->admin()->create())->getJson('/api/audit-log')->assertOk()
            ->assertJsonPath('data.0.user_id', null)
            ->assertJsonPath('data.0.user_name', 'Dana');
    }

    public function test_only_an_admin_can_read_it(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/audit-log')->assertForbidden();
        $restricted = User::factory()->create(['restricted' => true]);
        $this->actingAs($restricted)->getJson('/api/audit-log')->assertForbidden();
    }
}
