<?php

namespace Tests\Unit;

use Illuminate\Validation\ValidationException;
use Modules\Settings\Services\CrudSchemaMapper as M;
use Tests\TestCase;

class CrudSchemaMapperTest extends TestCase
{
    private function columns(): array
    {
        $c = fn (string $type, bool $null = true, ?string $default = null, string $extra = '') => ['type' => $type, 'nullable' => $null, 'default' => $default, 'extra' => $extra, 'comment' => ''];

        return [
            'id' => $c('bigint unsigned', false, null, 'auto_increment'),
            'erply_product_id' => $c('bigint unsigned', false),
            'name' => $c('varchar(100)', false),
            'note' => $c('text'),
            'qty' => $c('int', false, '0'),
            'active' => $c('tinyint(1)', false, '1'),
            'shopify_sync_status' => $c("enum('pending','synced','failed','skipped')", false, 'pending'),
            'meta' => $c('json'),
            'password' => $c('varchar(255)'),
            'created_at' => $c('timestamp'),
            'company_id' => $c('bigint unsigned', false),
        ];
    }

    public function test_db_types_map_to_field_types(): void
    {
        $this->assertSame('switch', M::fieldType('a', 'tinyint(1)'));
        $this->assertSame('number', M::fieldType('a', 'bigint unsigned'));
        $this->assertSame('number', M::fieldType('a', 'decimal(10,2)'));
        $this->assertSame('select', M::fieldType('a', "enum('x','y')"));
        $this->assertSame('datetime', M::fieldType('a', 'timestamp'));
        $this->assertSame('date', M::fieldType('a', 'date'));
        $this->assertSame('json', M::fieldType('a', 'json'));
        $this->assertSame('textarea', M::fieldType('a', 'longtext'));
        $this->assertSame('text', M::fieldType('a', 'varchar(20)'));
    }

    public function test_enum_values_are_read_with_escaped_quotes(): void
    {
        $v = M::enumValues("enum('a','it''s')");
        $this->assertSame(['a', "it's"], array_column($v, 'value'));
    }

    public function test_default_config_hides_secrets_and_locks_auto_columns(): void
    {
        $cfg = M::defaultConfig('product_mappings', $this->columns(), ['PRIMARY' => ['columns' => ['id']]]);
        $by = array_column($cfg['columns'], null, 'name');

        $this->assertArrayNotHasKey('password', $by);
        $this->assertTrue($by['id']['readonly']);
        $this->assertFalse($by['id']['show_in_form']);
        $this->assertTrue($by['company_id']['readonly']);
        $this->assertTrue($by['name']['required']);
        $this->assertFalse($by['qty']['required']); // has a default
        $this->assertSame('shopify_sync_status', $cfg['status']['column']);
        $this->assertSame(['pending', 'synced', 'failed', 'skipped'], array_column($cfg['status']['values'], 'value'));
        $this->assertFalse($cfg['can_sync']['shopify_push']); // no table can sync since the ERPLY / Shopify integrations were removed
        $this->assertFalse($cfg['can_sync']['erply_pull']);
    }

    public function test_unsyncable_table_cannot_push(): void
    {
        $cfg = M::defaultConfig('some_table', $this->columns(), []);
        $this->assertFalse($cfg['can_sync']['shopify_push']);
        $this->assertFalse($cfg['can_sync']['erply_pull']);
    }

    public function test_sanitize_rejects_unknown_column_and_secret_column(): void
    {
        foreach (['nope', 'password'] as $bad) {
            try {
                M::sanitize('t', ['columns' => [['name' => $bad, 'field_type' => 'text']]], $this->columns());
                $this->fail("expected failure for $bad");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_sanitize_rejects_bad_type_condition_and_push(): void
    {
        $base = ['columns' => [['name' => 'name', 'field_type' => 'text']]];
        $cases = [
            ['columns' => [['name' => 'name', 'field_type' => 'script']]],
            $base + ['conditions' => [['scope' => 'list_filter', 'rules' => [['column' => 'evil`col', 'op' => '=', 'value' => '1']]]]],
            $base + ['conditions' => [['scope' => 'list_filter', 'rules' => [['column' => 'name', 'op' => 'sleep', 'value' => '1']]]]],
            $base + ['sync' => ['shopify_push' => ['enabled' => true]]], // on a table that has no push entity
        ];
        foreach ($cases as $in) {
            try {
                M::sanitize('some_table', $in, $this->columns());
                $this->fail('expected validation failure: '.json_encode($in));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_sanitize_keeps_clean_config(): void
    {
        $out = M::sanitize('product_mappings', [
            'columns' => [['name' => 'name', 'label' => ' Name ', 'field_type' => 'text', 'show_in_list' => 1, 'required' => 1]],
            'status' => ['column' => 'shopify_sync_status', 'values' => [['value' => 'pending', 'label' => 'P', 'color' => 'bad-color']]],
            'conditions' => [['scope' => 'row_action', 'target' => 'push', 'logic' => 'OR', 'rules' => [['column' => 'shopify_sync_status', 'op' => '!=', 'value' => 'synced']]]],
        ], $this->columns());

        $this->assertSame('Name', $out['columns'][0]['label']);
        $this->assertTrue($out['columns'][0]['show_in_list']);
        $this->assertSame('secondary', $out['status']['values'][0]['color']); // unknown colour falls back
        $this->assertSame('OR', $out['conditions'][0]['logic']);
        $this->assertFalse($out['sync']['erply_pull']['enabled']);
    }
    public function test_filter_flag_defaults_by_type_and_is_kept(): void
    {
        $cfg = M::defaultConfig('product_mappings', $this->columns(), ['PRIMARY' => ['columns' => ['id']]]);
        $by = array_column($cfg['columns'], null, 'name');
        $this->assertTrue($by['shopify_sync_status']['filterable']); // select
        $this->assertTrue($by['active']['filterable']);              // switch
        $this->assertFalse($by['name']['filterable']);               // plain text
        $this->assertFalse($by['company_id']['filterable']);

        $out = M::sanitize('product_mappings', ['columns' => [
            ['name' => 'name', 'field_type' => 'text', 'filterable' => 1],
            ['name' => 'qty', 'field_type' => 'number'],
        ]], $this->columns());
        $this->assertTrue($out['columns'][0]['filterable']);
        $this->assertFalse($out['columns'][1]['filterable']);
    }

    public function test_rule_that_needs_a_value_cannot_be_empty(): void
    {
        $base = ['columns' => [['name' => 'name', 'field_type' => 'text']]];
        try {
            M::sanitize('t', $base + ['conditions' => [['scope' => 'list_filter', 'rules' => [['column' => 'name', 'op' => '=', 'value' => '  ']]]]], $this->columns());
            $this->fail('expected an empty-value failure');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('config.conditions.0.rules.0', $e->errors());
        }

        // "is empty" / "has a value" need no value
        $out = M::sanitize('t', $base + ['conditions' => [['scope' => 'list_filter', 'rules' => [['column' => 'name', 'op' => 'not_null', 'value' => '']]]]], $this->columns());
        $this->assertSame('not_null', $out['conditions'][0]['rules'][0]['op']);
    }
}