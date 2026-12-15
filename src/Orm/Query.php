<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Schema\Table;
use Pbatis\Sql\Delete;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\Update;

/**
 * ORM 查询门面。
 *
 * <p>对应 PyBatis 的 {@code session.query(User).filter_by(...).one()}。</p>
 */
class Query
{
    /** @var SqlElement[] */
    private array $conditions = [];

    /** @var \Pbatis\Sql\OrderByElement[] */
    private array $orderBy = [];

    private ?int $limit = null;
    private ?int $offset = null;
    private bool $distinct = false;

    /** @var string[] 预加载的关系 */
    private array $eagerRelations = [];

    public function __construct(
        private Session $session,
        private string $entityClass,
    ) {
    }

    /** WHERE 条件（多次调用按 AND 追加）。 */
    public function where(SqlElement ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->conditions[] = $condition;
        }
        return $this;
    }

    /** 等值过滤：{@code filter_by(['name' => '张三'])}。 */
    /** @deprecated 用 {@see filterBy()} 代替。 */
    public function filter_by(mixed ...$args): self
    {
        return $this->filterBy(...$args);
    }

    public function filterBy(array $attributes): self
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        foreach ($attributes as $property => $value) {
            // 按属性名或列名都能定位（findColumn 两者都查）
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw PbatisException::mappingError(
                    '实体 ' . $this->entityClass . ' 没有列 ' . $property);
            }
            if ($value === null) {
                $this->conditions[] = $table->column($column->column)->isNull();
            } else {
                $this->conditions[] = $table->column($column->column)->eq($value);
            }
        }
        return $this;
    }

    /** 排序：{@code orderBy($table->id->desc())} 或字符串列名。 */
    /** @deprecated 用 {@see orderBy()} 代替。 */
    public function order_by(mixed ...$args): self
    {
        return $this->orderBy(...$args);
    }

    public function orderBy(mixed ...$expressions): self
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        foreach ($expressions as $expression) {
            if ($expression instanceof \Pbatis\Sql\OrderByElement) {
                $this->orderBy[] = $expression;
                continue;
            }
            if (is_string($expression)) {
                $pieces = preg_split('/\s+/', trim($expression)) ?: [];
                $column = $pieces[0] ?? '';
                $descending = isset($pieces[1]) && strtolower($pieces[1]) === 'desc';
                $ref = $table->column($column);
                $this->orderBy[] = $descending ? $ref->desc() : $ref->asc();
                continue;
            }
            if ($expression instanceof SqlElement) {
                $this->orderBy[] = new \Pbatis\Sql\OrderByElement($expression, true);
            }
        }
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;
        return $this;
    }

    /**
     * 预加载关系（消除 N+1）。
     *
     * <pre>{@code
     * $authors = $session->query(Author::class)->with('posts')->all();   // 2 次查询
     * }</pre>
     */
    public function with(string ...$relations): self
    {
        foreach ($relations as $relation) {
            $this->eagerRelations[] = $relation;
        }
        return $this;
    }

    /** 全部结果（实体列表）。 */
    public function all(): array
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $select = $this->build_select();
        foreach ($this->session->getInterceptors() as $interceptor) {
            $interceptor->before_query($this->session, $this->entityClass, $select);
        }
        $result = $this->session->executeCached($metadata, $select);
        foreach ($this->session->getInterceptors() as $interceptor) {
            $interceptor->after_query($this->session, $this->entityClass, $result);
        }
        $items = [];
        foreach ($result->all() as $row) {
            $items[] = $this->session->hydrate($metadata, $row);
        }
        foreach ($this->eagerRelations as $relation) {
            $this->session->loadRelationshipsBatch($items, $relation);
        }
        return $items;
    }

    /** 第一条（实体）。 */
    public function first(): ?object
    {
        $previousLimit = $this->limit;
        $this->limit = 1;
        $items = $this->all();
        $this->limit = $previousLimit;
        return $items[0] ?? null;
    }

    /** 唯一一条（多行时抛错）。 */
    public function one(): ?object
    {
        $items = $this->all();
        if (count($items) > 1) {
            throw PbatisException::mappingError(
                '期望一行，实际返回 ' . count($items) . ' 行');
        }
        return $items[0] ?? null;
    }

    /** 计数。 */
    public function count(): int
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        $select = $this->session->entitySelect($metadata)
            ->select(new \Pbatis\Sql\FunctionCall('COUNT', [new \Pbatis\Sql\ColumnRef(null, '*')]));
        foreach ($this->conditions as $condition) {
            $select->where($condition);
        }
        $softDelete = $this->session->softDeleteCondition($metadata, $table);
        if ($softDelete !== null) {
            $select->where($softDelete);
        }
        $tenant = $this->session->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $select->where($tenant);
        }
        $result = $this->session->executeRead($select);
        $value = $result->scalar();
        return $value === null ? 0 : (int) $value;
    }

    /** 批量删除（启用逻辑删除时改为置位标记列）。 */
    public function delete(): int
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        $tenant = $this->session->tenantCondition($metadata, $table);
        if ($metadata->softDeleteColumn !== null) {
            $update = new Update($table);
            $update->set(
                $metadata->softDeleteColumn->column,
                $metadata->softDeleteColumn->type->convert($metadata->softDeleteValue)
            );
            foreach ($this->conditions as $condition) {
                $update->where($condition);
            }
            if ($tenant !== null) {
                $update->where($tenant);
            }
            return $this->session->execute($update)->rowCount();
        }
        $delete = new Delete($table);
        foreach ($this->conditions as $condition) {
            $delete->where($condition);
        }
        if ($tenant !== null) {
            $delete->where($tenant);
        }
        return $this->session->execute($delete)->rowCount();
    }

    /** 批量更新。 */
    public function update(array $values): int
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        $update = new Update($table);
        foreach ($values as $property => $value) {
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw PbatisException::mappingError(
                    '实体 ' . $this->entityClass . ' 没有列 ' . $property);
            }
            $update->set($column->column, $value === null ? null : $column->type->convert($value));
        }
        foreach ($this->conditions as $condition) {
            $update->where($condition);
        }
        $softDelete = $this->session->softDeleteCondition($metadata, $table);
        if ($softDelete !== null) {
            $update->where($softDelete);
        }
        $tenant = $this->session->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $update->where($tenant);
        }
        return $this->session->execute($update)->rowCount();
    }

    /** 构造 SELECT。 */
    private function build_select(): Select
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        $table = $this->session->tableOf($metadata);
        $select = $this->session->entitySelect($metadata);
        if ($this->distinct) {
            $select->distinct();
        }
        foreach ($this->conditions as $condition) {
            $select->where($condition);
        }
        $softDelete = $this->session->softDeleteCondition($metadata, $table);
        if ($softDelete !== null) {
            $select->where($softDelete);
        }
        $tenant = $this->session->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $select->where($tenant);
        }
        foreach ($this->orderBy as $order) {
            $select->orderBy($order);
        }
        if ($this->limit !== null) {
            $select->limit($this->limit);
        }
        if ($this->offset !== null) {
            $select->offset($this->offset);
        }
        return $select;
    }

    /** 实体表（查询内部使用）。 */
    public function table(): Table
    {
        $metadata = $this->session->getRegistry()->metadataFor($this->entityClass);
        return $this->session->tableOf($metadata);
    }
}
