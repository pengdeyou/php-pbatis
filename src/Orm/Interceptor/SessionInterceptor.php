<?php

declare(strict_types=1);

namespace Pbatis\Orm\Interceptor;

use Pbatis\Orm\Session;
use Pbatis\Result;
use Pbatis\Sql\SqlElement;

/**
 * 会话拦截器：钩住实体的读写生命周期。
 *
 * <p>实现 {@see AbstractSessionInterceptor} 覆写需要的方法即可。</p>
 */
interface SessionInterceptor
{
    /** 插入前（可修改实体属性）。 */
    public function before_insert(Session $session, object $entity): void;

    /** 插入后（主键已回填）。 */
    public function after_insert(Session $session, object $entity): void;

    /** 更新前（可修改实体属性）。 */
    public function before_update(Session $session, object $entity): void;

    /** 更新后。 */
    public function after_update(Session $session, object $entity): void;

    /** 删除前。 */
    public function before_delete(Session $session, object $entity): void;

    /** 删除后。 */
    public function after_delete(Session $session, object $entity): void;

    /** 查询前（可改写语句）。 */
    public function before_query(Session $session, string $entityClass, SqlElement $statement): void;

    /** 查询后。 */
    public function after_query(Session $session, string $entityClass, Result $result): void;
}
