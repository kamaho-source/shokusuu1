<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/** 複数端末のログイン・パスワード変更・旧セッションの再利用を認証ミドルウェア経由で検証する。 */
final class PasswordSessionRevocationTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = ['app.MUserInfo', 'app.MUserGroup', 'app.MRoomInfo', 'app.TAuditLog'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableSecurityToken();
        ConnectionManager::get('test')->update('m_user_info', [
            'c_login_passwd' => (new DefaultPasswordHasher())->hash('old-password'),
        ], ['i_id_user IN' => [1, 2, 3]]);
    }

    /**
     * 別端末のサーバー側セッションを再現する。Cookieやパスワードなど本番の値は使用しない。
     *
     * @param array<string, mixed> $data
     */
    private function useBrowser(array $data): void
    {
        $_SESSION = [];
        $this->_session = $data;
        $this->_request = [];
    }

    /**
     * @return array<string, mixed>
     */
    private function loginBrowser(string $account, string $password = 'old-password'): array
    {
        $this->useBrowser([]);
        $this->enableCsrfToken();
        $this->post('/MUserInfo/login', ['c_login_account' => $account, 'c_login_passwd' => $password]);
        $this->assertResponseCode(302);
        $this->assertSessionHasKey('Auth');

        return $_SESSION;
    }

    /** 変更した本人の端末も、変更前の別端末も失効し、新しいパスワードだけで再ログインできる。 */
    public function testSelfChangeRevokesBothBrowsersAndAllowsNewPassword(): void
    {
        $first = $this->loginBrowser('staff_user');
        $second = $this->loginBrowser('staff_user');
        $this->useBrowser($first);

        $this->post('/MUserInfo/generalPasswordReset', ['new_password' => 'new-password', 'confirm_password' => 'new-password']);

        $this->assertRedirectContains('/MUserInfo/login');
        $this->assertSessionNotHasKey('Auth');
        $this->assertSame(1, (int)$this->getTableLocator()->get('MUserInfo')->get(2)->get('i_session_version'));
        $this->useBrowser($second);
        $this->get('/MUserInfo/view/2');
        $this->assertRedirectContains('/MUserInfo/login');
        $this->assertSessionNotHasKey('Auth');

        $this->useBrowser([]);
        $this->post('/MUserInfo/login', ['c_login_account' => 'staff_user', 'c_login_passwd' => 'old-password']);
        $this->assertResponseOk();
        $this->assertSessionNotHasKey('Auth');
        $newSession = $this->loginBrowser('staff_user', 'new-password');
        $this->assertSame(1, $newSession['AuthVersion']);
        $this->useBrowser($newSession);
        $this->get('/MUserInfo/view/2');
        $this->assertResponseOk();

        // 正常な再ログインがあっても、盗まれた旧セッションを現在世代へ昇格させない。
        $this->useBrowser($second);
        $this->get('/MUserInfo/view/2');
        $this->assertRedirectContains('/MUserInfo/login');
    }

    /** 管理者によるリセットは対象者だけを失効させ、管理者と別の利用者はログインを継続できる。 */
    public function testAdminResetRevokesTargetWithoutRevokingOtherUsers(): void
    {
        $admin = $this->loginBrowser('admin_user');
        $target = $this->loginBrowser('staff_user');
        $other = $this->loginBrowser('non_staff_user');
        $this->useBrowser($admin);

        $this->post('/MUserInfo/admin_change_password', ['user_id' => 2, 'new_password' => 'reset-password', 'confirm_password' => 'reset-password']);

        $this->assertRedirect(['controller' => 'MUserInfo', 'action' => 'index']);
        $this->assertSession(1, 'Auth');
        $this->useBrowser($admin);
        $this->get('/MUserInfo/view/1');
        $this->assertResponseOk();
        $this->useBrowser($other);
        $this->get('/MUserInfo/view/3');
        $this->assertResponseOk();
        $this->useBrowser($target);
        $this->get('/MUserInfo/view/2');
        $this->assertRedirectContains('/MUserInfo/login');
        $this->loginBrowser('staff_user', 'reset-password');
    }

    /** 拒否されたパスワード変更では、他の端末を含めてログインを継続できる。 */
    public function testRejectedChangeDoesNotRevokeOtherBrowser(): void
    {
        $first = $this->loginBrowser('staff_user');
        $second = $this->loginBrowser('staff_user');
        $this->useBrowser($first);

        $this->post('/MUserInfo/generalPasswordReset', ['new_password' => 'new-password', 'confirm_password' => 'different-password']);

        $this->assertRedirectContains('/MUserInfo/generalPasswordReset');
        $this->assertSession(2, 'Auth');
        $this->assertSame(0, (int)$this->getTableLocator()->get('MUserInfo')->get(2)->get('i_session_version'));
        $this->useBrowser($second);
        $this->get('/MUserInfo/view/2');
        $this->assertResponseOk();
    }

    /** 管理者が管理画面から自分のパスワードを変えた場合も、その端末をログアウトする。 */
    public function testAdminResetOfOwnPasswordLogsOut(): void
    {
        $admin = $this->loginBrowser('admin_user');
        $this->useBrowser($admin);

        $this->post('/MUserInfo/admin_change_password', ['user_id' => 1, 'new_password' => 'new-password', 'confirm_password' => 'new-password']);

        $this->assertRedirectContains('/MUserInfo/login');
        $this->assertSessionNotHasKey('Auth');
    }
}
