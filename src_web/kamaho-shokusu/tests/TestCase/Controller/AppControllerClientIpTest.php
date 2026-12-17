<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/** 監査ログにクライアント指定の偽装IPを記録しないための回帰テスト。 */
final class AppControllerClientIpTest extends TestCase
{
    /**
     * @param list<string> $trustedProxies
     */
    #[DataProvider('clientIpCases')]
    public function testClientIp(string $peer, string $forwardedFor, string $realIp, array $trustedProxies, string $expected): void
    {
        $original = Configure::read('App.trustedProxies', []);
        Configure::write('App.trustedProxies', $trustedProxies);
        try {
            $request = new ServerRequest(['environment' => ['REMOTE_ADDR' => $peer]]);
            $request = $request->withHeader('X-Forwarded-For', $forwardedFor)->withHeader('X-Real-IP', $realIp);
            $controller = $this->getMockBuilder(AppController::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
            $controller->setRequest($request);

            $this->assertSame($expected, (new ReflectionMethod(AppController::class, 'getClientIp'))->invoke($controller));
        } finally {
            Configure::write('App.trustedProxies', $original);
        }
    }

    /**
     * @return array<string, array{string, string, string, list<string>, string}>
     */
    public static function clientIpCases(): array
    {
        return [
            'direct request' => ['203.0.113.10', '', '', [], '203.0.113.10'],
            'direct request with forged headers' => ['203.0.113.10', '198.51.100.99', '198.51.100.98', [], '203.0.113.10'],
            'untrusted peer with configured proxy' => ['203.0.113.10', '198.51.100.99', '', ['172.18.0.1'], '203.0.113.10'],
            'trusted nginx' => ['172.18.0.1', '203.0.113.10', '', ['172.18.0.1'], '203.0.113.10'],
            'forged prefix before nginx append' => ['172.18.0.1', '198.51.100.99, 203.0.113.10', '', ['172.18.0.1'], '203.0.113.10'],
            'multiple trusted hops' => ['172.18.0.1', '198.51.100.99, 203.0.113.10, 192.0.2.20', '', ['172.18.0.1', '192.0.2.20'], '203.0.113.10'],
            'untrusted intermediary' => ['172.18.0.1', '198.51.100.99, 192.0.2.20', '', ['172.18.0.1'], '192.0.2.20'],
            'whitespace' => ['172.18.0.1', ' 198.51.100.99 , 203.0.113.10 ', '', ['172.18.0.1'], '203.0.113.10'],
            'ipv6' => ['::1', '2001:db8::99, 2001:db8::10', '', ['::1'], '2001:db8::10'],
            'invalid nearest forwarded hop' => ['172.18.0.1', '203.0.113.10, unknown', '', ['172.18.0.1'], '172.18.0.1'],
            'empty nearest forwarded hop' => ['172.18.0.1', '203.0.113.10,', '', ['172.18.0.1'], '172.18.0.1'],
            'invalid prefix cannot override client' => ['172.18.0.1', 'unknown, 203.0.113.10', '', ['172.18.0.1'], '203.0.113.10'],
            'x-real-ip is not a fallback' => ['172.18.0.1', '', '198.51.100.99', ['172.18.0.1'], '172.18.0.1'],
            'all forwarded hops trusted' => ['172.18.0.1', '192.0.2.20', '', ['172.18.0.1', '192.0.2.20'], '172.18.0.1'],
            'missing peer' => ['', '203.0.113.10', '198.51.100.99', ['172.18.0.1'], ''],
            'invalid peer' => ['unknown', '203.0.113.10', '', ['unknown'], ''],
            'cidr is not implicitly trusted' => ['172.18.0.1', '198.51.100.99', '', ['172.18.0.0/16'], '172.18.0.1'],
        ];
    }
}
