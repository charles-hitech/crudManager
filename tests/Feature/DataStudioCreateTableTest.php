<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class DataStudioCreateTableTest extends TestCase
{
    public function test_data_studio_offers_create_table_to_a_system_super_admin(): void
    {
        $u = User::query()->get()->first(fn ($x) => $x->canManageMaintenance());
        if (! $u) {
            $this->markTestSkipped('No system super admin in the test database.');
        }
        $r = $this->actingAs($u)->get('/settings/data-studio');
        $r->assertOk();
        $props = $r->viewData('page')['props'] ?? [];
        $this->assertTrue($props['canSchema'] ?? false);
        $this->assertIsArray($props['githubBranches'] ?? null);
    }

    public function test_title_and_url_name_availability_uses_the_save_rules(): void
    {
        $u = User::query()->get()->first(fn ($x) => $x->canManageMaintenance());
        if (! $u) {
            $this->markTestSkipped("No system super admin in the test database.");
        }
        $bad = $this->actingAs($u)->getJson("/settings/data-studio/check?title=Zz+Free+Title+9&slug=Bad+Slug!")->assertOk()->json();
        $this->assertTrue($bad["title"]["ok"]);
        $this->assertFalse($bad["slug"]["ok"]);
        $ok = $this->actingAs($u)->getJson("/settings/data-studio/check?slug=zz-free-slug-9")->assertOk()->json();
        $this->assertTrue($ok["slug"]["ok"]);
        $this->assertArrayNotHasKey("title", $ok);
    }
}
