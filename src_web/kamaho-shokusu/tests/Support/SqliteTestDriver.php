<?php
declare(strict_types=1);

namespace App\Test\Support;

use Cake\Database\Driver\Sqlite;
use PDO;

/**
 * 時間帯集計のテストで MySQL の HOUR() を使える SQLite ドライバー。
 */
final class SqliteTestDriver extends Sqlite
{
    /**
     * SQLite 接続を作成し、集計クエリで使う HOUR() を登録する。
     *
     * @param string $dsn PDO の接続文字列
     * @param array<string, mixed> $config ドライバーの接続設定
     * @return \PDO SQLite 接続
     */
    protected function createPdo(string $dsn, array $config): PDO
    {
        // CakePHP 5.3.7 の new PDO() では、PHP 8.4 以降も Pdo\Sqlite が返らない。
        $pdo = method_exists(PDO::class, 'connect')
            ? PDO::connect($dsn, options: $config['flags'])
            : parent::createPdo($dsn, $config);

        $hour = static fn(?string $dt): ?int => $dt === null ? null : (int)substr($dt, 11, 2);
        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('HOUR', $hour, 1);
        } else {
            $pdo->sqliteCreateFunction('HOUR', $hour, 1);
        }

        return $pdo;
    }
}
