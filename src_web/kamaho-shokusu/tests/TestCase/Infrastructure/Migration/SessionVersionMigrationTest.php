<?php
declare(strict_types=1);

namespace App\Test\TestCase\Infrastructure\Migration;

use PDO;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;

/** 実際のマイグレーションをメモリ内DBへ適用し、既存データの保持と再実行を検証する。 */
final class SessionVersionMigrationTest extends TestCase
{
    /** 既存アカウントは世代0となり、追加・取り消しを再実行してもアカウントは残る。 */
    public function testMigrationPreservesUsersAndIsIdempotent(): void
    {
        require_once CONFIG . 'Migrations/20261214000000_AddSessionVersionToMUserInfo.php';
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE m_user_info (i_id_user INTEGER PRIMARY KEY, c_login_account VARCHAR(50))');
        $pdo->exec("INSERT INTO m_user_info VALUES (1, 'existing-user')");
        $adapter = new SQLiteAdapter(['adapter' => 'sqlite', 'name' => ':memory:']);
        $adapter->setConnection($pdo);
        $migration = new \AddSessionVersionToMUserInfo('test', 20261214000000);
        $migration->setAdapter($adapter);

        $migration->up();
        $migration->up();

        $this->assertSame('existing-user', $pdo->query('SELECT c_login_account FROM m_user_info')->fetchColumn());
        $this->assertSame(0, (int)$pdo->query('SELECT i_session_version FROM m_user_info')->fetchColumn());
        $pdo->exec("INSERT INTO m_user_info (i_id_user, c_login_account) VALUES (2, 'new-user')");
        $this->assertSame(0, (int)$pdo->query('SELECT i_session_version FROM m_user_info WHERE i_id_user=2')->fetchColumn());

        $migration->down();
        $migration->down();

        $this->assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM m_user_info')->fetchColumn());
        $columns = $pdo->query('PRAGMA table_info(m_user_info)')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertNotContains('i_session_version', array_column($columns, 'name'));
    }
}
