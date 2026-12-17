<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/** パスワード変更時に既存セッションを失効させるための認証世代。 */
final class AddSessionVersionToMUserInfo extends AbstractMigration
{
    /**
     * @throws \RuntimeException マイグレーション実行に失敗した場合
     */
    public function up(): void
    {
        $table = $this->table('m_user_info');
        if ($table->hasColumn('i_session_version')) {
            return;
        }
        $table->addColumn('i_session_version', 'integer', [
            'null' => false,
            'default' => 0,
            'comment' => 'パスワード変更時に加算する認証世代',
        ])->update();
    }

    /**
     * @throws \RuntimeException マイグレーション実行に失敗した場合
     */
    public function down(): void
    {
        $table = $this->table('m_user_info');
        if (!$table->hasColumn('i_session_version')) {
            return;
        }
        $table->removeColumn('i_session_version')->update();
    }
}
