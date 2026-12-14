<?php
declare(strict_types=1);

namespace App\Test\TestCase\Infrastructure\Persistence\Table;

use App\Infrastructure\Persistence\Table\MUserInfoTable;
use Cake\TestSuite\TestCase;

/**
 * App\Infrastructure\Persistence\Table\MUserInfoTable Test Case
 */
class MUserInfoTableTest extends TestCase
{
    /**
     * Test subject
     *
     * @var \App\Infrastructure\Persistence\Table\MUserInfoTable
     */
    protected $MUserInfo;

    /**
     * Fixtures
     *
     * @var list<string>
     */
    protected array $fixtures = [
        'app.MUserInfo',
    ];

    /**
     * setUp method
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->getTableLocator()->exists('MUserInfo') ? [] : ['className' => MUserInfoTable::class];
        $this->MUserInfo = $this->getTableLocator()->get('MUserInfo', $config);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    protected function tearDown(): void
    {
        unset($this->MUserInfo);

        parent::tearDown();
    }

    /**
     * Test validationDefault method
     *
     * @return void
     * @uses \App\Infrastructure\Persistence\Table\MUserInfoTable::validationDefault()
     */
    public function testValidationDefault(): void
    {
        $valid = $this->MUserInfo->newEntity([
            'c_login_account' => 'new_user_login',
            'c_user_name' => '新規ユーザー',
            'c_login_passwd' => 'password123',
            'i_user_level' => 1,
            'i_user_age' => 12,
            'i_user_rank' => 1,
            'i_user_gender' => 1,
        ]);
        $this->assertEmpty($valid->getErrors());

        $invalid = $this->MUserInfo->newEntity([
            'c_login_passwd' => 'password123',
            'i_user_level' => 1,
        ]);
        $this->assertArrayHasKey('c_user_name', $invalid->getErrors());
        $this->assertArrayHasKey('c_login_account', $invalid->getErrors());
    }

    /** 同じ旧世代の Entity が順に保存されても、認証世代を使い回さない。 */
    public function testPasswordChangesIncrementVersionAtomically(): void
    {
        $first = $this->MUserInfo->get(1);
        $second = $this->MUserInfo->get(1);
        $first->set('c_login_passwd', 'first-password');
        $second->set('c_login_passwd', 'second-password');

        $this->assertNotFalse($this->MUserInfo->save($first));
        $this->assertSame(1, (int)$this->MUserInfo->get(1)->get('i_session_version'));
        $this->assertNotFalse($this->MUserInfo->save($second));
        $this->assertSame(2, (int)$this->MUserInfo->get(1)->get('i_session_version'));
        $this->assertTrue((new \Authentication\PasswordHasher\DefaultPasswordHasher())->check(
            'second-password', (string)$this->MUserInfo->get(1)->get('c_login_passwd')
        ));
    }

    /** 通常のプロフィール編集では認証世代を変更せず、フォーム入力でも世代を操作させない。 */
    public function testProfileChangeDoesNotRevokeSessionsOrAcceptVersionInput(): void
    {
        $user = $this->MUserInfo->get(1);
        $this->MUserInfo->patchEntity($user, ['c_user_name' => '更新した名前', 'i_session_version' => 99]);

        $this->assertNotFalse($this->MUserInfo->save($user));
        $this->assertSame(0, (int)$this->MUserInfo->get(1)->get('i_session_version'));
    }

    /** 保存が拒否された場合は、パスワードも認証世代もDBに反映されない。 */
    public function testFailedSaveDoesNotRevokeSessions(): void
    {
        $user = $this->MUserInfo->get(1);
        $hash = $user->get('c_login_passwd');
        $user->set('c_login_passwd', 'new-password');
        $this->MUserInfo->getEventManager()->on('Model.beforeSave', ['priority' => 100], static fn() => false);

        $this->assertFalse($this->MUserInfo->save($user));
        $saved = $this->MUserInfo->get(1);
        $this->assertSame($hash, $saved->get('c_login_passwd'));
        $this->assertSame(0, (int)$saved->get('i_session_version'));
    }
}
