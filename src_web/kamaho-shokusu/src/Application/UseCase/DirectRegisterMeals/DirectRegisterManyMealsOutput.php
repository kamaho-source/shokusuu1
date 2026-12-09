<?php
declare(strict_types=1);

namespace App\Application\UseCase\DirectRegisterMeals;

/**
 * 複数日まとめて直接登録のOutput DTO。
 */
final class DirectRegisterManyMealsOutput
{
    /**
     * @param list<array{date: string, roomId: int, registered: list<int>, skipped: list<int>, failed: list<array{meal: int, message: string}>}> $results 入力と同じ順
     */
    public function __construct(
        public readonly array $results,
    ) {}
}
