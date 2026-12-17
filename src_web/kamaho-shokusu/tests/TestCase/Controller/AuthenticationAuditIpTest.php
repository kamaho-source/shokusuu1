<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** 認証ミドルウェア・ログイン処理を通し、実際に保存された監査ログのIPを検証する。 */
final class AuthenticationAuditIpTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = [
        'app.MUserInfo',
        'app.MUserGroup',
        'app.MRoomInfo',
        'app.TAuditLog',
    ];

    /**
     * @param list<string> $trustedProxies
     */
    #[DataProvider('loginAuditCases')]
    public function testLoginPersistsVerifiedIp(bool $success, string $peer, string $forwardedFor, array $trustedProxies, string $expectedIp): void
    {
        $original = Configure::read('App.trustedProxies', []);
        Configure::write('App.trustedProxies', $trustedProxies);
        try {
            ConnectionManager::get('test')->update('m_user_info', [
                'c_login_passwd' => (new DefaultPasswordHasher())->hash('correct-pass'),
            ], ['i_id_user' => 1]);
            $action = $success ? 'user_login' : 'user_login_failed';
            $logs = $this->getTableLocator()->get('TAuditLog');
            $before = $logs->find()->where(['c_action' => $action])->count();
            $this->configRequest([
                'environment' => ['REMOTE_ADDR' => $peer],
                'headers' => ['X-Forwarded-For' => $forwardedFor, 'X-Real-IP' => '198.51.100.99'],
            ]);
            $this->enableCsrfToken();

            $this->post('/MUserInfo/login', [
                'c_login_account' => 'admin_user',
                'c_login_passwd' => $success ? 'correct-pass' : 'wrong-pass',
            ]);

            if ($success) {
                $this->assertRedirectContains('/TReservationInfo');
                $this->assertSession(1, 'Auth');
            }
            if (!$success) {
                $this->assertResponseOk();
                $this->assertSessionNotHasKey('Auth');
            }
            $this->assertSame($before + 1, $logs->find()->where(['c_action' => $action])->count());
            $log = $logs->find()->where(['c_action' => $action])->orderByDesc('i_id_audit')->firstOrFail();
            $this->assertSame($expectedIp, $log->get('c_ip_address'));
            $this->assertSame('admin_user', $log->get('c_actor_login_id'));
            $this->assertSame($success, (bool)$log->get('i_result'));
        } finally {
            Configure::write('App.trustedProxies', $original);
        }
    }

    /**
     * @return array<string, array{bool, string, string, list<string>, string}>
     */
    public static function loginAuditCases(): array
    {
        $networks = [
            'direct with forged headers' => ['203.0.113.10', '198.51.100.99', [], '203.0.113.10'],
            'nginx without forged prefix' => ['172.18.0.1', '203.0.113.10', ['172.18.0.1'], '203.0.113.10'],
            'nginx with forged prefix' => ['172.18.0.1', '198.51.100.99, 203.0.113.10', ['172.18.0.1'], '203.0.113.10'],
            'proxy trust not configured' => ['172.18.0.1', '203.0.113.10', [], '172.18.0.1'],
            'multiple trusted proxies' => ['172.18.0.1', '198.51.100.99, 203.0.113.10, 192.0.2.20', ['172.18.0.1', '192.0.2.20'], '203.0.113.10'],
            'ipv6 client and proxy' => ['::1', '2001:db8::99, 2001:db8::10', ['::1'], '2001:db8::10'],
        ];
        $cases = [];
        foreach ([true, false] as $success) {
            foreach ($networks as $name => $network) {
                $cases[($success ? 'success: ' : 'failure: ') . $name] = [$success, ...$network];
            }
        }

        return $cases;
    }

    /** ログアウトの監査記録でも偽装された先頭IPを使わず、認証セッションを消す。 */
    public function testLogoutPersistsVerifiedIp(): void
    {
        $original = Configure::read('App.trustedProxies', []);
        Configure::write('App.trustedProxies', ['172.18.0.1']);
        try {
            $logs = $this->getTableLocator()->get('TAuditLog');
            $before = $logs->find()->where(['c_action' => 'user_logout'])->count();
            $this->session(['Auth' => 1]);
            $this->configRequest([
                'environment' => ['REMOTE_ADDR' => '172.18.0.1'],
                'headers' => ['X-Forwarded-For' => '198.51.100.99, 203.0.113.10'],
            ]);

            $this->get('/MUserInfo/logout');

            $this->assertRedirectContains('/MUserInfo/login');
            $this->assertSessionNotHasKey('Auth');
            $this->assertSame($before + 1, $logs->find()->where(['c_action' => 'user_logout'])->count());
            $log = $logs->find()->where(['c_action' => 'user_logout'])->orderByDesc('i_id_audit')->firstOrFail();
            $this->assertSame('203.0.113.10', $log->get('c_ip_address'));
            $this->assertSame(1, (int)$log->get('i_actor_user_id'));
        } finally {
            Configure::write('App.trustedProxies', $original);
        }
    }
}
