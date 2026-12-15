<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 多对多（中间表）。
 *
 * <pre>{@code
 * #[ManyToMany(Course::class, 'student_course', 'student_id', 'course_id')]
 * public array $courses = [];
 * }</pre>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class ManyToMany
{
    public function __construct(
        /** 目标实体类。 */
        public string $target,
        /** 中间表名。 */
        public string $joinTable,
        /** 本表在中间表中的列名。 */
        public string $joinColumns,
        /** 目标表在中间表中的列名。 */
        public string $inverseJoinColumns,
        /** 级联保存（写入时一并持久化目标对象，默认开启）。 */
        public bool $cascade = true,
    ) {
    }
}
