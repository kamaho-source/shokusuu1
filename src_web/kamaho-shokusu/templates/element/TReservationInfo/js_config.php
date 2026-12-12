<?php
/**
 * @var \App\View\AppView $this
 * @var mixed $JS_AVAILABLE_ROOM_NAMES
 * @var string $JS_PICKER_ROOMS
 * @var string $JS_CURRENT_ROOM
 * @var string $JS_EXISTING_EVENTS
 * @var string $JS_MY_DETAILS
 * @var string $JS_RESERVED_DATES
 * @var mixed $JS_ROOM_NAMES
 * @var string $JS_TODAY
 * @var string $JS_TOGGLE_BASE
 * @var mixed $basePath
 * @var mixed $bentoReserved
 * @var mixed $calRoomId
 * @var mixed $copyApi
 * @var mixed $copyPreviewApi
 * @var mixed $csrfToken
 * @var mixed $date
 * @var mixed $getUsersByRoomTpl
 * @var mixed $isAdmin
 * @var mixed $isChild
 * @var mixed $isStaff
 * @var mixed $lunchReserved
 * @var mixed $serverToday
 * @var mixed $today
 * @var mixed $useKidUI
 * @var object $user
 * @var mixed $userRoomId
 * @var mixed $userRoomIds
 */
// JS config for TReservationInfo index
use App\Domain\ValueObject\MealType;
use Cake\Core\Configure;

$pastDateUnavailableMessage = (string)Configure::read(
    'App.messages.pastDateUnavailable',
    '過去日の内容はこの画面では表示できません。修正が必要な場合は管理者にお問い合わせください。'
);
?>
<script>
    window.__TRESP = {
        basePath: <?= json_encode($basePath, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        getUsersByRoomTpl: <?= json_encode($getUsersByRoomTpl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        queryDate: <?= json_encode($date ?? $today, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        isStaff: <?= $isStaff ? 'true' : 'false' ?>,
        isChild: <?= $isChild ? 'true' : 'false' ?>,
        isAdmin: <?= $isAdmin ? 'true' : 'false' ?>,
        userLevel: <?= $user ? (int)$user->get('i_user_level') : 'null' ?>,
        userId: <?= $user ? (int)$user->get('i_id_user') : 'null' ?>,
        roomId: <?= $userRoomId !== null ? (int)$userRoomId : 'null' ?>,
        roomIds: <?= json_encode(array_values($userRoomIds ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        roomCount: <?= count($userRoomIds ?? []) ?>,
        primaryRoomId: <?= (int)$userRoomId ?>,
        isKidUI: <?= $useKidUI ? 'true' : 'false' ?>,
        todayJs: <?= $JS_TODAY ?>,
        todayState: {
            lunch: <?= $lunchReserved ? 'true' : 'false' ?>,
            bento: <?= $bentoReserved ? 'true' : 'false' ?>
        },
        myDetails: <?= $JS_MY_DETAILS ?>,
        roomNames: <?= $JS_ROOM_NAMES ?? '{}' ?>,
        availableRoomNames: <?= $JS_AVAILABLE_ROOM_NAMES ?? '{}' ?>,
        pickerRooms: <?= $JS_PICKER_ROOMS ?? '[]' ?>,
        currentRoom: <?= $JS_CURRENT_ROOM ?>,
        toggleBase: <?= $JS_TOGGLE_BASE ?>,
        directRegisterUrl: <?= json_encode($this->Url->build('/TReservationInfo/direct-register'), JSON_UNESCAPED_SLASHES) ?>,
        directRegisterManyUrl: <?= json_encode($this->Url->build('/TReservationInfo/direct-register-many'), JSON_UNESCAPED_SLASHES) ?>,
        mealIconBase: <?= json_encode($this->Url->build('/img/meal-picker/'), JSON_UNESCAPED_SLASHES) ?>,
        changeRoomUrl: <?= json_encode($this->Url->build('/TReservationInfo/change-room'), JSON_UNESCAPED_SLASHES) ?>,
        addUrl: '<?= preg_replace("#^https?:#", "", $this->Url->build(["controller"=>"ReservationAdd","action"=>"add"], ["fullBase"=>true])) ?>',
        changeEditUrl: '<?= preg_replace("#^https?:#", "", $this->Url->build(["controller"=>"ReservationChangeEdit","action"=>"changeEdit"], ["fullBase"=>true])) ?>',
        csrfToken: <?= json_encode($csrfToken) ?>,
        serverToday: <?= json_encode($serverToday) ?>,
        copyApi: <?= json_encode($copyApi, JSON_UNESCAPED_SLASHES) ?>,
        copyPreviewApi: <?= json_encode($copyPreviewApi, JSON_UNESCAPED_SLASHES) ?>,
        exportJsonUrl: <?= json_encode($this->Url->build('/TReservationInfo/exportJson'), JSON_UNESCAPED_SLASHES) ?>,
        exportJsonRankUrl: <?= json_encode($this->Url->build('/TReservationInfo/exportJsonrank'), JSON_UNESCAPED_SLASHES) ?>,
        reservedDates: <?= $JS_RESERVED_DATES ?>,
        existingEvents: <?= $JS_EXISTING_EVENTS ?>,
        calRoomId: <?= json_encode($calRoomId ?? null) ?>,
        pastDateUnavailableMessage: <?= json_encode($pastDateUnavailableMessage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
        // 食事区分の表示名（正本は MealType::LABEL_SETS。full / short / short_night / tiny / tiny_night）
        mealLabels: <?= json_encode(MealType::LABEL_SETS, JSON_UNESCAPED_UNICODE) ?>
    };
</script>
