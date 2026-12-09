<?php
declare(strict_types=1);

namespace App\Application\UseCase\DirectRegisterMeals;

use App\Application\Port\ReservationCacheInterface;
use App\Domain\Exception\DomainException;

/**
 * 複数日の直接登録を1回で行うユースケース（複数日予約モーダル用）。
 *
 * 日・部屋ごとの登録は DirectRegisterMealsUseCase に委譲し、結果は日・部屋ごとに分けて返す。
 * 1件ごとのキャッシュ破棄はせず、最後に日付ごとへまとめて行う。
 * 1件が全滅しても他の日は続ける（その日の失敗は結果の failed に入れる）。
 */
final class DirectRegisterManyMealsUseCase
{
    public function __construct(
        private readonly DirectRegisterMealsUseCase $directRegister,
        private readonly ReservationCacheInterface $cache,
    ) {}

    public function execute(DirectRegisterManyMealsInput $input): DirectRegisterManyMealsOutput
    {
        $results = [];
        /** @var array<string, list<int>> $usersByDate */
        $usersByDate = [];

        // 想定外の例外（DB障害など）で途中で止まっても、登録済みの分のキャッシュは必ず捨てる
        try {
            foreach ($input->items as $item) {
                try {
                    $out = $this->directRegister->execute($item);
                    $registered = $out->registered;
                    $skipped    = $out->skipped;
                    $failed     = $out->failed;
                } catch (DomainException $e) {
                    $registered = [];
                    $skipped    = [];
                    $failed     = array_map(
                        static fn(int $meal): array => ['meal' => $meal, 'message' => $e->getMessage()],
                        $item->mealIndices
                    );
                }
                if ($registered !== []) {
                    $usersByDate[$item->date][] = $item->targetUserId;
                }
                $results[] = [
                    'date'       => $item->date,
                    'roomId'     => $item->roomId,
                    'registered' => $registered,
                    'skipped'    => $skipped,
                    'failed'     => $failed,
                ];
            }
        } finally {
            if ($usersByDate !== []) {
                $this->cache->forgetDates($usersByDate);
            }
        }

        return new DirectRegisterManyMealsOutput($results);
    }
}
