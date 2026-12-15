<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Processors\MySqlProcessor;
use Modules\Settings\Services\CrudConditionEvaluator as E;
use PHPUnit\Framework\TestCase;

class CrudConditionEvaluatorTest extends TestCase
{
    private function conds(string $op, string $value = '', string $logic = 'AND', string $scope = 'row_action', string $target = 'push'): array
    {
        return [['scope' => $scope, 'target' => $target, 'logic' => $logic, 'rules' => [['column' => 'status', 'op' => $op, 'value' => $value]]]];
    }

    public function test_no_conditions_means_allowed(): void
    {
        $this->assertTrue(E::passes([], 'row_action', 'push', ['status' => 'x']));
    }

    public function test_operators_on_a_row(): void
    {
        $row = ['status' => 'failed', 'qty' => '5', 'gone' => null];
        $this->assertTrue(E::passes($this->conds('=', 'failed'), 'row_action', 'push', $row));
        $this->assertFalse(E::passes($this->conds('=', 'synced'), 'row_action', 'push', $row));
        $this->assertTrue(E::passes($this->conds('!=', 'synced'), 'row_action', 'push', $row));
        $this->assertTrue(E::passes($this->conds('in', 'failed, pending'), 'row_action', 'push', $row));
        $this->assertTrue(E::passes($this->conds('not_in', 'synced,skipped'), 'row_action', 'push', $row));
        $this->assertTrue(E::passes($this->conds('like', 'FAIL'), 'row_action', 'push', $row));
        $this->assertTrue(E::passes($this->conds('not_null'), 'row_action', 'push', $row));
        $this->assertFalse(E::passes([['scope' => 'row_action', 'target' => 'push', 'logic' => 'AND', 'rules' => [['column' => 'qty', 'op' => '>', 'value' => '9']]]], 'row_action', 'push', $row));
        $this->assertTrue(E::passes([['scope' => 'row_action', 'target' => 'push', 'logic' => 'AND', 'rules' => [['column' => 'gone', 'op' => 'null', 'value' => '']]]], 'row_action', 'push', $row));
    }

    public function test_and_or_logic(): void
    {
        $rules = [['column' => 'status', 'op' => '=', 'value' => 'a'], ['column' => 'qty', 'op' => '=', 'value' => '1']];
        $row = ['status' => 'a', 'qty' => '2'];
        $and = [['scope' => 'row_action', 'target' => 'edit', 'logic' => 'AND', 'rules' => $rules]];
        $or = [['scope' => 'row_action', 'target' => 'edit', 'logic' => 'OR', 'rules' => $rules]];
        $this->assertFalse(E::passes($and, 'row_action', 'edit', $row));
        $this->assertTrue(E::passes($or, 'row_action', 'edit', $row));
    }

    public function test_conditions_of_other_targets_are_ignored(): void
    {
        $this->assertTrue(E::passes($this->conds('=', 'nope', 'AND', 'row_action', 'delete'), 'row_action', 'push', ['status' => 'x']));
    }

    public function test_list_filter_compiles_to_bound_where(): void
    {
        $conn = new Connection(fn () => null);
        $q = new Builder($conn, new MySqlGrammar($conn), new MySqlProcessor);
        $q->from('t');
        E::applyToQuery($q, [
            ['scope' => 'list_filter', 'target' => '', 'logic' => 'OR', 'rules' => [
                ['column' => 'status', 'op' => 'in', 'value' => "a,b'; drop table t;--"],
                ['column' => 'qty', 'op' => '>', 'value' => '3'],
            ]],
        ]);

        $sql = $q->toSql();
        $this->assertStringContainsString('`status` in (?, ?)', $sql);
        $this->assertStringContainsString('or `qty` > ?', $sql);
        $this->assertStringNotContainsString('drop table', $sql);
        $this->assertContains("b'; drop table t;--", $q->getBindings());
    }
}
