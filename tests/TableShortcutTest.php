<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Orm\Exception\PbatisException;

use function Pbatis\select;

/**
 * 表的列快捷访问与 FROM 推断。
 *
 * <p>覆盖 {@code $table->col} 快捷方式、{@code select($table)} 自动 FROM、
 * {@code selectFrom} 去重（避免 FROM a, a 自连接）、列推断 FROM。</p>
 */
class TableShortcutTest extends Fixtures
{
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
    }

    private function compile($stmt): string
    {
        return $this->engine->getCompiler()->compile($stmt)->sql;
    }

    public function testColumnShortcutEqualsColumnCollection(): void
    {
        $short = $this->users->name;
        $long = $this->users->name;

        $this->assertInstanceOf(\Pbatis\Sql\ColumnRef::class, $short);
        $this->assertSame($long->getName(), $short->getName());
        $this->assertSame($long->getTable(), $short->getTable());
        $this->assertSame(
            $this->engine->getCompiler()->compile(select($this->users)->where($this->users->name->eq('张三')))->sql,
            $this->engine->getCompiler()->compile(select($this->users)->where($this->users->name->eq('张三')))->sql
        );
    }

    public function testTableNameAliasAndMetadataAccessors(): void
    {
        $this->assertSame('users', $this->users->getName());
        $this->assertNull($this->users->getAlias());
        $this->assertSame($this->metadata, $this->users->getMetadata());

        $aliased = $this->users->alias('u');
        $this->assertSame('u', $aliased->getAlias());
        $this->assertSame('u', $aliased->getRef());
        $this->assertSame('users', $this->users->getName(), 'alias() 返回副本，原表不变');
    }

    public function testIssetReportsColumnExistence(): void
    {
        $this->assertTrue(isset($this->users->name));
        $this->assertFalse(isset($this->users->no_such_column));
        $this->assertTrue(isset($this->users->c));
    }

    public function testSelectTableAutoFillsFrom(): void
    {
        $sql = $this->compile(select($this->users));
        $this->assertStringContainsString('FROM "users"', $sql);
        $this->assertSame(1, substr_count($sql, 'FROM'));
    }

    public function testSelectFromSameSourceIsDeduplicated(): void
    {
        // 旧写法会产生 FROM "users", "users"（自连接）
        $sql = $this->compile(select($this->users)->selectFrom($this->users));
        $this->assertSame(1, substr_count($sql, 'FROM'));
        $this->assertStringContainsString('FROM "users"', $sql);
    }

    public function testSelectColumnInfersFrom(): void
    {
        $sql = $this->compile(select($this->users->name));
        $this->assertStringContainsString('FROM "users"', $sql);
    }

    public function testSelectAcrossTablesDoesNotInferFrom(): void
    {
        // 跨表无法推断，仍需显式 select_from
        $sql = $this->compile(select($this->users->name, $this->addresses->city));
        $this->assertStringNotContainsString('FROM', $sql);
    }

    public function testShortcutSyntaxExecutesEndToEnd(): void
    {
        $this->seedUsers();
        $rows = $this->engine->execute(
            select($this->users)->where($this->users->active->eq(true))->orderBy($this->users->age->desc())
        )->all();

        $this->assertCount(4, $rows);
        $this->assertSame('王五', $rows[0]['name']);
    }

    public function testJoinWithShortcutColumns(): void
    {
        $sql = $this->compile(
            select($this->users->name, $this->addresses->city)
                ->selectFrom($this->users)
                ->join($this->addresses, $this->addresses->user_id->eq($this->users->id))
        );
        $this->assertStringContainsString('INNER JOIN "addresses"', $sql);
        $this->assertStringContainsString('ON "addresses"."user_id" = "users"."id"', $sql);
    }

    public function testCamelCaseApiProducesSameSqlAsSnakeCase(): void
    {
        $camel = $this->compile(
            select($this->users)
                ->orderBy($this->users->age->desc(), $this->users->id->asc())
                ->limit(10, 20)
        );
        $snake = $this->compile(
            select($this->users)
                ->order_by($this->users->age->desc(), $this->users->id->asc())
                ->limit(10)
                ->offset(20)
        );
        $this->assertSame($snake, $camel);
        $this->assertStringContainsString('LIMIT 10 OFFSET 20', $camel);
    }

    public function testLimitWithoutOffsetAddsNoOffsetClause(): void
    {
        $sql = $this->compile(select($this->users)->limit(10));
        $this->assertStringContainsString('LIMIT 10', $sql);
        $this->assertStringNotContainsString('OFFSET', $sql);
    }

    public function testSnakeCaseAliasesStillWork(): void
    {
        // 老代码不因改名而失效
        $this->assertSame(
            $this->compile(select($this->users)->orderBy($this->users->age->desc())),
            $this->compile(select($this->users)->order_by($this->users->age->desc()))
        );
        $this->assertSame(
            $this->compile(select($this->users->name)),
            $this->compile(select($this->users->name))
        );
        // outerjoin 与 outerJoin 大小写不敏感，同一个方法
        $this->assertSame(
            $this->compile(select($this->users)->outerJoin($this->addresses)),
            $this->compile(select($this->users)->outerjoin($this->addresses))
        );
    }

    public function testDeprecatedAliasesCoverDocumentedApi(): void
    {
        $aliases = [
            'select_from' => 'selectFrom', 'order_by' => 'orderBy', 'group_by' => 'groupBy',
            'filter_by' => 'filterBy', 'find_by_key' => 'findByKey', 'create_all' => 'createAll',
            'drop_all' => 'dropAll', 'bulk_insert' => 'bulkInsert', 'bulk_update' => 'bulkUpdate',
            'bulk_save' => 'bulkSave', 'bulk_remove' => 'bulkRemove',
            'execute_read' => 'executeRead', 'read_connection' => 'readConnection',
            'not_like' => 'notLike', 'is_null' => 'isNull', 'set_case' => 'setCase',
        ];
        $classes = [
            \Pbatis\Sql\Select::class, \Pbatis\Orm\Query::class, \Pbatis\Orm\Session::class,
            \Pbatis\Schema\MetaData::class, \Pbatis\Sql\ColumnRef::class, \Pbatis\Sql\Update::class,
        ];
        foreach ($aliases as $old => $new) {
            $found = false;
            foreach ($classes as $class) {
                if (method_exists($class, $old)) {
                    $found = true;
                    $this->assertTrue(method_exists($class, $new), "{$class} 缺少 {$new}()");
                    break;
                }
            }
            $this->assertTrue($found, "没有类提供 {$old}()");
        }
    }

    public function testLeftJoinAndItsAliasesProduceSameSql(): void
    {
        $sql = fn (string $method) => $this->compile(
            select($this->users->name, $this->addresses->city)
                ->selectFrom($this->users)
                ->$method($this->addresses, $this->addresses->user_id->eq($this->users->id))
        );

        $this->assertStringContainsString('LEFT JOIN "addresses"', $sql('leftJoin'));
        // 旧名仍可用：outerJoin 别名转发；outerjoin 靠 PHP 大小写不敏感命中
        $this->assertSame($sql('leftJoin'), $sql('outerJoin'));
        $this->assertSame($sql('leftJoin'), $sql('outerjoin'));
    }

    public function testLeftJoinKeepsUnmatchedLeftRows(): void
    {
        $this->seedUsers();
        $this->engine->execute(
            (new \Pbatis\Sql\Insert($this->addresses))->values([['user_id' => 1, 'city' => '深圳']])
        );

        $rows = $this->engine->execute(
            select($this->users->name, $this->addresses->city)
                ->selectFrom($this->users)
                ->leftJoin($this->addresses, $this->addresses->user_id->eq($this->users->id))
                ->orderBy($this->users->id)
        )->all();

        // 4 个用户都在，左表未匹配的 city 为 NULL
        $this->assertCount(4, $rows);
        $this->assertNotNull($rows[0]['city']);
        $this->assertNull($rows[1]['city']);
    }

    public function testBracketAccessReturnsColumnRef(): void
    {
        $this->assertInstanceOf(\Pbatis\Sql\ColumnRef::class, $this->users['name']);
        $this->assertSame($this->users->name->getName(), $this->users['name']->getName());
        $this->assertTrue(isset($this->users['name']));
        $this->assertFalse(isset($this->users['no_such_column']));
        $this->assertSame(
            $this->compile(select($this->users->name)),
            $this->compile(select($this->users['name']))
        );
    }

    public function testBracketWriteIsRejected(): void
    {
        $this->expectException(PbatisException::class);
        $this->users['name'] = 'x';
    }

    public function testColumnValidationOnlyAppliesToTablesWithColumnDefinitions(): void
    {
        // 登记了列定义的表：列不存在时立刻报错
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessageMatches('/没有列 "no_such_column"/');
        $this->users->no_such_column;
    }

    public function testAdHocTableWithoutColumnDefinitionsIsPermissive(): void
    {
        // 临时构造的表没有列元数据，无从校验 —— 不能拦
        $adhoc = new \Pbatis\Schema\Table('adhoc_items');
        $ref = $adhoc->whatever;
        $this->assertInstanceOf(\Pbatis\Sql\ColumnRef::class, $ref);
        $this->assertSame('whatever', $ref->getName());
        $this->assertSame('adhoc_items', $adhoc->getName());
    }

    public function testAllThreeAccessFormsAreEquivalent(): void
    {
        $arrow = $this->compile(select($this->users->name));
        $bracket = $this->compile(select($this->users['name']));
        $collection = $this->compile(select($this->users->c->name));
        $this->assertSame($arrow, $bracket);
        $this->assertSame($arrow, $collection);
    }
}
