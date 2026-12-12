<?php
declare(strict_types=1);

namespace App\Controller;

use App\Application\UseCase\ChangeMealRoom\ChangeMealRoomInput;
use App\Application\UseCase\ChangeMealRoom\ChangeMealRoomUseCase;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterManyMealsInput;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterManyMealsUseCase;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterMealsInput;
use App\Application\UseCase\DirectRegisterMeals\DirectRegisterMealsUseCase;
use App\Domain\Exception\DomainException;
use App\Service\AuditLogService;
use Cake\Http\Response;

/**
 * カレンダークリック直接登録コントローラー。
 *
 * モーダルを介さない dateClick フローからのみ呼ばれる。
 * 1リクエストで複数食事をまとめて登録し、登録済みはスキップして返す。
 *
 * @property \Authorization\Controller\Component\AuthorizationComponent $Authorization
 */
class ReservationDirectRegisterController extends ReservationBaseController
{
    /** 複数日予約の1回の送信の上限（31日×4食を、食事ごとに別の部屋で選んだ最大124件に余裕を持たせた値） */
    private const MAX_MANY_ITEMS = 200;

    public function initialize(): void
    {
        parent::initialize();


        $this->FormProtection->setConfig('unlockedActions', ['register', 'registerMany', 'changeRoom']);
    }

    /**
     * 複数日をまとめて直接登録する API エンドポイント（複数日予約モーダル用。1回の通信で全部送る）。
     *
     * リクエスト JSON:
     * { "userId": 42, "noSwap": true, "items": [ { "date": "YYYY-MM-DD", "roomId": 1, "meals": [1, 2] }, ... ] }
     *
     * 部屋に1つでも権限がなければ、何も登録せず 403 を返す。
     */
    public function registerMany(DirectRegisterManyMealsUseCase $registerMany): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->response = $this->response->withType('application/json');

        $payload = (array)$this->request->getData();
        if (empty($payload)) {
            $payload = (array)(json_decode((string)$this->request->getBody(), true) ?? []);
        }

        $rawItems = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : [];
        if ($rawItems === [] || count($rawItems) > self::MAX_MANY_ITEMS) {
            $this->Authorization->skipAuthorization();

            return $this->apiResponseService->error($this->response, 'items must be 1-' . self::MAX_MANY_ITEMS . '.', 400);
        }

        $loginUser     = $this->request->getAttribute('identity');
        $loginUserId   = (int)($loginUser?->get('i_id_user') ?? 0);
        $loginUserName = (string)($loginUser?->get('c_user_name') ?? '不明');
        $loginAccount  = (string)($loginUser?->get('c_login_account') ?? '');
        if ($loginUserId <= 0) {
            return $this->apiResponseService->error($this->response, 'Unauthorized', 401);
        }
        $targetUserId = isset($payload['userId']) && (int)$payload['userId'] > 0 ? (int)$payload['userId'] : $loginUserId;

        $items = [];
        $checkedRooms = [];
        try {
            foreach ($rawItems as $raw) {
                $raw = (array)$raw;
                $roomId = (int)($raw['roomId'] ?? 0);
                $date   = (string)($raw['date'] ?? '');
                $meals  = is_array($raw['meals'] ?? null) ? array_values(array_unique(array_map('intval', $raw['meals']))) : [];
                if ($roomId <= 0 || $date === '' || $meals === []) {
                    $this->Authorization->skipAuthorization();

                    return $this->apiResponseService->error($this->response, 'roomId, date and meals are required.', 400);
                }
                if (!isset($checkedRooms[$roomId])) {
                    if ($denied = $this->authorizeReservation('toggle', ['i_id_room' => $roomId, 'i_id_user' => $targetUserId], true)) {
                        return $denied;
                    }
                    $checkedRooms[$roomId] = true;
                }
                $items[] = new DirectRegisterMealsInput(
                    date: $date,
                    roomId: $roomId,
                    loginUserId: $loginUserId,
                    loginUserName: $loginUserName,
                    targetUserId: $targetUserId,
                    mealIndices: $meals,
                    skipLunchBentoSwap: !empty($payload['noSwap']),
                    invalidateCache: false,
                );
            }
        } catch (\InvalidArgumentException $e) {
            return $this->apiResponseService->error($this->response, $e->getMessage(), 400);
        }

        $output = $registerMany->execute(new DirectRegisterManyMealsInput($items));

        $registeredCount = 0;
        foreach ($output->results as $r) {
            $registeredCount += count($r['registered']);
        }
        AuditLogService::record(
            'reservation', 'direct_register_meals', $loginUserName, $loginUserId,
            't_reservation_info', 'rooms:' . implode(',', array_keys($checkedRooms)),
            ['targetUserId' => $targetUserId, 'results' => $output->results], $this->getClientIp(),
            $registeredCount > 0 ? 1 : 0, $loginAccount,
            $registeredCount > 0 ? null : '登録対象がなく、すべてスキップまたは失敗しました（競合・対象外など）'
        );

        return $this->apiResponseService->success($this->response, ['results' => $output->results], null, 200);
    }

    /**
     * 複数食事を一括直接登録する API エンドポイント。
     *
     * リクエスト JSON:
     * {
     *   "date":   "YYYY-MM-DD",
     *   "roomId": 1,
     *   "meals":  [1, 2, 3],   // 1=朝 2=昼 3=夕
     *   "userId": 42            // 省略時はログインユーザー自身
     * }
     *
     * @return Response|null
     */
    public function register(DirectRegisterMealsUseCase $directRegisterMeals): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->response = $this->response->withType('application/json');

        $payload = (array)$this->request->getData();
        if (empty($payload)) {
            $payload = (array)(json_decode((string)$this->request->getBody(), true) ?? []);
        }

        $roomId = isset($payload['roomId']) ? (int)$payload['roomId'] : 0;
        if ($roomId <= 0) {
            // 権限判定の前に返すため、未判定のまま 500 にならないよう判定を省いたことを明示する
            $this->Authorization->skipAuthorization();

            return $this->apiResponseService->error($this->response, 'roomId is required.', 400);
        }

        $dateStr = (string)($payload['date'] ?? '');
        if ($dateStr === '') {
            // 権限判定の前に返すため、未判定のまま 500 にならないよう判定を省いたことを明示する
            $this->Authorization->skipAuthorization();

            return $this->apiResponseService->error($this->response, 'date is required.', 400);
        }

        $rawMeals = isset($payload['meals']) && is_array($payload['meals']) ? $payload['meals'] : [];
        if (empty($rawMeals)) {
            // 権限判定の前に返すため、未判定のまま 500 にならないよう判定を省いたことを明示する
            $this->Authorization->skipAuthorization();

            return $this->apiResponseService->error($this->response, 'meals is required.', 400);
        }
        $mealIndices = array_values(array_unique(array_map('intval', $rawMeals)));

        $loginUser     = $this->request->getAttribute('identity');
        $loginUserId   = (int)($loginUser?->get('i_id_user') ?? 0);
        $loginUserName = (string)($loginUser?->get('c_user_name') ?? '不明');
        $loginAccount  = (string)($loginUser?->get('c_login_account') ?? '');
        if ($loginUserId <= 0) {
            return $this->apiResponseService->error($this->response, 'Unauthorized', 401);
        }

        $targetUserId = isset($payload['userId']) && (int)$payload['userId'] > 0
            ? (int)$payload['userId']
            : $loginUserId;

        if ($denied = $this->authorizeReservation('toggle', [
            'i_id_room' => $roomId,
            'i_id_user' => $targetUserId,
        ], true)) {
            return $denied;
        }

        $auditContext = ['date' => $dateStr, 'meals' => $mealIndices, 'targetUserId' => $targetUserId];
        try {
            $input = new DirectRegisterMealsInput(
                date:          $dateStr,
                roomId:        $roomId,
                loginUserId:   $loginUserId,
                loginUserName: $loginUserName,
                targetUserId:  $targetUserId,
                mealIndices:   $mealIndices,
                skipLunchBentoSwap: !empty($payload['noSwap']),
            );

            $output = $directRegisterMeals->execute($input);

            $auditContext['registered'] = $output->registered;
            $auditContext['skipped']    = $output->skipped;
            $auditContext['failed']     = $output->failed;
            $auditResult = empty($output->registered) ? 0 : 1;

            AuditLogService::record(
                'reservation', 'direct_register_meals', $loginUserName, $loginUserId,
                't_reservation_info', "room:{$roomId}", $auditContext, $this->getClientIp(), $auditResult, $loginAccount,
                $auditResult === 0 ? '登録対象がなく、すべてスキップまたは失敗しました（競合・対象外など）'
                    : ($output->failed !== [] ? '一部の食事を登録できませんでした' : null)
            );

            return $this->apiResponseService->success($this->response, [
                'registered' => $output->registered,
                'skipped'    => $output->skipped,
                'failed'     => $output->failed,
            ], null, 200);
        } catch (\InvalidArgumentException $e) {
            return $this->apiResponseService->error($this->response, $e->getMessage(), 400);
        } catch (DomainException $e) {
            AuditLogService::record(
                'reservation', 'direct_register_meals', $loginUserName, $loginUserId,
                't_reservation_info', "room:{$roomId}", $auditContext, $this->getClientIp(), 0, $loginAccount,
                $e->getMessage()
            );

            return $this->apiResponseService->error($this->response, $e->getMessage(), $e->getStatusCode());
        }
    }

    /**
     * 予約済みの食事を別の部屋へ移す API エンドポイント。
     *
     * リクエスト JSON:
     * {
     *   "date":       "YYYY-MM-DD",
     *   "meal":       3,     // 1=朝 2=昼 3=夕 4=弁当
     *   "fromRoomId": 8,     // 予約中の部屋
     *   "toRoomId":   7,     // 移動先の部屋
     *   "userId":     42     // 省略時はログインユーザー自身
     * }
     *
     * @return Response|null
     */
    public function changeRoom(ChangeMealRoomUseCase $changeMealRoom): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->response = $this->response->withType('application/json');

        $payload = (array)$this->request->getData();
        if (empty($payload)) {
            $payload = (array)(json_decode((string)$this->request->getBody(), true) ?? []);
        }

        $dateStr    = (string)($payload['date'] ?? '');
        $meal       = (int)($payload['meal'] ?? 0);
        $fromRoomId = (int)($payload['fromRoomId'] ?? 0);
        $toRoomId   = (int)($payload['toRoomId'] ?? 0);
        if ($dateStr === '' || $meal <= 0 || $fromRoomId <= 0 || $toRoomId <= 0) {
            // 権限判定の前に返すため、未判定のまま 500 にならないよう判定を省いたことを明示する
            $this->Authorization->skipAuthorization();

            return $this->apiResponseService->error($this->response, '日付・食事・変更前と変更後の部屋を指定してください。', 400);
        }

        $loginUser     = $this->request->getAttribute('identity');
        $loginUserId   = (int)($loginUser?->get('i_id_user') ?? 0);
        $loginUserName = (string)($loginUser?->get('c_user_name') ?? '不明');
        $loginAccount  = (string)($loginUser?->get('c_login_account') ?? '');
        if ($loginUserId <= 0) {
            return $this->apiResponseService->error($this->response, 'Unauthorized', 401);
        }

        $targetUserId = isset($payload['userId']) && (int)$payload['userId'] > 0
            ? (int)$payload['userId']
            : $loginUserId;

        foreach ([$fromRoomId, $toRoomId] as $roomId) {
            if ($denied = $this->authorizeReservation('toggle', [
                'i_id_room' => $roomId,
                'i_id_user' => $targetUserId,
            ], true)) {
                return $denied;
            }
        }

        $auditContext = ['date' => $dateStr, 'meal' => $meal, 'fromRoomId' => $fromRoomId, 'toRoomId' => $toRoomId, 'targetUserId' => $targetUserId];
        try {
            $output = $changeMealRoom->execute(new ChangeMealRoomInput(
                date:          $dateStr,
                meal:          $meal,
                fromRoomId:    $fromRoomId,
                toRoomId:      $toRoomId,
                loginUserId:   $loginUserId,
                loginUserName: $loginUserName,
                targetUserId:  $targetUserId,
            ));

            AuditLogService::record(
                'reservation', 'change_meal_room', $loginUserName, $loginUserId,
                't_reservation_info', "room:{$fromRoomId}->{$toRoomId}", $auditContext, $this->getClientIp(), 1, $loginAccount
            );

            return $this->apiResponseService->success($this->response, [
                'meal'       => $output->meal,
                'fromRoomId' => $output->fromRoomId,
                'toRoomId'   => $output->toRoomId,
            ], null, 200);
        } catch (\InvalidArgumentException $e) {
            return $this->apiResponseService->error($this->response, $e->getMessage(), 400);
        } catch (DomainException $e) {
            AuditLogService::record(
                'reservation', 'change_meal_room', $loginUserName, $loginUserId,
                't_reservation_info', "room:{$fromRoomId}->{$toRoomId}", $auditContext, $this->getClientIp(), 0, $loginAccount,
                $e->getMessage()
            );

            return $this->apiResponseService->error($this->response, $e->getMessage(), $e->getStatusCode());
        }
    }
}
