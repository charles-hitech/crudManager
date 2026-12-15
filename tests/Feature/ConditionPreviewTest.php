<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class ConditionPreviewTest extends TestCase
{
    private function admin(): User
    {
        $u = User::query()->get()->first(fn ($x) => $x->canManageMaintenance());
        if (! $u) {
            $this->markTestSkipped('No system super admin in the test database.');
        }

        return $u;
    }

    public function test_counts_rows_a_list_rule_keeps(): void
    {
        $r = $this->actingAs($this->admin())->postJson('/settings/data-studio/conditions/preview', [
            'table' => 'activity_log', 'logic' => 'AND', 'rules' => [['column' => 'level', 'op' => '=', 'value' => 'info']],
        ]);
        $r->assertOk();
        $j = $r->json();
        $this->assertGreaterThanOrEqual($j['matched'], $j['total']);
        $this->assertGreaterThanOrEqual(0, $j['matched']);
    }

    public function test_rejects_unknown_column_unknown_operator_and_missing_value(): void
    {
        $post = fn (array $rule) => $this->actingAs($this->admin())->postJson('/settings/data-studio/conditions/preview', ['table' => 'activity_log', 'rules' => [$rule]]);
        $post(['column' => 'nope', 'op' => '=', 'value' => 'x'])->assertStatus(422);
        $post(['column' => 'level', 'op' => 'DROP', 'value' => 'x'])->assertStatus(422);
        $post(['column' => 'level', 'op' => '=', 'value' => ''])->assertStatus(422);
    }

    public function test_needs_a_system_super_admin(): void
    {
        $this->postJson('/settings/data-studio/conditions/preview', ['table' => 'activity_log', 'rules' => [['column' => 'level', 'op' => '=', 'value' => 'info']]])->assertStatus(401);
    }
}
