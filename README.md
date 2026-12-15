# pbatis

[![CI](https://github.com/pengdeyou/php-pbatis/actions/workflows/tests.yml/badge.svg)](https://github.com/pengdeyou/php-pbatis/actions/workflows/tests.yml)
[![Packagist](https://img.shields.io/packagist/v/pbatis/pbatis.svg)](https://packagist.org/packages/pbatis/pbatis)
[![Gitee](https://gitee.com/phpbatis/pbatis/raw/master/README.md?giteeplugin=1)](https://gitee.com/phpbatis/pbatis)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

**pbatis —— PHP 通用 ORM。** 参考 [PyBatis](https://github.com/scitix/pbatis)（Python 版）的架构与用法设计，提供 Schema 元数据、SQL 表达式语言、方言编译、连接池与声明式 ORM。

> PHP 8.1+ ｜ 仅依赖 `ext-pdo` ｜ 支持 SQLite / MySQL / PostgreSQL / Oracle / SQL Server

---

## 目录

- [安装](#安装)
- [快速开始](#快速开始)
- [核心概念](#核心概念)
- [SQL 表达式语言（Core）](#sql-表达式语言core)
- [查询条件与过滤](#查询条件与过滤)
- [联表查询](#联表查询)
- [高级 SQL（窗口 / 透视 / 递归 CTE）](#高级-sql窗口--透视--递归-cte)
- [ORM 关系映射](#orm-关系映射)
- [ORM 高级能力（复合主键 / 乐观锁 / 逻辑删除 / 多租户 / 审计）](#orm-高级能力复合主键--乐观锁--逻辑删除--多租户--审计)
- [继承映射（JOINED / SINGLE_TABLE）](#继承映射joined--single_table)
- [Session 与生命周期](#session-与生命周期)
- [批量持久化](#批量持久化)
- [二级缓存](#二级缓存)
- [读写分离](#读写分离)
- [存储过程与函数](#存储过程与函数)
- [水平分片](#水平分片)
- [版本化迁移](#版本化迁移)
- [查询 API](#查询-api)
- [数据库方言](#数据库方言)
- [扩展：雪花 ID](#扩展雪花-id)
- [事件系统（引擎 / 连接池钩子）](#事件系统引擎--连接池钩子)
- [与 PyBatis 用法对照](#与-pybatis-用法对照)
- [测试](#测试)
- [许可](#许可)

---

## 安装

```bash
composer require pbatis/pbatis
```

按需启用 PDO 驱动：

```bash
# PHP 8.1+ 已内置 pdo_sqlite、pdo_mysql、pdo_pgsql
# 其余驱动需自行安装：
#   pdo_sqlsrv  → SQL Server
#   pdo_oci     → Oracle
```

本地开发：

```bash
composer install
composer test        # 或 vendor/bin/phpunit
```

---

## 快速开始

```php
<?php
require 'vendor/autoload.php';

use Pbatis\Schema\{MetaData, Table, Column};
use Pbatis\Types\{IntegerType, StringType};
use function Pbatis\{create_engine, select, insert};

// 1. 定义表结构（Schema）
$metadata = new MetaData();
$users = new Table('users', $metadata,
    Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
    Column::make('name', new StringType(50), ['nullable' => false]),
    Column::make('email', new StringType(120)),
);

// 2. 创建引擎（连接池 + 方言）
$engine = create_engine('sqlite:///:memory:');

// 3. 建表（幂等：表 / 索引已存在会跳过，可反复执行）
$metadata->createAll($engine);

// 4. 写入
$engine->begin(function ($conn) use ($users) {
    $conn->execute(insert($users)->values(['name' => '张三', 'email' => 'a@example.com']));
    $conn->execute(insert($users)->values(['name' => '李四', 'email' => 'b@example.com']));
});

// 5. 查询
$conn = $engine->connect();
foreach ($conn->execute(select($users)->where($users->name->eq('张三')))->objects() as $row) {
    echo $row->id, ' ', $row->name, PHP_EOL;
}
$conn->close();
```

---

## 核心概念

### Engine —— 数据库引擎

```php
$engine = create_engine('sqlite:///:memory:');
$engine = create_engine('sqlite:///data/app.db');
$engine = create_engine('mysql://user:password@localhost:3306/mydb?charset=utf8mb4');
$engine = create_engine('postgres://user:password@localhost:5432/mydb');
$engine = create_engine('oracle://user:password@localhost:1521/mydb');
$engine = create_engine('mssql://sa:password@localhost:1433/mydb');

// 通用参数
$engine = create_engine('mysql://root@localhost/mydb', [
    'echo' => true,             // 打印 SQL 与参数
    'pool_size' => 5,           // 最大连接数（默认 8）
    'min_idle' => 1,            // 最小空闲连接（预留）
    'borrow_timeout' => 30.0,   // 借出超时秒数，池耗尽时抛异常
    'idle_timeout' => 60.0,     // 空闲连接回收秒数（0=不回收）
    'max_lifetime' => 3600.0,   // 连接最大存活秒数（0=不限制）
    'validate_on_borrow' => true, // 借出前健康检查（SELECT 1）
]);
```

`Engine` 内置真正的连接池：`connect()` 从池中借出，`close()` 归还（幂等），`dispose()` 关闭全部。池耗尽时按 `borrow_timeout` 等待，超时抛异常；归还时自动回滚未提交事务；损坏连接可用 `Connection::discard()` 丢弃而不归还。运行统计用 `$engine->poolStats()`（mode / active / idle / created / borrowed / returned / discarded / timeouts）。

> **内存 SQLite**（`sqlite:///:memory:`）自动使用「共享单连接」模式——多个 PDO 等于多个互不可见的库，因此强制共用同一连接、借出不阻塞；文件型 / MySQL / PostgreSQL 走标准池模式。池为单进程同步语义，协程并行（如 Swoole）建议每个协程独立 Engine。

### Connection —— 数据库连接

```php
// 事务上下文：回调结束自动提交，异常自动回滚
$engine->begin(function ($conn) {
    $conn->execute(insert($users)->values(['name' => '王五']));
});

// 手动事务
$conn = $engine->connect();
$conn->begin();
$conn->execute(insert($users)->values(['name' => '赵六']));
$conn->commit();     // 或 $conn->rollback();
$conn->close();
```

### Schema —— 表与列定义

```php
use Pbatis\Schema\{MetaData, Table, Column, ForeignKey, Index, UniqueConstraint, CheckConstraint};

$metadata = new MetaData();

$products = new Table('products', $metadata,
    Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
    Column::make('sku', new StringType(32), ['unique' => true, 'nullable' => false]),
    Column::make('name', new StringType(200), ['nullable' => false]),
    Column::make('price', new NumericType(10, 2), ['default' => 0]),
    Column::make('active', new BooleanType(), ['default' => true]),
);

$accounts = new Table('accounts', $metadata,
    Column::make('id', new IntegerType(), ['primary_key' => true]),
    Column::make('email', new StringType(120)),
    Column::make('age', new IntegerType()),
);
$accounts->addUniqueConstraint(new UniqueConstraint(['email'], 'uq_accounts_email'));
$accounts->addCheckConstraint(new CheckConstraint('age >= 0', 'ck_accounts_age'));
$accounts->addIndex(Index::of('ix_accounts_email', ['email']));

// 复合主键
$orderItems = new Table('order_items', $metadata,
    Column::make('order_id', new IntegerType(), ['primary_key' => true]),
    Column::make('line_no', new IntegerType(), ['primary_key' => true]),
);
```

> `Table` 构造时自动登记到 `MetaData`，与 PyBatis 行为一致。

**列的访问方式**：列可以直接挂在表对象上。

```php
$products->name          // 列引用（推荐）
$products['name']        // 等价写法，数组语法
$products->c->name       // 等价写法，保留以对齐 PyBatis 的 users.c.name
$products->name->eq('手机')   // 直接参与条件拼装
```

三种写法都支持，**刻意保留的一处差异**：

| 写法 | 列不存在时 |
| --- | --- |
| `$products->name` | 表**登记了列定义**时立刻抛异常（`表 products 没有列 "name"`），拼错列名当场暴露 |
| `$products['name']` | 同上 |
| `$products->c->name` | 不校验，照样返回列引用 |

> 临时构造、没登记列定义的表（`new Table('some_table')`）不做校验 —— 没有元数据可校验，
> 此时三种写法行为一致。

> PHP 的 `.` 是**字符串拼接运算符**而不是属性访问（Python 的 `users.name` 在 PHP 里会被解析成
> `$users . name`），所以对象上的列只能用 `->` 或 `[]` 两种写法。

> 表自身的属性已改为取值器，避免遮蔽同名列：
> `$products->getName()`（表名）、`$products->getAlias()`（别名）、`$products->getMetadata()`（元数据）。
> 访问不存在的列会直接抛出 `PbatisException`（`表 products 没有列 "xxx"`），而不是等到 SQL 执行才报错。

### 数据类型速查

| 类别 | 类型 | 适用场景 |
| --- | --- | --- |
| 整数 | `IntegerType` / `BigIntegerType` / `SmallIntegerType` | 主键、外键、计数 |
| 字符串 | `StringType(length)` / `TextType` | 短 / 长文本 |
| 浮点 | `FloatType` / `DoubleType` / `NumericType(p, s)` | 金额用 `NumericType` |
| 日期时间 | `DateType` / `TimeType` / `DateTimeType` | 时间戳 |
| 布尔 | `BooleanType` | 真假标志位 |
| JSON | `JsonType` | 文档型字段 |
| 二进制 | `LargeBinaryType` | 字节流、BLOB |
| 枚举 | `EnumType(SomeEnum::class)` | 有限集合 |

---

## SQL 表达式语言（Core）

### 增（INSERT）

```php
use function Pbatis\insert;

// 单行
$result = $conn->execute(insert($users)->values(['name' => '张三', 'email' => 'a@example.com']));
echo $result->lastInsertId();

// 多行批量
$conn->execute(insert($users)->values([
    ['name' => '李四', 'email' => 'b@example.com'],
    ['name' => '王五', 'email' => 'c@example.com'],
]));

// INSERT ... SELECT
$conn->execute(insert($archived)->select(
    select($users)->where($users->active->eq(false))
));

// UPSERT（PostgreSQL / SQLite：ON CONFLICT；MySQL：ON DUPLICATE KEY）
$stmt = insert($users)->values(['id' => 1, 'name' => '冲突']);
$stmt->onConflictDoUpdate(['id'], ['name']);
$conn->execute($stmt);

// RETURNING
$stmt = insert($users)->values(['name' => '回写'])->returning($users->id);
```

### 删（DELETE）

```php
use function Pbatis\delete;

$conn->execute(delete($users)->where($users->id->eq(5)));
$conn->execute(
    delete($users)
        ->where($users->active->eq(false))
        ->where($users->createdAt->lt('2020-01-01'))
);
```

### 改（UPDATE）

```php
use function Pbatis\update;

$conn->execute(
    update($users)
        ->where($users->id->eq(1))
        ->values(['name' => '张三丰'])
);

$conn->execute(
    update($users)
        ->where($users->email->eq('old@example.com'))
        ->values(['name' => '新名', 'active' => false])
);
```

> **DML 安全护栏**：没有 `WHERE` 的 `UPDATE` / `DELETE` 会被直接拒绝，避免误操作全表。

### 查（SELECT）

```php
use function Pbatis\select;

$stmt = select($users)->where($users->active->eq(true));
$stmt = select($users)->orderBy($users->createdAt->desc(), $users->id->asc());
$stmt = select($users)->limit(10, 20);   // 等价于 limit(10)->offset(20)
$stmt = select($users->city)->distinct();
$stmt = select($users)->groupBy($users->city)->having($users->id->count()->gt(5));

// 子查询
$sub = select(func('max', $orders->total));
$stmt = select($orders)->where($orders->total->eq($sub));

// UNION / CTE
$stmt = select($users->email)->union(select($addresses->email));
$stmt = select($users)->cte('recent', $recentQuery);
```

> **PHP 适配**：PHP 不支持运算符重载，因此比较运算使用显式方法
> （`->eq()` / `->gt()` / `->like()` …），详见[与 PyBatis 用法对照](#与-pybatis-用法对照)。

**FROM 的确定规则**

| 写法 | FROM | 说明 |
| --- | --- | --- |
| `select($users)` | `users` | 选该表全部列，自动补 FROM |
| `select($users->name)` | `users` | 列都来自同一张表时自动推断 FROM |
| `select($users->name, $addresses->city)` | 不推断 | 跨表来源，必须显式 `select_from()` |
| `select($users->name)->selectFrom($users)` | `users` | 显式指定；与自动推断重复时会去重，不会变成 `FROM users, users` |
| `select($users->name)->selectFrom($sub)` | `$sub` | 子查询做 FROM |

---

## 查询条件与过滤

| 类别 | 用法 |
| --- | --- |
| 比较 | `->eq(5)` `->ne(5)` `->gt(5)` `->ge(5)` `->lt(5)` `->le(5)` |
| 模糊 | `->like('%x%')` `->contains('x')` `->startsWith('x')` `->endsWith('x')` |
| 集合 | `->in([1,2,3])` `->notIn([1])` `->in($subQuery)` |
| 区间 | `->between(1, 10)` `->notBetween(1, 10)` |
| 空值 | `->isNull()` `->isNotNull()` |
| 逻辑 | `ClauseList::of($a)->and($b)` / `->or($b)`；`not_($clause)` |
| 聚合 | `->count()` `->sum()` `->avg()` `->min()` `->max()` |
| 排序 | `->asc()` `->desc()` |

```php
// AND / OR 组合
use function Pbatis\{and_, or_, not_};

$stmt = select($users)->where(
    ClauseList::of($users->age->ge(18))
        ->and($users->active->eq(true))
);

$stmt = select($users)->where(
    ClauseList::of($users->city->eq('深圳'))
        ->or($users->city->eq('广州'))
);

$stmt = select($users)->where(not_($users->name->eq('张三')));
```

---

## 联表查询

```php
// INNER JOIN
$stmt = select($users->name, $addresses->city)
    ->selectFrom($users)
    ->join($addresses, $addresses->user_id->eq($users->id));

// LEFT OUTER JOIN（左表行匹配不上时保留，右表列补 NULL）
$stmt = select($users->name, $addresses->city)
    ->selectFrom($users)
    ->leftJoin($addresses, $addresses->user_id->eq($users->id));

// RIGHT / FULL / CROSS 等其它类型
$stmt = select($users->name)
    ->selectFrom($users)
    ->joinAs('right outer', $addresses, $addresses->user_id->eq($users->id));

// 多表链式 JOIN
$stmt = select($orders)
    ->join($users, $users->id->eq($orders->user_id))
    ->join($addresses, $addresses->user_id->eq($users->id));

// 自连接
$managers = $employees->alias('managers');
$stmt = select($employees->name->label('emp'), $managers->name->label('mgr'))
    ->join($managers, $managers->id->eq($employees->manager_id));
```

---

## 高级 SQL（窗口 / 透视 / 递归 CTE）

### 窗口函数

`$列->rowNumber() / rank() / dense_rank() / lag() / lead() / ntile() / first_value() / last_value()` 返回函数调用，用 `->over(Window)` 附加窗口定义；聚合函数同样支持。

```php
use Pbatis\Sql\Window;

$window = Window::of()
    ->partitionBy($sales->dept)
    ->orderBy($sales->amount->desc())
    ->frame('ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW');

$stmt = select(
    $sales->dept,
    $sales->amount->sum()->over($window)->label('running_total'),
    $sales->id->rowNumber()->over(Window::of()->orderBy($sales->amount->desc()))->label('rn'),
)->selectFrom($sales);
```

### PIVOT / UNPIVOT（可移植写法）

不使用各数据库私有的 `PIVOT` 语法，而是渲染为 `AGG(CASE WHEN ... THEN ... END)` 与 `UNION ALL`，全部取值走绑定参数，8 种方言通用。

```php
// 按 year 透视 amount：每个分类生成一列
$stmt = select($sales->dept)
    ->selectFrom($sales)
    ->groupBy($sales->dept)
    ->pivot($sales->amount, [2024, 2025], 'SUM', $sales->year);

// 把 q1 / q2 两列展开为 (metric, val) 行
$stmt = select($wide->label)
    ->selectFrom($wide)
    ->unpivot([$wide->label], [$wide->q1, $wide->q2], 'metric', 'val');
```

> 未命中的分类取值为 `NULL`（与原生 PIVOT 一致），需要 0 值时自行 `coalesce()`。UNPIVOT 的待展开列必须类型一致。

### 递归 CTE

```php
$tree = select_from($employees)->cteRecursive('emp_tree', $anchor->unionAll($recursive));
```

内部统一使用 `WITH RECURSIVE`，递归体中的 `UNION ALL` 会完整保留。

### 批量 UPDATE（CASE WHEN）

一条 SQL 给不同行写不同值，条件与取值均走绑定参数：

```php
update($orders)->setCase('status', [
    [$orders->amount->gt(1000), 'big'],
    [$orders->amount->gt(500), 'mid'],
], 'small')->where($orders->year->eq(2024));
```

---

## ORM 关系映射

PHP 用**原生属性（Attribute）**代替 Python 装饰器，语义与 PyBatis 一一对应。

### 一对多（One-to-Many）

```php
use Pbatis\Orm\Attribute\{Entity, Table, Column, Id, ManyToOne, OneToMany};
use Pbatis\Orm\Model;

#[Entity]
#[Table('authors')]
class Author extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 80)]
    public string $name = '';

    #[OneToMany(Post::class, mappedBy: 'author', cascade: true, orderBy: 'id')]
    public array $posts = [];
}

#[Entity]
#[Table('posts')]
class Post extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 200)]
    public string $title = '';

    #[Column('author_id')]
    public ?int $authorId = null;

    #[ManyToOne(Author::class, foreignKey: 'author_id')]
    public ?Author $author = null;
}

// 写入：级联保存子对象，外键自动同步
$author = new Author();
$author->name = '莫言';
$post = new Post();
$post->title = '蛙';
$author->posts = [$post];

$session->add($author);
$session->commit();      // author.id / post.id 自动回填，post.author_id 自动写入

// 读取：关系默认懒加载
$author = $session->get(Author::class, 1);
foreach ($author->posts as $post) {     // 首次访问时才发查询
    echo $post->title, PHP_EOL;
}
```

### 多对多（Many-to-Many）

```php
#[Entity]
#[Table('students')]
class Student extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[ManyToMany(Course::class, 'student_course', 'student_id', 'course_id')]
    public array $courses = [];
}
```

写入时会自动向中间表 `student_course` 插入关联行。

### 属性对照

| PyBatis | pbatis（PHP Attribute） |
| --- | --- |
| `class User(Base)` | `class User extends Model` + `#[Entity]` |
| `__tablename__ = "users"` | `#[Table('users')]` |
| `id: Mapped[int] = mapped_column(Integer, primary_key=True)` | `#[Id] #[Column('id', autoincrement: true)] public ?int $id = null;` |
| `relationship("Book", back_populates="author", uselist=False)` | `#[ManyToOne(Book::class, foreignKey: 'author_id')]` |
| `relationship("Book", back_populates="author")`（集合） | `#[OneToMany(Book::class, mappedBy: 'author', cascade: true)] public array $books = [];` |
| `cascade="all, delete-orphan"` | `cascade: true` / `cascadeDelete: true` |
| `Column("name", String(50))` | `#[Column('name', length: 50)]` |

---

## ORM 高级能力（复合主键 / 乐观锁 / 逻辑删除 / 多租户 / 审计）

### 复合主键

多个 `#[Id]` 属性组成复合主键；写操作时 WHERE 自动带全部主键列，查询用 `find_by_key()`：

```php
#[Entity]
#[Table('order_lines')]
class OrderLine extends Model
{
    #[Id] #[Column('order_id')] public ?int $orderId = null;
    #[Id] #[Column('sku', length: 30)] public ?string $sku = null;
    #[Column('qty')] public ?int $qty = null;
}

$line = $session->findByKey(OrderLine::class, ['order_id' => 1, 'sku' => 'A-1']);
```

> 关联关系（一对一 / 一对多 / 多对多）依赖单列外键唯一指向目标，不支持复合主键。

### 乐观锁

`#[Version]` 标记整数版本列。插入时初始化为 `initial`（默认 1）；更新时自动追加 `WHERE version = 旧值` 并把版本号 +1，影响行数为 0 抛 `OptimisticLockException`：

```php
#[Version(initial: 1)]
#[Column('version')]
public ?int $version = null;
```

### 逻辑删除

`#[SoftDelete]` 标记删除标记列。`delete()` 与 `Query::delete()` 自动改为置位，`get()` / `find_by_key()` / `Query` 全部查询自动附加存活条件；`restore()` 恢复：

```php
#[SoftDelete(deletedValue: true, activeValue: false)]
#[Column('deleted')]
public ?bool $deleted = false;

$session->delete($item);       // UPDATE deleted = true，物理行保留
$session->restore($item);      // UPDATE deleted = false
```

### 多租户

`#[TenantId]` 标记租户列。插入时自动取 `TenantContext`；读写自动附加租户条件；未设置上下文时访问租户实体直接抛错，避免跨租户泄漏。

```php
use Pbatis\Orm\Tenant\TenantContext;

#[TenantId]
#[Column('tenant_id')]
public ?int $tenantId = null;

TenantContext::call(42, function () use ($session) {
    $rows = $session->query(Order::class)->all();   // 自动带 tenant_id = 42
});
```

### 审计字段

`#[CreatedAt]` 插入时填充；`#[UpdatedAt]` 插入与更新时自动刷新。列类型固定为 DATETIME；属性可声明为 `?string`（`Y-m-d H:i:s`）或 `?\DateTimeInterface`。

### 拦截器

实现 `AbstractSessionInterceptor` 覆写关心的钩子，通过工厂注册，也可用 `$session->addInterceptor()` 追加：

```php
class AuditLog extends AbstractSessionInterceptor
{
    public function beforeUpdate(Session $session, object $entity): void { /* ... */ }
}

$factory = SessionFactory::builder()
    ->engine($engine)
    ->interceptor(new AuditLog())
    ->build();
```

钩子：`before_insert` / `after_insert` / `before_update` / `after_update` / `before_delete` / `after_delete` / `before_query` / `after_query`。

---

## 继承映射（JOINED / SINGLE_TABLE）

### JOINED（每类一张表）

根实体标注 `#[Inheritance('JOINED')]` 与鉴别器列，子类各自一张表、只存自有列，主键复用根表：

```php
#[Entity]
#[Table('employees')]
#[Inheritance('JOINED')]
#[DiscriminatorColumn('dtype')]
class Employee extends Model {
    #[Id] #[Column('id', autoincrement: true)] public ?int $id = null;
    #[Column('name')] public ?string $name = null;
}

#[Entity]
#[Table('managers')]
#[DiscriminatorValue('manager')]
class Manager extends Employee {
    #[Column('bonus')] public ?int $bonus = null;
}
```

- `createAll()` 自动建根表（含鉴别器列）与各子表（主键为指向根表的外键）。
- `createAll()` **幂等**：表或索引已存在就跳过，可反复执行；只负责建表，**不会修改已有表结构**（加列 / 改类型请用 ALTER）；`createAll($engine, force: true)` 可无视存在性检查强制重建。
- 插入按「根表 → 子表」顺序，自增主键在根表生成后回填子表；删除按反序执行。
- 更新按列所属物理表分组，只 UPDATE 变化列所在的表。
- 查询子类自动 JOIN 根表并按鉴别器过滤，兄弟子类行不会混入。
- 查询根类时按鉴别器值 hydrate 为具体子类（多态），JOINED 子类自动补查自有列。

### SINGLE_TABLE（单表 + 鉴别器）

子类共用根表、不建新表，自有列合并进根表：

```php
#[Entity]
#[Table('payments')]
#[Inheritance('SINGLE_TABLE')]
#[DiscriminatorColumn('ptype')]
class Payment extends Model { /* ... */ }

#[Entity]
#[DiscriminatorValue('credit')]
class CreditPayment extends Payment {
    #[Column('card_no')] public ?string $cardNo = null;
}
```

> 鉴别器取值可用 `#[DiscriminatorValue('...')]` 显式指定，未标注时默认取类名短名。

---

## Session 与生命周期

```php
use Pbatis\Orm\SessionFactory;

$factory = SessionFactory::builder()->engine($engine)->build();
$factory->createAll();               // 按实体元数据建表

$session = $factory->openSession();

$session->add($user);                 // 入队（Unit of Work）
$session->flush();                    // 立即写库，不提交
$session->commit();                   // 写库 + 提交事务
$session->rollback();                 // 放弃待写变更
$session->close();
```

- **一级缓存**：同一会话内 `get()` 命中缓存返回同一实例；改属性后 `commit()` 只 UPDATE 变化的列。
- **脏检查**：`add()` 与查询加载的实体都进入受管状态，后续修改在 `flush()` 时与快照对比。
- **级联**：`cascade: true` 的关系在 `add()` 时一并持久化；多对多会自动写中间表。

---

## 批量持久化

把多行合并成少量 SQL 执行，避免逐条往返。实测比逐条 `add()+commit()` 快 **89～494 倍**。

```php
// 批量插入：同列集合的行合并成一条多值 INSERT
$session->bulkInsert(User::class, [
    ['name' => '张三', 'email' => 'a@example.com'],
    ['name' => '李四', 'email' => 'b@example.com'],
]);

// 批量插入并回填自增主键（与入参同序）
$ids = $session->bulkInsertWithIds(User::class, [
    ['name' => '张三'],
    ['name' => '李四'],
]);

// 批量更新：按主键定位，多行合并成一条 CASE WHEN UPDATE
$session->bulkUpdate(User::class, [
    ['id' => 1, 'name' => '王五'],
    ['id' => 2, 'name' => '赵六'],
]);
```

**实体级批量**（直接操作 ORM 实体，自动补齐托管列并回填主键）：

```php
// 批量保存：有主键的走批量更新，无主键的走批量插入
$session->bulkSave([$existing, new User(['name' => '张三'])]);

// 批量保存并返回各实体主键（与入参同序）
$ids = $session->bulkSaveAndGetIds([$a, $b]);

// 批量删除
$session->bulkRemove([$a, $b]);
```

**行为说明**

| 项 | 规则 |
| --- | --- |
| 分组 | 按「列集合」分组：列集合不同的行无法合并，会拆成多条 SQL |
| 参数上限 | 单条语句最多 900 个绑定参数，超出自动拆批 |
| 主键回填 | PostgreSQL / SQLite / Oracle 用 `RETURNING` 精确取回；MySQL 按自增顺序推算 |
| 托管列 | 自动补齐租户列、版本初值、审计时间；`SINGLE_TABLE` 继承自动写鉴别器值 |
| 逻辑删除 | 批量更新不会直接改写逻辑删除标记列 |
| 复合主键 | `IN` 无法定位复合主键，批量更新自动退化为逐行执行 |
| 实体级删除 | 复合主键 / JOINED 继承退化为逐条；启用逻辑删除时改为批量置位标记列 |

> 批量操作**不进 Unit of Work**，直接写库；需要原子性请自行包事务。

---

## 二级缓存

会话内的一级缓存只覆盖单个 Session；挂载二级缓存后，跨会话的查询结果也能复用。

```php
use Pbatis\Cache\ArrayCache;

// 方式一：构造时开启
$engine = new Engine('sqlite:///:memory:', ['cache' => ['max_entries' => 2000, 'ttl' => 60]]);

// 方式二：运行时挂载
$engine->setCache(new ArrayCache(maxEntries: 2000, defaultTtl: 60));
```

**行为说明**

| 项 | 规则 |
| --- | --- |
| 缓存内容 | 缓存**原始行**而非实体对象；命中后重新组装实体，跨会话不共享可变对象 |
| 缓存范围 | `get()` / `find_by_key()` 按主键缓存，`query()->all()` 按「SQL + 参数」缓存 |
| 失效 | 任何写操作（`flush()`、批量更新删除、批量持久化、原生 SQL）按**物理表整表失效** |
| 键隔离 | 缓存键包含**实体类型**与**租户 ID**，单表继承与多租户不会串数据 |
| 事务 | 事务内不读也不写缓存，避免未提交的中间状态外泄 |
| 不缓存 | JOINED 继承（跨多表，失效边界复杂）；单次结果超过 1000 行 |

**接 Redis（跨进程共享，FPM 部署必备）**

```php
use Pbatis\Cache\RedisCache;

// 依赖 phpredis 扩展（ext-redis）
$cache = RedisCache::fromUrl('redis://127.0.0.1:6379', prefix: 'pbatis', defaultTtl: 60);
$engine->setCache($cache);

// 也可构造参数方式
$engine = new Engine('mysql://...', ['cache' => $cache]);
```

键规则 `{prefix}:{namespace}:{key}`；失效时按前缀用 SCAN 扫描删除（Redis 不支持按前缀批量删）。
序列化走 `CacheSerializer` SPI：默认 `JsonSerializer`（可读、跨语言，DateTime 带类型标记还原），
需要无损保存任意 PHP 值时换 `PhpSerializer`。

外部缓存（Redis / Memcached）只需实现 `Pbatis\Cache\CacheInterface`：

```php
final class RedisCache implements \Pbatis\Cache\CacheInterface
{
    public function get(string $namespace, string $key, mixed $default = null): mixed { /* ... */ }
    public function set(string $namespace, string $key, mixed $value, ?int $ttl = null): void { /* ... */ }
    public function delete(string $namespace, string $key): void { /* ... */ }
    public function clear(?string $namespace = null): void { /* ... */ }
    public function getStats(): array { /* ... */ }
}
```

---

## 读写分离

配置从库后，写操作与事务走主库，事务外的读走从库。

```php
// 单从库
$engine = new Engine('mysql://user:pass@master:3306/db', [
    'replica' => 'mysql://user:pass@slave:3306/db',
]);

// 多从库（轮询）
$engine = new Engine('mysql://user:pass@master:3306/db', [
    'replica' => [
        'mysql://user:pass@slave1:3306/db',
        'mysql://user:pass@slave2:3306/db',
    ],
]);

// 写后保护窗口：写入后 500ms 内的读强制走主库（避免主从延迟读不到刚写的数据）
$engine = new Engine('mysql://user:pass@master:3306/db', [
    'replica' => 'mysql://user:pass@slave:3306/db',
    'master_read_window_ms' => 500,
]);
```

**路由规则**

| 操作 | 走向 |
| --- | --- |
| 写（`add` / `commit` / `update` / `delete` / 批量写入 / 原生 SQL） | 主库 |
| 事务内的读 | 主库（事务只存在于主库） |
| 事务外的读（`get` / `query` / 关系懒加载 / `count`） | 从库（按连接池轮询） |
| `refresh()` | 主库（语义是重读最新已提交数据） |
| 写后保护窗口内的读 | 主库 |

**约束与降级**

- 主从库**必须同构**（方言一致），否则启动即报错。
- 从库不可用（连接失败 / 池耗尽）时**自动降级到主库**，不抛错。
- 从库连接是只读的，执行写操作会抛异常。
- 主从延迟是固有代价：刚写完立刻从从库读可能读不到，用 `master_read_window_ms` 缓解。

---

## 存储过程与函数

支持三种调用形态：存储过程、标量函数、表函数。

```php
use Pbatis\Sql\ProcedureParam;
use Pbatis\Types\IntegerType;

// 存储过程（走主库，可参与事务）
$engine->callProcedure('add_order', [1, '张三']);

// 标量函数：返回值
$total = $engine->callFunction('calc_total', [1]);

// 表函数：返回结果集
$rows = $engine->callTableFunction('list_items', [1])->all();

// Session 侧同款 API（复用会话连接，可参与当前事务）
$session->callProcedure('add_order', [1, '张三']);
```

**参数类型**

参数默认按 PHP 值推断（`int` → INTEGER、`float` → DOUBLE PRECISION、`string` → TEXT、`bool` → BOOLEAN、`DateTime` → TIMESTAMP）。数据库签名严格或存在重载时，用 `ProcedureParam` 显式指定：

```php
$engine->callFunction('calc', [new ProcedureParam(10, new IntegerType())]);
```

**方言差异**

| 方言 | 存储过程 | 标量函数 | 表函数 | 参数 CAST |
| --- | --- | --- | --- | --- |
| MySQL | `CALL sp(?)` | `SELECT fn(?)` | 不支持 | 否 |
| PostgreSQL | `CALL sp(?)` | `SELECT fn(?)` | `SELECT * FROM fn(?)` | **是** |
| Oracle | `BEGIN sp(?); END;` | `SELECT fn(?) FROM dual` | `SELECT * FROM TABLE(fn(?))` | **是** |
| SQL Server | `EXEC sp ?` | `SELECT fn(?)` | `SELECT * FROM fn(?)` | 否 |
| SQLite | 不支持 | `SELECT fn(?)` | 不支持 | 否 |

PostgreSQL / Oracle 对未定型参数按字符推断，函数重载时会「选错签名」，
因此这两个库自动渲染成 `CAST(? AS 类型)`。

**限制**

- PDO 没有 `CallableStatement`，**无法读取 OUT / INOUT 参数**；存储过程的输出请用返回值或结果集表达。
- 存储过程一律走主库（可能有副作用，绝不能落到从库）。
- SQLite 没有存储过程，只有注册到 PDO 上的自定义函数。

---

## 水平分片

把数据按分片键分散到多个独立数据库。对应 PyBatis 的 `ext.horizontal_shard`。

```php
$factory = SessionFactory::builder()
    ->engine($metaEngine)                       // 元数据 / 非分片兜底
    ->shards(['s0' => $engine0, 's1' => $engine1])   // 每个分片是一个独立数据库
    ->shardColumn('user_id')                    // 分片键（数据库列名）
    ->shardResolver(fn ($value, $ids) => $ids[$value % count($ids)])
    ->build();

$factory->createAll();          // 每个分片都会建表

$session = $factory->openSession();
$session->add($order);           // 按 user_id 落到对应分片
$session->commit();

$rows = $session->query(Order::class)->all();   // 跨分片查询并合并结果
```

**路由规则**

| 操作 | 行为 |
| --- | --- |
| 写入（`add` / `commit`） | 按实体的分片键值路由；实体记住所属分片，更新 / 删除走同一分片 |
| 按主键读（`get` / `find_by_key`） | 查询条件没有分片键时遍历所有分片，命中即返回 |
| 列表读（`query()->all()`） | 条件里有分片键 → 只查该分片；没有 → 查全部分片并合并 |
| 条件更新 / 删除 | 条件里有分片键 → 只作用于该分片；没有 → 作用于全部分片 |
| 实体级批量（`bulk_save` / `bulk_remove`） | 按分片分组，同分片合成一条 SQL |
| mapping 级批量（`bulkInsert` / `bulkUpdate`） | **必须先固定分片**：`forShard('s0')->bulkInsert(...)`，否则拒绝执行 |

**限制**

- 事务只在单个分片内有效，跨分片事务不支持。
- 跨分片合并的结果**不保证全局顺序**（各分片各自排序）。
- 分片间主键应全局唯一（推荐雪花 ID）；一级缓存键已按分片隔离，不会互相覆盖。
- 固定分片用 `$session->forShard('s0')`，返回独立会话（不影响原会话）。

---

## 版本化迁移

`createAll` 只负责建表，**改了实体结构不会改已有表**（加列 / 改类型要用迁移）。
迁移提供版本登记、可审查脚本与破坏性变更保护。

```php
use Pbatis\Schema\Migration\{Migration, MigrationRunner, AddColumn, DropColumn};
use Pbatis\Schema\Column;
use Pbatis\Types\StringType;

$runner = new MigrationRunner($engine, [
    Migration::make('20260101_001', '给用户表加昵称', [
        new AddColumn('users', Column::make('nickname', new StringType(50))),
    ], [
        new DropColumn('users', 'nickname'),      // 回滚
    ]),
]);

echo $runner->plan();        // 待应用清单
echo $runner->toScript();    // 导出 SQL 供人工审查
$runner->apply();           // 执行并登记版本
$runner->rollback();        // 回滚最近一次
```

**行为说明**

| 项 | 规则 |
| --- | --- |
| 版本登记 | 已应用的版本记录在 `pbatis_schema_version` 表，重复执行不会重复应用 |
| 排序 | 按版本号升序应用（建议用零填充的可排序版本号） |
| 破坏性变更 | 删列 / 改类型默认**拒绝执行**，需显式 `allowDestructive(true)` 放行 |
| 执行方式 | 逐条自动提交，**不在单个事务内**（MySQL 的 DDL 本就不可回滚；PostgreSQL 上 PDO 的 DDL 与事务组合会污染事务状态） |
| 回滚 | 迁移需声明 `downChanges` 才能回滚，否则拒绝 |

**支持的变更类型**：`AddColumn`、`DropColumn`、`AlterColumn`、`CreateIndex`、`DropIndex`、`RawSql`（原生 SQL，用于数据订正）。
各方言的 ALTER 语法不同（Oracle 用 `MODIFY (...)`、SQL Server 用 `ALTER COLUMN`、PostgreSQL 改列拆成两条），由方言层统一处理；
**SQLite 不支持 `DROP COLUMN` / `ALTER COLUMN`**，这类迁移在 SQLite 上会直接报错。

---

## 查询 API

```php
// 条件查询
$users = $session->query(User::class)
    ->filterBy(['name' => '张三'])
    ->orderBy('age desc')
    ->limit(10)
    ->all();

$one  = $session->query(User::class)->filterBy(['name' => '张三'])->one();
$first = $session->query(User::class)->first();
$count = $session->query(User::class)->count();

// 批量更新 / 删除
$session->query(User::class)->filterBy(['active' => false])->update(['active' => true]);
$session->query(User::class)->filterBy(['active' => false])->delete();

// 按主键取
$user = $session->get(User::class, 1);

// 批量预加载关系（消除 N+1：N 条作者 → 2 次查询）
$authors = $session->query(Author::class)->with('posts')->all();

// 刷新实体（用数据库最新状态覆盖）
$session->refresh($user);
```

`Query` 门面方法一览：`where()` `filterBy()` `orderBy()` `limit()` `offset()` `distinct()` `with()` `all()` `first()` `one()` `count()` `update()` `delete()`。

**关系加载策略**

| 方式 | 写法 | 查询次数 |
| --- | --- | --- |
| 懒加载（默认） | `$author->posts` | 首次访问时 1 次 |
| 批量预加载 | `->with('posts')` | 1 次主查询 + 1 次 IN 查询 |
| 手动 | `$session->loadRelationshipsBatch($entities, 'posts')` | 1 次 IN 查询 |

---

## 数据库方言

| 能力 | PostgreSQL | MySQL | SQLite | Oracle | SQL Server |
| --- | --- | --- | --- | --- | --- |
| 标识符引号 | `"x"` | `` `x` `` | `"x"` | `"x"` | `[x]` |
| 自增主键 | `SERIAL` / `BIGSERIAL` | `AUTO_INCREMENT` | `INTEGER PRIMARY KEY AUTOINCREMENT` | `GENERATED BY DEFAULT AS IDENTITY` | `IDENTITY(1,1)` |
| UPSERT | `ON CONFLICT` | `ON DUPLICATE KEY` | `ON CONFLICT` | — | — |
| RETURNING | ✅ | — | ✅ | ✅ | — |
| 分页 | `LIMIT/OFFSET` | `LIMIT/OFFSET` | `LIMIT/OFFSET` | `OFFSET..FETCH NEXT` | `OFFSET..FETCH NEXT` |
| 字符串类型 | `VARCHAR(n)` | `VARCHAR(n)` | `VARCHAR(n)` | `VARCHAR2(n)` | `NVARCHAR(n)` |
| JSON | `JSONB` | `JSON` | `TEXT` | `CLOB` | `NVARCHAR(MAX)` |

方言类位于 `Pbatis\Dialect\`，可继承 `Dialect` 覆写渲染方法扩展。

---

## 与 PyBatis 用法对照

| PyBatis（Python） | pbatis（PHP） | 说明 |
| --- | --- | --- |
| `users.c.id` | `$users->id` | 列访问器一致 |
| `users.c.id == 5` | `$users->id->eq(5)` | **PHP 无法重载 `==`**，改用显式方法 |
| `users.c.name.like("%x%")` | `$users->name->like('%x%')` | 方法名一致 |
| `and_(a, b)` / `or_(a, b)` | `and_(a, b)` / `or_(a, b)` | 全局函数一致 |
| `not_(a)` | `not_($a)` | 一致 |
| `func.count(users.c.id)` | `func('count', $users->id)` | PHP 无关键字参数，取函数名 + 变参 |
| `select(users.c.id)` | `select($users->id)` | 一致 |
| `select(users)` | `select($users)` | 选择表全部列 |
| `insert(users).values(...)` | `insert($users)->values([...])` | 值用关联数组 |
| `update(users).where(...).values(...)` | `update($users)->where(...)->values([...])` | 一致 |
| `delete(users).where(...)` | `delete($users)->where(...)` | 一致 |
| `engine.begin()` 上下文 | `$engine->begin(function ($conn) { ... })` | PHP 用回调代替 `with` |
| `metadata.create_all(engine)` | `$metadata->createAll($engine)` | 一致 |
| `Session(engine)` | `SessionFactory::builder()->engine($engine)->build()->openSession()` | PHP 无上下文管理器，用工厂 |
| `s.add(u)` / `s.commit()` | `$session->add($u)` / `$session->commit()` | 一致 |
| `s.query(User).filter_by(...).one()` | `$session->query(User::class)->filterBy([...])->one()` | 一致 |
| `declarative_base()` | `extends Model` + `#[Entity]` | PHP 用属性代替装饰器 |

---

## 扩展：雪花 ID

```php
use Pbatis\Ext\Snowflake;

$snowflake = new Snowflake(workerId: 1, datacenterId: 1);
$entity->id = $snowflake->nextId();     // 分布式唯一 ID（int 64 位）
```

结构：1 位符号 + 41 位毫秒时间戳 + 5 位数据中心 + 5 位机器 + 12 位序列号；内置时钟回拨保护。

---

## 事件系统（引擎 / 连接池钩子）

对应 PyBatis 的 `event.listen(target, "event_name", fn)`。在 `Engine` 上注册监听器，可在 SQL 执行、事务、连接池借还等环节挂钩。

```php
use Pbatis\Event\Event;

// SQL 执行前（返回字符串可改写 SQL）
$engine->on(Event::BEFORE_CURSOR_EXECUTE, function (Connection $conn, CompiledStatement $st) {
    error_log($st->sql);
    // return 'SELECT ...';   // 返回字符串即改写 SQL
});

// SQL 执行后 / 出错
$engine->on(Event::AFTER_CURSOR_EXECUTE, fn ($conn, $st, $result) => error_log($st->sql));
$engine->on(Event::HANDLE_ERROR, fn ($conn, $st, \Throwable $e) => error_log($e->getMessage()));

// 事务
$engine->on(Event::BEGIN, fn ($conn) => /* ... */);
$engine->on(Event::COMMIT, fn ($conn) => /* ... */);
$engine->on(Event::ROLLBACK, fn ($conn) => /* ... */);

// 连接池
$engine->on(Event::CHECKOUT, fn (\PDO $pdo) => /* 借出 */);
$engine->on(Event::CHECKIN, fn (\PDO $pdo) => /* 归还 */);
$engine->on(Event::INVALIDATE, fn (\PDO $pdo) => /* 丢弃失效连接 */);
```

也可用全局函数 `listen($engine, $event, $fn)` / `off($engine, $event, $fn)`。

**事件清单**：`before_cursor_execute`、`after_cursor_execute`、`handle_error`、`begin`、`commit`、`rollback`、`engine_connect`、`connect`、`first_connect`、`checkout`、`checkin`、`reset`、`invalidate`、`close`。

监听器抛出的异常默认向上抛出并中断分发；用 `onSafe()` 注册则异常被吞掉、不影响后续监听器。

---

## 测试

```bash
composer test:unit      # 纯单元测试（190 项，零外部依赖，不跳过）
composer test:all       # 全部（225 项，集成测试缺服务时自动跳过）
vendor/bin/phpunit --filter CoreTest   # 单个测试类
```

> **外部服务都是可选的**：Redis / MySQL / PostgreSQL 都不在 `require` 里，
> 集成测试连不上会自动跳过而不是失败。没有这些服务的机器上 `composer test:unit` 依然全绿。
> 二级缓存默认用进程内 `ArrayCache`，用 Redis 才需要 `ext-redis` 扩展。

当前 **235 项测试全绿**（SQLite 单测 + MySQL / PostgreSQL / SQLite 真库集成测试）：

- `CoreTest` —— SQL 表达式语言：增删改查、条件组合、排序分页、聚合、JOIN、子查询、UNION、CTE、CASE、批量插入、UPSERT、事务回滚、反射
- `CoreAdvancedTest` —— 窗口函数、PIVOT / UNPIVOT、递归 CTE、批量 CASE WHEN 更新、子查询内 UNION 保留
- `OrmTest` —— 实体映射、主键回填、一级缓存、脏检查、关系映射（一对一 / 一对多 / 多对多）、级联、懒加载、批量预加载、refresh、类型转换
- `OrmAdvancedTest` —— 复合主键、乐观锁、逻辑删除、多租户、审计字段、拦截器
- `InheritanceTest` —— JOINED / SINGLE_TABLE 继承：元数据解析、建表、分表 CRUD、鉴别器隔离、多态查询
- `DialectTest` —— 方言差异：引号、类型渲染、分页语法、自增 DDL、URL 解析
- `MultiDialectIT` —— **真实数据库**验证：MySQL 8.4 / PostgreSQL 16 / SQLite 核心 CRUD 与 ORM 往返
- `SnowflakeTest` —— 雪花 ID：唯一性、单调性、跨 worker 隔离、时间戳回解、非法参数
- `ConnectionPoolTest` —— 连接池：借出/归还复用、容量上限、借出超时、幂等关闭、事务回滚、损坏丢弃、最大生命周期回收、健康检查、内存 SQLite 共享单连接、统计
- `EventTest` —— 事件系统：SQL 执行前/后钩子、SQL 改写、错误处理、事务事件、引擎/连接池事件、监听器移除与安全监听器
- `BulkOperationTest` —— 批量持久化：多值 INSERT、列集合分组拆批、主键回填、CASE WHEN 批量更新、类型保持、租户/版本列托管、实体级批量保存/删除
- `CacheTest` —— 二级缓存：跨会话命中、列表查询缓存、整表失效（ORM 写入 / 原生 SQL / 批量写入）、负缓存、事务隔离、租户隔离、实体类型隔离、LRU 淘汰、TTL 过期
- `ReadWriteSplitTest` —— 读写分离：写走主库 / 读走从库、事务内读主库、写后保护窗口、从库不可用降级、方言不一致拒绝、从库只读保护、`refresh` 读主库
- `ProcedureTest` —— 存储过程与函数：各方言 SQL 渲染、参数类型推断与显式指定、NULL 参数、SQLite 自定义函数实测、Session 调用、事件触发
- `ShardingTest` —— 水平分片：写路由、跨分片查询合并、分片键命中单分片、主键跨分片查找、更新删除归属分片、条件更新跨分片、实体级批量分组、固定分片、mapping 级批量拦截
- `DdlTest` —— DDL 幂等：重复建表不报错、缺失的表仍会补建、索引不重复创建、强制重建报错、删表幂等
- `RedisCacheTest` —— Redis 二级缓存：读写删除、命名空间失效、TTL 过期、跨实例共享、跨 Engine 命中、统计、JSON / PHP 序列化往返（Redis 不可用时自动跳过）
- `MigrationTest` —— 版本化迁移：计划、脚本导出、应用与版本登记、重复执行幂等、破坏性变更拦截与放行、回滚、版本表、版本顺序

集成测试连接可用环境变量覆盖：`HBATIS_IT_MYSQL_URL` / `HBATIS_IT_POSTGRES_URL` / `HBATIS_IT_SQLITE_URL`；**数据库不可用时自动跳过**，不影响构建。

性能基准见 [`benchmarks/`](benchmarks/README.md)（`php benchmarks/bench.php all`），覆盖 SQLite / MySQL / PostgreSQL 的批量插入、点查、列表、聚合与窗口函数。

---

## 从 v0.1.x 升级到 v0.2.0

两处**破坏性变更**，都有兼容写法：

### 1. 表自身的属性改为取值器

`Table` 的 `$name` / `$alias` / `$metadata` 三个 public 属性改为取值器，
避免它们**遮蔽同名列**（`name` 是最常见的列名）。

```php
// v0.1.x
$table->name;      // 表名
$table->alias;     // 别名

// v0.2.0
$table->getName();
$table->getAlias();
$table->getMetadata();
```

### 2. 多词方法名统一 camelCase

```php
$select->order_by(...)   →   $select->orderBy(...)
$select->group_by(...)   →   $select->groupBy(...)
$select->select_from(...) →  $select->selectFrom(...)
$query->filter_by(...)   →   $query->filterBy(...)
$session->bulk_insert(...) →  $session->bulkInsert(...)
$metadata->create_all($engine) → $metadata->createAll($engine)
$column->not_like(...)   →   $column->notLike(...)
```

共 80+ 个方法。**旧写法全部保留为 `@deprecated` 别名**，老代码不必立刻改，
1.0 之前会移除。

> `outerJoin()` 改名为 `leftJoin()`（LEFT OUTER JOIN 的准确叫法）。
> PHP 方法名大小写不敏感，`->outerjoin()` 仍能正常工作。

### 新增能力

| 能力 | 说明 |
| --- | --- |
| 列快捷访问 | `$users->name` 直接返回列引用（`$users->c->name` 保留为等价写法；`$users['name']` 数组写法亦可） |
| 自动 FROM | `select($users)` 自动补 FROM；`select($users->name)` 按列推断；跨表仍需显式 `selectFrom()` |
| `limit($limit, $offset)` | 合并了 `limit(10)->offset(20)` |
| 重复 FROM 去重 | `select($users)->selectFrom($users)` 不再生成 `FROM "users", "users"` 自连接 |
| Redis 可选化 | `composer test:unit` = 纯单元测试（零外部依赖）；Redis/MySQL/PG 集成测试带 `integration` 分组，缺服务时自动跳过 |

---

## 许可

MIT
