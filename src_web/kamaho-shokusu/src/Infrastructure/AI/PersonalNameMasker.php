<?php
declare(strict_types=1);

namespace App\Infrastructure\AI;

/**
 * 既知の利用者氏名・部屋名を外部AI向けトークンへ置換する。
 *
 * 画面表示時はトークン→実名へ戻せるよう、トークンは決定論的（UserTokenizer）にする。
 */
final class PersonalNameMasker
{
    /**
     * @param array<string, string> $nameToToken 氏名 → [U:…] 用トークン
     * @param array<string, string> $roomToToken 部屋名 → [R:…] 用トークン
     */
    public function __construct(
        private readonly array $nameToToken,
        private readonly array $roomToToken,
    ) {
    }

    /**
     * Table からマスク用マップを組み立てる。
     *
     * @param array<int|string, string> $users id => 氏名（削除済み除外済みを渡す）
     * @param array<int|string, string> $rooms id => 部屋名
     */
    public static function fromNameLists(
        UserTokenizer $tokenizer,
        array $users,
        array $rooms,
    ): self {
        $nameToToken = [];
        foreach ($users as $id => $name) {
            $name = (string)$name;
            if ($name === '') {
                continue;
            }
            $nameToToken[$name] = $tokenizer->tokenize((int)$id);
        }

        $roomToToken = [];
        foreach ($rooms as $id => $name) {
            $name = (string)$name;
            if ($name === '') {
                continue;
            }
            $roomToToken[$name] = $tokenizer->tokenize((int)$id);
        }

        return new self($nameToToken, $roomToToken);
    }

    /**
     * テキスト内の既知氏名・部屋名をトークンへ置換する。
     * 長い文字列を先に置換し、部分一致による崩れを防ぐ。
     */
    public function mask(string $content): string
    {
        $content = $this->replaceLongestFirst($content, $this->nameToToken, 'U');
        return $this->replaceLongestFirst($content, $this->roomToToken, 'R');
    }

    /**
     * 画面側へ渡すトークン→表示名マップ（user / room）。
     *
     * @return array{userMap: array<string, string>, roomMap: array<string, string>}
     */
    public function displayMaps(): array
    {
        return [
            'userMap' => array_flip($this->nameToToken),
            'roomMap' => array_flip($this->roomToToken),
        ];
    }

    /**
     * @param array<string, string> $nameToToken
     */
    private function replaceLongestFirst(string $content, array $nameToToken, string $prefix): string
    {
        if ($nameToToken === []) {
            return $content;
        }

        // 数字だけの氏名・部屋名（"101" など）は、配列のキーにすると整数に変わる。文字列に戻して比べる
        $names = array_map('strval', array_keys($nameToToken));
        usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($names as $name) {
            if (str_contains($content, $name)) {
                $content = str_replace($name, '[' . $prefix . ':' . $nameToToken[$name] . ']', $content);
            }
        }

        return $content;
    }
}
