<?php
declare(strict_types=1);

namespace App\Test\TestCase\Infrastructure\AI;

use App\Infrastructure\AI\PersonalNameMasker;
use App\Infrastructure\AI\UserTokenizer;
use Cake\TestSuite\TestCase;

/**
 * PersonalNameMasker の単体テスト
 */
final class PersonalNameMaskerTest extends TestCase
{
    public function testMask_replacesUserAndRoomNames(): void
    {
        $tok = new UserTokenizer('test-salt');
        $masker = PersonalNameMasker::fromNameLists(
            $tok,
            [1 => '山田太郎', 2 => '佐藤'],
            [10 => 'ひまわり']
        );

        $masked = $masker->mask('山田太郎さんはひまわりの予約です');

        $this->assertSame(
            '[U:' . $tok->tokenize(1) . ']さんは[R:' . $tok->tokenize(10) . ']の予約です',
            $masked
        );
    }

    public function testMask_prefersLongerName(): void
    {
        $tok = new UserTokenizer('test-salt');
        $masker = PersonalNameMasker::fromNameLists(
            $tok,
            [1 => '山田', 2 => '山田太郎'],
            []
        );

        $this->assertSame(
            '[U:' . $tok->tokenize(2) . ']さん',
            $masker->mask('山田太郎さん')
        );
    }

    public function testMask_handlesNumericOnlyNames(): void
    {
        // 数字だけの名前は配列のキーが整数になり、以前は TypeError で AI の質問が 500 になっていた
        $tok = new UserTokenizer('test-salt');
        $masker = PersonalNameMasker::fromNameLists(
            $tok,
            [1 => '2026'],
            [10 => '101']
        );

        $this->assertSame(
            '[R:' . $tok->tokenize(10) . ']号室の[U:' . $tok->tokenize(1) . ']',
            $masker->mask('101号室の2026')
        );
    }

    public function testDisplayMaps_areInverted(): void
    {
        $tok = new UserTokenizer('test-salt');
        $masker = PersonalNameMasker::fromNameLists(
            $tok,
            [1 => '山田太郎'],
            [10 => 'ひまわり']
        );

        $maps = $masker->displayMaps();
        $this->assertSame('山田太郎', $maps['userMap'][$tok->tokenize(1)]);
        $this->assertSame('ひまわり', $maps['roomMap'][$tok->tokenize(10)]);
    }

    public function testMask_leavesUnknownText(): void
    {
        $masker = PersonalNameMasker::fromNameLists(new UserTokenizer('test-salt'), [], []);
        $this->assertSame('特になし', $masker->mask('特になし'));
    }
}
