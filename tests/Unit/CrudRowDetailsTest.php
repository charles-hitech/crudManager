<?php

namespace Tests\Unit;

use Illuminate\Validation\ValidationException;
use Modules\Settings\Services\CrudSchemaMapper as M;
use Tests\TestCase;

class CrudRowDetailsTest extends TestCase
{
    private function columns(): array
    {
        $c = fn (string $type) => ['type' => $type, 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => ''];

        return ['id' => $c('bigint unsigned'), 'name' => $c('varchar(50)')];
    }

    private function base(array $over = []): array
    {
        return $over + ['columns' => [['name' => 'name', 'field_type' => 'text']]];
    }

    public function test_view_defaults_to_modal_and_is_kept(): void
    {
        $this->assertSame('modal', M::sanitize('t', $this->base(), $this->columns())['view']);
        $this->assertSame('modal', M::defaultConfig('t', $this->columns(), [])['view']);

        foreach (['modal', 'page', 'off'] as $mode) {
            $this->assertSame($mode, M::sanitize('t', $this->base(['view' => $mode]), $this->columns())['view']);
        }
    }

    public function test_bad_view_mode_is_rejected(): void
    {
        foreach (['popup', '', 'ON', ['modal']] as $bad) {
            try {
                M::sanitize('t', $this->base(['view' => $bad]), $this->columns());
                $this->fail('expected a validation failure for '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('config.view', $e->errors());
            }
        }
    }
}
