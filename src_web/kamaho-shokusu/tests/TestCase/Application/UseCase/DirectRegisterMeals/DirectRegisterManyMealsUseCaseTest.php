<?php
declare(strict_types=1);

namespace App\Test\TestCase\Application\UseCase\DirectRegisterMeals;

use App\Application\UseCase\DirectRegisterMeals\DirectRegisterManyMealsInput;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterManyMealsUseCase;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterMealsInput;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterMealsUseCase;
use App\Domain\Exception\UnauthorizedException;
use App\Test\TestCase\Application\Fake\ReservationFixture;
use PHPUnit\Framework\TestCase;

/**
 * DirectRegisterManyMealsUseCase のテスト（Repository は Fake）。
 */
class DirectRegisterManyMealsUseCaseTest extends TestCase
{
    private ReservationFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = new ReservationFixture();
    }

    private function item(string $date, array $meals): DirectRegisterMealsInput
    {
        return new DirectRegisterMealsInput($date, 1, 10, 'テストユーザー', 10, $meals, true, false);
    }

    private function useCase(): DirectRegisterManyMealsUseCase
    {
        return new DirectRegisterManyMealsUseCase(new DirectRegisterMealsUseCase($this->f->toggleMeal()), $this->f->cache);
    }

    public function testExecute_registersEachDayAndForgetsCacheOncePerDate(): void
    {
        $out = $this->useCase()->execute(new DirectRegisterManyMealsInput([
            $this->item('2099-06-01', [1, 2]),
            $this->item('2099-06-02', [1]),
        ]));

        $this->assertSame([1, 2], $out->results[0]['registered']);
        $this->assertSame([1], $out->results[1]['registered']);
        // 1食ごとには破棄せず、日付ごとに1回だけ・バージョンは1回だけ
        $this->assertSame([['date' => '2099-06-01', 'userIds' => [10]], ['date' => '2099-06-02', 'userIds' => [10]]], $this->f->cache->forgotten);
        $this->assertSame(1, $this->f->cache->versionBumps);
    }

    public function testExecute_continuesAfterADayFailsCompletely(): void
    {
        $this->f->reservations->onToggle = static function (int $meal): void {
            throw new UnauthorizedException('権限なし');
        };
        $out = $this->useCase()->execute(new DirectRegisterManyMealsInput([$this->item('2099-06-01', [1, 2])]));

        $this->assertSame([], $out->results[0]['registered']);
        $this->assertSame([['meal' => 1, 'message' => '権限なし'], ['meal' => 2, 'message' => '権限なし']], $out->results[0]['failed']);
        $this->assertSame([], $this->f->cache->forgotten);
    }

    public function testExecute_forgetsCacheOfRegisteredDaysEvenWhenAnUnexpectedErrorStopsTheLoop(): void
    {
        $this->f->reservations->onToggle = static function (int $meal): void {
            if ($meal === 2) {
                throw new \RuntimeException('DB障害');
            }
        };
        try {
            $this->useCase()->execute(new DirectRegisterManyMealsInput([
                $this->item('2099-06-01', [1]),
                $this->item('2099-06-02', [2]),
            ]));
            $this->fail('RuntimeException が投げられるはず');
        } catch (\RuntimeException) {
            // 1日目は登録済みなので、その日のキャッシュだけは捨てられている
        }

        $this->assertSame([['date' => '2099-06-01', 'userIds' => [10]]], $this->f->cache->forgotten);
    }
}
