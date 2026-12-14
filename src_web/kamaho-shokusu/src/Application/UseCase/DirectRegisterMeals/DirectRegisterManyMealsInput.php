<?php
declare(strict_types=1);

namespace App\Application\UseCase\DirectRegisterMeals;

/**
 * 複数日まとめて直接登録のInput DTO。
 */
final class DirectRegisterManyMealsInput
{
    /** @param list<DirectRegisterMealsInput> $items 日・部屋ごとの登録内容（キャッシュ破棄はこのUseCaseがまとめて行う） */
    public function __construct(
        public readonly array $items,
    ) {}
}
