<?php

namespace Tests\Feature;

use Illuminate\Validation\ValidationException;
use Modules\Settings\Services\CrudSchemaMapper;
use Tests\TestCase;

class CrudCountsConfigTest extends TestCase
{
    private const STATUS = ['column' => 's', 'values' => [['value' => 'pending'], ['value' => 'failed']]];

    private const NAMES = ['id', 's', 'created_at', 'price'];

    public function test_keeps_known_items_and_drops_unknown_ones(): void
    {
        $r = CrudSchemaMapper::sanitizeCounts(['show' => true, 'items' => ['total', 'failed', 'gone', 'failed']], self::STATUS, self::NAMES);
        $this->assertSame(['total', 'failed'], $r['items']);
    }

    public function test_defaults_show_everything(): void
    {
        $this->assertSame(['show' => true, 'items' => [], 'custom' => [], 'icons' => [], 'size' => 'compact'], CrudSchemaMapper::sanitizeCounts([], null, self::NAMES));
        $this->assertFalse(CrudSchemaMapper::sanitizeCounts(['show' => false], null, self::NAMES)['show']);
    }

    public function test_custom_count_is_cleaned_and_its_item_kept(): void
    {
        $r = CrudSchemaMapper::sanitizeCounts([
            'items' => ['total', 'c_ab1', 'c_zzz'],
            'custom' => [['id' => 'A-b1!', 'label' => '  Expensive ', 'color' => 'nope', 'logic' => 'OR', 'rules' => [['column' => 'price', 'op' => '>', 'value' => '100']]]],
        ], self::STATUS, self::NAMES);
        $c = $r['custom'][0];
        $this->assertSame('ab1', $c['id']);
        $this->assertSame('Expensive', $c['label']);
        $this->assertSame('primary', $c['color']); // unknown colour falls back
        $this->assertSame('OR', $c['logic']);
        $this->assertSame(['total', 'c_ab1'], $r['items']);
    }

    public function test_custom_count_with_unknown_column_or_no_rules_is_refused(): void
    {
        foreach ([
            [['id' => 'a', 'label' => 'X', 'rules' => [['column' => 'secret_col', 'op' => '=', 'value' => '1']]]],
            [['id' => 'a', 'label' => 'X', 'rules' => []]],
            [['id' => 'a', 'label' => '', 'rules' => [['column' => 'id', 'op' => '=', 'value' => '1']]]],
        ] as $custom) {
            try {
                CrudSchemaMapper::sanitizeCounts(['custom' => $custom], null, self::NAMES);
                $this->fail('Expected a validation error.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_at_most_twelve_custom_counts_and_unique_ids(): void
    {
        $one = ['id' => 'a', 'label' => 'X', 'rules' => [['column' => 'id', 'op' => '>', 'value' => '0']]];
        $r = CrudSchemaMapper::sanitizeCounts(['custom' => array_fill(0, 20, $one)], null, self::NAMES);
        $this->assertCount(12, $r['custom']);
        $this->assertCount(12, array_unique(array_column($r['custom'], 'id')));
    }

    public function test_icons_are_kept_only_for_known_cards_and_valid_names(): void
    {
        $r = CrudSchemaMapper::sanitizeCounts([
            'icons' => ['total' => 'Layers', 'failed' => 'x-circle', 'gone' => 'star', 'pending' => 'bad name!'],
        ], self::STATUS, self::NAMES);
        $this->assertSame(['total' => 'layers', 'failed' => 'x-circle'], $r['icons']);
    }

    public function test_card_width_is_one_of_the_known_sizes(): void
    {
        $this->assertSame('fill', CrudSchemaMapper::sanitizeCounts(['size' => 'fill'], null, self::NAMES)['size']);
        $this->assertSame('compact', CrudSchemaMapper::sanitizeCounts(['size' => 'huge'], null, self::NAMES)['size']);
    }
}
