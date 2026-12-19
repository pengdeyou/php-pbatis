<?php

declare(strict_types=1);

namespace Pbatis\Dialect;

/**
 * 占位符风格（跨语言行为规范 B24）。
 *
 * <p>不同数据库的原生 SQL 占位符写法不同：</p>
 *
 * <table>
 *   <caption>占位符风格</caption>
 *   <tr><th>方言</th><th>风格</th></tr>
 *   <tr><td>MySQL / SQLite</td><td>{@code ?}</td></tr>
 *   <tr><td>PostgreSQL</td><td>{@code $1}</td></tr>
 *   <tr><td>Oracle</td><td>{@code :1}</td></tr>
 *   <tr><td>SQL Server</td><td>{@code @p1}</td></tr>
 * </table>
 *
 * <p>pbatis 走 PDO 预编译，绑定参数统一是 {@code ?}；本枚举用于「把 JDBC 风格
 * SQL 转成方言原生风格」的场景（导出原生 SQL、跨方言对照等）。</p>
 */
enum PlaceholderStyle: string
{
    /** JDBC 风格：{@code ?}（按出现顺序绑定）。 */
    case Jdbc = 'jdbc';
    /** PostgreSQL 风格：{@code $1}、{@code $2}… */
    case PostgreSql = 'postgresql';
    /** Oracle 风格：{@code :1}、{@code :2}… */
    case Oracle = 'oracle';
    /** SQL Server 风格：{@code @p1}、{@code @p2}… */
    case Mssql = 'mssql';

    /**
     * 渲染第 n 个占位符（从 1 开始）。
     *
     * @param int $index 占位符序号（从 1 开始）
     */
    public function render(int $index): string
    {
        if ($index < 1) {
            throw new \InvalidArgumentException('占位符序号从 1 开始：' . $index);
        }
        return match ($this) {
            self::Jdbc => '?',
            self::PostgreSql => '$' . $index,
            self::Oracle => ':' . $index,
            self::Mssql => '@p' . $index,
        };
    }
}
