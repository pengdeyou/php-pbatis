<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;
use Pbatis\Orm\Exception\PbatisException;

/**
 * 字段级加密类型（AES-256-GCM）。
 *
 * <p>写入时把明文加密成密文（存库的是密文），读取时自动解密回明文。
 * 密文无法直接等值查询 —— 需要精确命中时另配一个盲索引列
 * （{@see BlindIndexType}）。</p>
 *
 * <p><b>用法</b>：</p>
 * <pre>{@code
 * EncryptedType::registerKey('default', '应用密钥');
 *
 * #[Column('token', type: EncryptedType::class)]
 * public ?string $token = null;
 * }</pre>
 *
 * <p>密钥按别名管理（别名 → 密钥），进程内注册，不落配置文件。
 * 密钥由 SHA-256 派生成 32 字节（任意长度口令都可用）。</p>
 */
class EncryptedType extends AbstractType
{
    /** 密文格式：base64( iv(12) | tag(16) | ciphertext ) */
    public const CIPHER = 'aes-256-gcm';

    /** @var array<string, string> 别名 → 密钥 */
    private static array $keys = [];

    public function __construct(private string $alias = 'default')
    {
    }

    /**
     * 注册密钥。
     *
     * @param string $alias 密钥别名（默认 'default'）
     * @param string $key   密钥（任意长度，内部按 SHA-256 派生）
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

    public function getName(): string
    {
        return 'TEXT';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderTextType();
    }

    /** 加密明文。 */
    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        $key = $this->key();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            (string) $value,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );
        if ($cipher === false) {
            throw PbatisException::argumentError('字段加密失败');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    /** 解密密文。 */
    public function fetch(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $raw = base64_decode((string) $value, true);
        if ($raw === false || strlen($raw) < 28) {
            throw PbatisException::argumentError('密文格式不正确，无法解密');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if ($plain === false) {
            throw PbatisException::argumentError('字段解密失败（密钥不匹配？）');
        }
        return $plain;
    }

    /** 密钥别名。 */
    public function getAlias(): string
    {
        return $this->alias;
    }

    /** 取出（派生后的）密钥。 */
    protected function key(): string
    {
        $key = self::$keys[$this->alias] ?? null;
        if ($key === null) {
            throw PbatisException::argumentError('未注册加密密钥：' . $this->alias);
        }
        return hash('sha256', $key, true);
    }
}
