<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;
use Pbatis\Orm\Exception\PbatisException;

/**
 * 盲索引类型（HMAC-SHA256 摘要列）。
 *
 * <p>加密字段无法直接等值查询（每次加密的密文都不同），
 * 需要「按明文精确命中」时配一个摘要列：写入时按明文算摘要，
 * 查询时用同样的摘要去 WHERE 匹配。</p>
 *
 * <p><b>用法</b>：</p>
 * <pre>{@code
 * BlindIndexType::registerKey('default', '索引密钥');
 *
 * #[Column('token_hash', type: BlindIndexType::class)]
 * public ?string $tokenHash = null;
 *
 * // 写入：属性里放摘要
 * $user->tokenHash = BlindIndexType::digest('default', '机密');
 *
 * // 查询：同样的摘要
 * $hash = BlindIndexType::digest('default', '机密');
 * $session->query(User::class)->filterBy(['tokenHash' => $hash])->all();
 * }</pre>
 *
 * <p>该列存的就是**摘要本身**（转换保持原值），因此重复保存不会二次哈希、
 * 摘要保持稳定；摘要由应用通过 {@see BlindIndexType::digest()} 计算。</p>
 *
 * <p>摘要是确定性的（相同明文恒得相同摘要），但**不可逆**——
 * 密钥泄露前无法从摘要反推明文。索引密钥建议与加密密钥分开管理。</p>
 */
class BlindIndexType extends AbstractType
{
    /** @var array<string, string> 别名 → 索引密钥 */
    private static array $keys = [];

    public function __construct(private string $alias = 'default')
    {
    }

    /**
     * 注册索引密钥。
     *
     * @param string $alias 密钥别名（默认 'default'）
     * @param string $key   索引密钥
     */
    public static function registerKey(string $alias, string $key): void
    {
        self::$keys[$alias] = $key;
    }

    /** 清除已注册的密钥（测试用）。 */
    public static function clearKeys(): void
    {
        self::$keys = [];
    }

    /**
     * 计算摘要（查询时用）。
     *
     * @param string $alias 密钥别名
     * @param string $value 明文
     */
    public static function digest(string $alias, string $value): string
    {
        $key = self::$keys[$alias] ?? null;
        if ($key === null) {
            throw PbatisException::argumentError('未注册盲索引密钥：' . $alias);
        }
        return hash_hmac('sha256', $value, $key);
    }

    public function getName(): string
    {
        return 'VARCHAR';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderVarchar(64);
    }

    /**
     * 保持原值（该列存的就是摘要本身）。
     *
     * <p>摘要由应用通过 {@see BlindIndexType::digest()} 计算后写入属性；
     * 这里不再二次哈希，保证重复保存时摘要稳定。</p>
     */
    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (string) $value;
    }

    /** 摘要列不做还原（读取即摘要本身）。 */
    public function fetch(mixed $value): mixed
    {
        return $value === null ? null : (string) $value;
    }

    /** 密钥别名。 */
    public function getAlias(): string
    {
        return $this->alias;
    }
}
