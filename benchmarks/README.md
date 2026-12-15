# pbatis 性能基准

零依赖基准脚本，覆盖 SQLite / MySQL / PostgreSQL 三种方言。

## 运行

```bash
php benchmarks/bench.php                 # SQLite 内存库
php benchmarks/bench.php mysql           # MySQL 真库
php benchmarks/bench.php postgres        # PostgreSQL 真库
php benchmarks/bench.php all             # 三者全跑（耗时较长）

HBATIS_BENCH_ROWS=2000 php benchmarks/bench.php sqlite   # 自定义批量行数
```

连接串可用环境变量覆盖：`HBATIS_BENCH_MYSQL_URL` / `HBATIS_BENCH_POSTGRES_URL`。

默认连接：MySQL `mysql://root:secret@127.0.0.1:53306/testdb`、PostgreSQL `postgres://postgres:secret@127.0.0.1:55432/testdb`。

## 基准项

1. INSERT 单行 × 1000（事务内逐条 prepare/execute）
2. INSERT 批量 × N（单条多值 INSERT，事务内）
3. SELECT 主键点查 × 1000
4. SELECT 列表（500 行）× 100 次
5. SELECT 聚合 GROUP BY
6. SELECT 窗口函数（ROW_NUMBER OVER PARTITION BY）
7. ORM 逐条插入 × 1000（`add()` + `commit()` 逐条）
8. ORM 批量插入 × 1000（`bulk_insert()` 一次多值 INSERT）

每项先预热一次再计时，输出耗时与吞吐（rows/s）。

## 参考结果（`HBATIS_BENCH_ROWS=2000`，MySQL/PG 为 Docker 容器）

### SQLite（内存）

| 场景 | 耗时 | 吞吐 |
| --- | --- | --- |
| INSERT 单行 × 1000 | 57 ms | 17,696 rows/s |
| INSERT 批量 × 2000 | 38 ms | 53,257 rows/s |
| SELECT 主键点查 × 1000 | 55 ms | 18,098 rows/s |
| SELECT 列表（500 行）× 100 次 | 739 ms | — |
| SELECT 聚合 GROUP BY | 8 ms | — |
| SELECT 窗口函数 | 50 ms | — |

### MySQL 8.4（Docker）

| 场景 | 耗时 | 吞吐 |
| --- | --- | --- |
| INSERT 单行 × 1000 | 12,221 ms | 82 rows/s |
| INSERT 批量 × 2000 | 501 ms | 3,990 rows/s |
| SELECT 主键点查 × 1000 | 13,942 ms | 72 rows/s |
| SELECT 列表（500 行）× 100 次 | 2,675 ms | — |
| SELECT 聚合 GROUP BY | 29 ms | — |
| SELECT 窗口函数 | 48 ms | — |

### PostgreSQL 16（Docker）

| 场景 | 耗时 | 吞吐 |
| --- | --- | --- |
| INSERT 单行 × 1000 | 24,084 ms | 42 rows/s |
| INSERT 批量 × 2000 | 107 ms | 18,736 rows/s |
| SELECT 主键点查 × 1000 | 23,349 ms | 43 rows/s |
| SELECT 列表（500 行）× 100 次 | 2,092 ms | — |
| SELECT 聚合 GROUP BY | 28 ms | — |
| SELECT 窗口函数 | 26 ms | — |

## ORM 批量插入 vs 逐条插入（1000 行，实测）

| 数据库 | ORM 逐条插入 | ORM 批量插入 | 提升 |
| --- | --- | --- | --- |
| SQLite（内存） | 3,265 ms（306 rows/s） | 6.6 ms（151,501 rows/s） | **494 倍** |
| MySQL 8.4 | 37,472 ms（27 rows/s） | 163 ms（6,137 rows/s） | **230 倍** |
| PostgreSQL 16 | 32,128 ms（31 rows/s） | 360 ms（2,776 rows/s） | **89 倍** |

## 结论

- **批量插入比逐条插入快 30～500 倍**（Core 层：MySQL 3,990 vs 82；PG 18,736 vs 42；SQLite 53,257 vs 17,696）。ORM 层用 `bulk_insert()` 提升更明显（89～494 倍），因为逐条 `add()+commit()` 每次都要走一遍完整持久化流程。
- 写多行的场景应优先用 `values([...])` 多值形式（Core）或 ORM `bulk_insert()`。
- MySQL/PG 的单行操作每条约 12ms / 24ms，是**容器网络往返 + 每次 execute 重新 prepare** 的综合开销，不代表数据库本身吞吐；生产中用连接池 + 预编译语句复用可显著改善。
- 聚合与窗口函数这类单次重查询在三库都是毫秒级，方言实现没有明显短板。
- 数据是某次本机跑分的快照，**受机器负载、容器网络、磁盘影响**，用于观察相对趋势而非绝对 SLA。

> 注：数字会随环境波动，重跑即可得到当前机器的结果。
