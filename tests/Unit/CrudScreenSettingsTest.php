<?php

namespace Tests\Unit;

use Illuminate\Validation\ValidationException;
use Modules\Settings\Services\CrudSchemaMapper as M;
use Tests\TestCase;

class CrudScreenSettingsTest extends TestCase
{
    private function columns(): array
    {
        $c = fn (string $type, bool $null = true) => ['type' => $type, 'nullable' => $null, 'default' => null, 'extra' => '', 'comment' => ''];

        return ['id' => $c('bigint unsigned', false), 'name' => $c('varchar(50)'), 'is_active' => $c('tinyint(1)'), 'sync_status' => $c("enum('pending','synced')")];
    }

    private function base(array $over = []): array
    {
        return $over + ['columns' => [
            ['name' => 'name', 'field_type' => 'text'],
            ['name' => 'is_active', 'field_type' => 'switch'],
            ['name' => 'sync_status', 'field_type' => 'select', 'options' => [['value' => 'pending'], ['value' => 'synced']]],
            ['name' => 'id', 'field_type' => 'number', 'readonly' => 1],
        ]];
    }

    public function test_defaults_when_a_screen_has_no_settings_yet(): void
    {
        $out = M::sanitize('t', $this->base(), $this->columns());
        $this->assertSame(['add' => 'modal', 'edit' => 'modal'], $out['form']);
        $this->assertSame(['icon' => 'table', 'section' => 'Data', 'position' => 'last'], $out['menu']);
        $this->assertSame([], $out['toggles']);
        $this->assertTrue($out['conditions_enabled']);

        $cfg = M::defaultConfig('t', $this->columns(), []);
        $this->assertSame('modal', $cfg['form']['add']);
        $this->assertTrue($cfg['conditions_enabled']);
    }

    public function test_settings_are_kept_and_cleaned(): void
    {
        $out = M::sanitize('t', $this->base([
            'form' => ['add' => 'page', 'edit' => 'modal'],
            'menu' => ['icon' => ' Box-Seam ', 'section' => '  Reports ', 'position' => 'first'],
            'status' => ['column' => 'sync_status', 'values' => [['value' => 'pending', 'label' => 'P', 'color' => 'warning']]],
            'toggles' => ['is_active', 'sync_status', 'is_active'],
            'conditions_enabled' => 0,
        ]), $this->columns());

        $this->assertSame('page', $out['form']['add']);
        $this->assertSame(['icon' => 'box-seam', 'section' => 'Reports', 'position' => 'first'], $out['menu']);
        $this->assertSame(['is_active', 'sync_status'], $out['toggles']); // duplicates dropped
        $this->assertFalse($out['conditions_enabled']);
    }

    public function test_bad_settings_are_rejected(): void
    {
        $cases = [
            'form mode' => ['form' => ['add' => 'popup']],
            'icon' => ['menu' => ['icon' => 'bi bi-<script>']],
            'section too long' => ['menu' => ['section' => str_repeat('a', 61)]],
            'position' => ['menu' => ['position' => 'middle']],
            'toggle on a text column' => ['toggles' => ['name']],
            'toggle on a read-only column' => ['toggles' => ['id']],
            'toggle on an unknown column' => ['toggles' => ['nope']],
            'toggle on the status column when no status is set' => ['toggles' => ['sync_status']],
        ];
        foreach ($cases as $label => $extra) {
            try {
                M::sanitize('t', $this->base($extra), $this->columns());
                $this->fail("expected a validation failure: $label");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_form_in_decides_add_edit_or_both(): void
    {
        $out = M::sanitize('t', ['columns' => [
            ['name' => 'name', 'field_type' => 'text', 'form_in' => 'add'],
            ['name' => 'is_active', 'field_type' => 'switch', 'form_in' => 'edit'],
            ['name' => 'sync_status', 'field_type' => 'text', 'show_in_form' => 1],  // saved before the option existed
            ['name' => 'id', 'field_type' => 'number'],                               // old flag off
        ]], $this->columns());
        $by = array_column($out['columns'], null, 'name');

        $this->assertSame('add', $by['name']['form_in']);
        $this->assertTrue($by['name']['show_in_form']);
        $this->assertSame('both', $by['sync_status']['form_in']);
        $this->assertSame('none', $by['id']['form_in']);
        $this->assertFalse($by['id']['show_in_form']);

        $this->assertTrue(M::inForm($by['name'], 'add'));
        $this->assertFalse(M::inForm($by['name'], 'edit'));
        $this->assertTrue(M::inForm($by['is_active'], 'edit'));
        $this->assertFalse(M::inForm($by['is_active'], 'add'));
        $this->assertTrue(M::inForm($by['sync_status'], 'add') && M::inForm($by['sync_status'], 'edit'));
        $this->assertFalse(M::inForm($by['id'], 'add') || M::inForm($by['id'], 'edit'));
    }

    public function test_bad_form_in_is_rejected_and_column_order_is_kept(): void
    {
        try {
            M::sanitize('t', ['columns' => [['name' => 'name', 'field_type' => 'text', 'form_in' => 'bogus']]], $this->columns());
            $this->fail('expected a validation failure');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('config.columns.0.form_in', $e->errors());
        }

        $out = M::sanitize('t', ['columns' => [
            ['name' => 'sync_status', 'field_type' => 'text'], ['name' => 'name', 'field_type' => 'text'], ['name' => 'is_active', 'field_type' => 'switch'],
        ]], $this->columns());
        $this->assertSame(['sync_status', 'name', 'is_active'], array_column($out['columns'], 'name')); // the drag-and-drop order is stored as sent
    }

    public function test_bulk_delete_is_off_by_default_and_kept_when_on(): void
    {
        $this->assertFalse(M::sanitize('t', $this->base(), $this->columns())['bulk_delete']);
        $this->assertFalse(M::defaultConfig('t', $this->columns(), [])['bulk_delete']);
        $this->assertTrue(M::sanitize('t', $this->base(['bulk_delete' => 1]), $this->columns())['bulk_delete']);
    }
}
