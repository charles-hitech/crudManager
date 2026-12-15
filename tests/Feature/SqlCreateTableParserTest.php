<?php

namespace Tests\Feature;

use Modules\Settings\Services\SchemaChangeGenerator;
use Modules\Settings\Services\SqlCreateTableParser;
use Tests\TestCase;

class SqlCreateTableParserTest extends TestCase
{
    private const DUMP = <<<'SQL'
-- phpMyAdmin dump
/*!40101 SET NAMES utf8mb4 */;
CREATE TABLE `zz_products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sku` varchar(40) NOT NULL COMMENT 'Stock code, unique',
  `name` varchar(120) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `qty` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `kind` enum('simple','variant','bundle') NOT NULL DEFAULT 'simple',
  `notes` text,
  `photo` blob,
  `shop_id` int(11) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sku` (`sku`),
  KEY `idx_shop` (`shop_id`),
  KEY `idx_pair` (`sku`,`shop_id`),
  CONSTRAINT `fk_shop` FOREIGN KEY (`shop_id`) REFERENCES `shops` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zz_tags (tag_code CHAR(8) NOT NULL PRIMARY KEY, label VARCHAR(300));
SQL;

    public function test_a_typical_dump_becomes_create_table_forms_with_warnings(): void
    {
        $r = SqlCreateTableParser::parse(self::DUMP);

        $this->assertCount(2, $r);
        $p = $r[0];
        $this->assertSame('zz_products', $p['name']);
        $this->assertTrue($p['form']['timestamps']);
        $this->assertFalse($p['form']['soft_deletes']);
        $cols = array_column($p['form']['columns'], null, 'column');
        $this->assertSame(['sku', 'name', 'price', 'qty', 'active', 'kind', 'notes', 'shop_id'], array_keys($cols), 'id, timestamps and the blob are not columns');

        $this->assertSame('varchar', $cols['sku']['type']);
        $this->assertSame(40, $cols['sku']['length']);
        $this->assertTrue($cols['sku']['col_unique']);
        $this->assertSame('Stock code, unique', $cols['sku']['comment']);
        $this->assertFalse($cols['sku']['nullable']);
        $this->assertTrue($cols['name']['nullable']);
        $this->assertSame(['decimal', 10, 2, '0.00'], [$cols['price']['type'], $cols['price']['precision'], $cols['price']['scale'], $cols['price']['default']]);
        $this->assertTrue($cols['qty']['unsigned']);
        $this->assertSame('boolean', $cols['active']['type'], 'tinyint(1) is a Yes/No');
        $this->assertSame('simple,variant,bundle', $cols['kind']['values']);
        $this->assertTrue($cols['notes']['nullable'] || $cols['notes']['default'] === '');
        $this->assertTrue($cols['shop_id']['col_index']);

        $w = implode("\n", $p['warnings']);
        $this->assertStringContainsString('blob', $w);
        $this->assertStringContainsString('Foreign key', $w);
        $this->assertStringContainsString('several columns', $w);
        $this->assertStringContainsString('Table options', $w);
    }

    public function test_the_second_table_keeps_its_own_key_as_unique_and_long_varchar_becomes_text(): void
    {
        $t = SqlCreateTableParser::parse(self::DUMP)[1];
        $cols = array_column($t['form']['columns'], null, 'column');

        $this->assertSame('zz_tags', $t['name']);
        $this->assertSame('char', $cols['tag_code']['type']);
        $this->assertTrue($cols['tag_code']['col_unique']);
        $this->assertSame('text', $cols['label']['type']);
        $this->assertStringContainsString('primary key', strtolower(implode(' ', $t['warnings'])));
    }

    public function test_every_parsed_form_passes_the_create_table_preview(): void
    {
        foreach (SqlCreateTableParser::parse(self::DUMP) as $t) {
            $built = SchemaChangeGenerator::build($t['form'], ['exists' => false, 'columns' => [], 'indexes' => [], 'rows' => 0], 'tester');
            $this->assertStringContainsString('CREATE TABLE `'.$t['name'].'`', $built['sql'][0]);
        }
    }

    public function test_garbage_gives_nothing_and_quotes_or_comments_do_not_confuse_it(): void
    {
        $this->assertSame([], SqlCreateTableParser::parse('SELECT 1; DROP TABLE x;'));
        $r = SqlCreateTableParser::parse("CREATE TABLE zz_q (\n  note varchar(50) DEFAULT 'a,b (c)' COMMENT 'it''s, ok', -- trailing, comment\n  /* x */ kind enum('a b','c-d') NOT NULL\n);");
        $cols = array_column($r[0]['form']['columns'], null, 'column');
        $this->assertSame('a,b (c)', $cols['note']['default']);
        $this->assertSame("it's, ok", $cols['note']['comment']);
        $this->assertSame('a b,c-d', $cols['kind']['values']);
    }
}
