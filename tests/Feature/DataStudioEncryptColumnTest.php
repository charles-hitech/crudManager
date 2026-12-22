<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ColumnCrypt;
use Modules\Settings\Services\CrudSchemaMapper;
use Tests\TestCase;

/** The per-column Encrypt switch of Data Studio (never converts real data here: only the rules and the guards are tested). */
class DataStudioEncryptColumnTest extends TestCase
{
    private function schema(): array
    {
        return [
            'columns' => [
                'id' => ['type' => 'bigint unsigned'], 'name' => ['type' => 'varchar(255)'], 'notes' => ['type' => 'text'], 'code' => ['type' => 'varchar(40)'],
                'qty' => ['type' => 'int'], 'kind' => ['type' => "enum('a','b')"], 'owner_id' => ['type' => 'varchar(36)'], 'api_token' => ['type' => 'varchar(80)'], 'meta' => ['type' => 'json'],
            ],
            'indexes' => [
                'PRIMARY' => ['columns' => ['id'], 'unique' => true, 'primary' => true],
                'uq_code' => ['columns' => ['code'], 'unique' => true, 'primary' => false],
                'idx_name' => ['columns' => ['name'], 'unique' => false, 'primary' => false],
            ],
            'fks' => ['owner_id' => ['table' => 'users', 'key' => 'id']],
        ];
    }

    public function test_plain_text_columns_can_be_encrypted(): void
    {
        $s = $this->schema();
        $this->assertNull(CrudSchemaMapper::encryptReason('widgets', 'name', $s), 'a normal (non-unique) index is fine');
        $this->assertNull(CrudSchemaMapper::encryptReason('widgets', 'notes', $s));
    }

    public function test_keys_numbers_links_unique_and_secret_columns_are_refused_with_a_reason(): void
    {
        $s = $this->schema();
        foreach (['id', 'code', 'qty', 'kind', 'owner_id', 'api_token', 'meta', 'missing'] as $c) {
            $this->assertIsString(CrudSchemaMapper::encryptReason('widgets', $c, $s), "$c must be refused");
        }
        $this->assertIsString(CrudSchemaMapper::encryptReason('users', 'name', $s));
        $this->assertIsString(CrudSchemaMapper::encryptReason('settings', 'name', $s));
    }

    public function test_the_columns_response_tells_what_is_encrypted_and_what_can_be(): void
    {
        $u = User::query()->get()->first(fn ($x) => $x->canManageMaintenance());
        if (! $u) {
            $this->markTestSkipped('No system super admin in the test database.');
        }
        $j = $this->actingAs($u)->getJson('/settings/data-studio/columns?table=activity_log')->assertOk()->json();
        $this->assertIsArray($j['encrypted']);
        $this->assertArrayHasKey('id', $j['encryptable']);
        $this->assertNotNull($j['encryptable']['id'], 'the primary key is never encryptable');
        $this->assertArrayHasKey('protection_on', $j);
    }

    public function test_switching_a_column_needs_the_master_password(): void
    {
        $u = User::query()->get()->first(fn ($x) => $x->canManageMaintenance());
        if (! $u) {
            $this->markTestSkipped('No system super admin in the test database.');
        }
        $r = $this->actingAs($u)->postJson('/settings/data-studio/encrypt', ['table' => 'activity_log', 'column' => 'message', 'on' => true]);
        $this->assertContains($r->status(), [403, 422, 428], 'refused without the master password');
        $this->assertFalse(ColumnCrypt::isEncrypted('activity_log', 'message'), 'nothing was converted');
    }
}
