<?php
declare(strict_types=1);

namespace App\Controller;

use App\Application\AI\AiUserRole;
use App\Application\AI\SystemPromptProviderInterface;
use App\Domain\ValueObject\UserRole;
use App\Infrastructure\AI\GroqClient;
use App\Infrastructure\AI\PersonalNameMasker;
use App\Infrastructure\AI\UserTokenizer;
use App\Service\AuditLogService;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\InternalErrorException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Log\Log;

/**
 * AiAssistant Controller
 *
 * @throws \Cake\Http\Exception\BadRequestException 入力不正時
 * @throws \Cake\Http\Exception\InternalErrorException API接続失敗時
 */
class AiAssistantController extends AppController
{
    private const AI_MODEL            = 'openai/gpt-oss-120b';
    private const AI_ENDPOINT         = 'https://api.groq.com/openai/v1/chat/completions';
    private const MESSAGE_LIMIT       = 20;
    /** サニタイズ時のメッセージ本文最大文字数 */
    private const CONTENT_MAX_LENGTH  = 2000;
    /** 接続確立までの上限秒数（全体タイムアウトとは別に短く制限する） */
    private const CONNECT_TIMEOUT_SEC = 10;
    /** レート制限（429）時にユーザーへ返すメッセージ */
    private const RATE_LIMIT_MESSAGE  = '現在AIが混雑しています。しばらく待ってからお試しください。';
    /** 監査ログに保存する質問・回答の最大文字数（c_detail の肥大化防止） */
    private const LOG_QUESTION_MAX    = 2000;
    private const LOG_ANSWER_MAX      = 4000;

    private ?PersonalNameMasker $nameMasker = null;

    public function __construct(
        private readonly SystemPromptProviderInterface $systemPromptProvider,
        private readonly UserTokenizer $userTokenizer,
        ?ServerRequest $request = null,
        ?string $name = null,
    ) {
        parent::__construct($request, $name);
    }

    public function initialize(): void
    {
        parent::initialize();
        if ($this->components()->has('FormProtection')) {
            $this->FormProtection->setConfig('unlockedActions', ['ask', 'askStream', 'feedback']);
        }
    }

    /**
     * AIへの質問を処理する（従来の非ストリーミング・シングルターン）
     *
     * @return Response
     */
    public function ask(): Response
    {
        $this->request->allowMethod(['post']);
        $this->Authorization->authorize($this, 'ask');

        $question = $this->request->getData('question');
        $context  = $this->request->getData('context');

        if (empty($question) || !is_string($question)) {
            throw new BadRequestException('質問内容が空です。');
        }

        $apiKey = env('GROQ_API_KEY');
        if (empty($apiKey)) {
            Log::error('GROQ_API_KEY is not set in .env');
            throw new InternalErrorException('AI機能の設定が不十分です。');
        }

        $masker         = $this->nameMasker();
        $maskedQuestion = $masker->mask($question);
        $maskedContext  = is_string($context) && $context !== '' ? $masker->mask($context) : null;
        $prompt         = $this->buildPrompt($maskedQuestion, $maskedContext);
        $role           = $this->resolveAiUserRole();

        $identity     = $this->request->getAttribute('identity');
        $actorName    = (string)($identity?->get('c_user_name') ?? 'unknown');
        $actorId      = (int)($identity?->get('i_id_user') ?? 0);
        $actorLoginId = (string)($identity?->get('c_login_account') ?? '');
        $ipAddress    = $this->request->clientIp();

        try {
            $answer = $this->callGroq([
                ['role' => 'system', 'content' => $this->systemPromptProvider->get($role)],
                ['role' => 'user',   'content' => $prompt],
            ], $apiKey);

            AuditLogService::record(
                'system',
                'ai_assistant_ask',
                $actorName,
                $actorId,
                null,
                null,
                [
                    'question' => mb_substr($maskedQuestion, 0, self::LOG_QUESTION_MAX),
                    'answer'   => mb_substr((string)$answer, 0, self::LOG_ANSWER_MAX),
                    'role'     => $role,
                ],
                $ipAddress,
                1,
                $actorLoginId
            );

            return $this->response->withType('application/json')
                ->withStringBody(json_encode(['ok' => true, 'answer' => $answer]));
        } catch (\Exception $e) {
            Log::error('AI Assistant error: ' . $e->getMessage());
            AuditLogService::record(
                'system',
                'ai_assistant_ask',
                $actorName,
                $actorId,
                null,
                null,
                [
                    'question' => mb_substr($maskedQuestion, 0, self::LOG_QUESTION_MAX),
                    'error'    => mb_substr($e->getMessage(), 0, 500),
                    'role'     => $role,
                ],
                $ipAddress,
                0,
                $actorLoginId
            );
            if ($e->getCode() === 429) {
                throw new ServiceUnavailableException(self::RATE_LIMIT_MESSAGE);
            }
            throw new InternalErrorException('通信エラーが発生しました。');
        }
    }

    /**
     * AIへの質問をSSEストリーミングで処理する（マルチターン対応）
     *
     * フロントエンドから JSON ボディで messages 配列を受け取り、
     * Groq API にストリーミングリクエストを送信してチャンク単位で返す。
     *
     * @return never
     */
    public function askStream(): never
    {
        $this->autoRender = false;
        $this->request->allowMethod(['post']);
        $this->Authorization->authorize($this, 'ask');

        $apiKey = env('GROQ_API_KEY');
        if (empty($apiKey)) {
            Log::error('GROQ_API_KEY is not set in .env');
            throw new InternalErrorException('AI機能の設定が不十分です。');
        }

        $rawBody  = (string)$this->request->getBody();
        $body     = json_decode($rawBody, true) ?? [];
        $messages = $body['messages'] ?? [];

        if (!is_array($messages) || empty($messages)) {
            throw new BadRequestException('会話データが不正です。');
        }

        $sanitized = $this->sanitizeMessages($messages);
        if (empty($sanitized)) {
            throw new BadRequestException('有効な質問が含まれていません。');
        }

        $role         = $this->resolveAiUserRole();
        $systemPrompt = $this->systemPromptProvider->get($role);
        $apiMessages  = array_merge(
            [['role' => 'system', 'content' => $systemPrompt]],
            $sanitized
        );

        $identity     = $this->request->getAttribute('identity');
        $actorName    = (string)($identity?->get('c_user_name') ?? 'unknown');
        $actorId      = (int)($identity?->get('i_id_user') ?? 0);
        $actorLoginId = (string)($identity?->get('c_login_account') ?? '');
        $ipAddress    = $this->request->clientIp();

        $lastQuestion = '';
        foreach (array_reverse($sanitized) as $msg) {
            if ($msg['role'] === 'user') {
                $lastQuestion = $msg['content'];
                break;
            }
        }

        // バリデーション完了後にSSEヘッダーを送信
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        ob_implicit_flush(true);

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache, no-store');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        // 失敗時のSSEエラー送出は streamFromGroq 内で行う
        $fullResponse = '';
        $success      = $this->streamFromGroq($apiMessages, $apiKey, $fullResponse);

        AuditLogService::record(
            'system',
            'ai_assistant_ask',
            $actorName,
            $actorId,
            null,
            null,
            [
                'question'        => mb_substr($lastQuestion, 0, self::LOG_QUESTION_MAX),
                'answer'          => mb_substr($fullResponse, 0, self::LOG_ANSWER_MAX),
                'question_length' => mb_strlen($lastQuestion),
                'response_length' => mb_strlen($fullResponse),
                'role'            => $role,
            ],
            $ipAddress,
            $success ? 1 : 0,
            $actorLoginId
        );

        exit(0);
    }

    /**
     * ロール別サジェスト質問一覧を返す
     *
     * @return Response
     */
    public function suggestions(): Response
    {
        $this->request->allowMethod(['get']);
        $this->Authorization->authorize($this, 'ask');

        $role = $this->resolveAiUserRole();
        $file = __DIR__ . '/../Infrastructure/AI/Prompts/suggestions/' . $role . '.json';

        $suggestions = [];
        if (file_exists($file)) {
            $json        = file_get_contents($file);
            $suggestions = ($json !== false) ? (json_decode($json, true) ?? []) : [];
        }

        return $this->response->withType('application/json')
            ->withStringBody(json_encode(['ok' => true, 'suggestions' => $suggestions]));
    }

    /**
     * 画面側でトークン⇔氏名を相互変換するためのマップを返す。
     *
     * 氏名・部屋名は外部AIへ送らず、表示時のみ実名へ戻すために使う。
     *
     * @return Response
     */
    public function privacyMaps(): Response
    {
        $this->request->allowMethod(['get']);
        $this->Authorization->authorize($this, 'privacyMaps');

        $maps = $this->nameMasker()->displayMaps();

        return $this->response->withType('application/json')
            ->withStringBody(json_encode([
                'ok'      => true,
                'userMap' => $maps['userMap'],
                'roomMap' => $maps['roomMap'],
            ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * AI回答へのフィードバックを記録する
     *
     * @return Response
     */
    public function feedback(): Response
    {
        $this->request->allowMethod(['post']);
        $this->Authorization->authorize($this, 'ask');

        $rawBody = (string)$this->request->getBody();
        $body    = json_decode($rawBody, true) ?? [];
        $rating  = $body['rating'] ?? '';

        if (!in_array($rating, ['good', 'bad'], true)) {
            throw new BadRequestException('フィードバック値が不正です。');
        }

        $identity     = $this->request->getAttribute('identity');
        $actorName    = (string)($identity?->get('c_user_name') ?? 'unknown');
        $actorId      = (int)($identity?->get('i_id_user') ?? 0);
        $actorLoginId = (string)($identity?->get('c_login_account') ?? '');
        $ipAddress    = $this->request->clientIp();

        AuditLogService::record(
            'system',
            'ai_assistant_feedback',
            $actorName,
            $actorId,
            null,
            null,
            [
                'rating'          => $rating,
                'question_length' => (int)($body['question_length'] ?? 0),
                'answer_length'   => (int)($body['answer_length']   ?? 0),
            ],
            $ipAddress,
            1,
            $actorLoginId
        );

        return $this->response->withType('application/json')
            ->withStringBody(json_encode(['ok' => true]));
    }

    /**
     * ログイン中ユーザーの権限から AiUserRole を解決する。
     */
    private function resolveAiUserRole(): string
    {
        $user = $this->request->getAttribute('identity');
        if (!$user) {
            return AiUserRole::GENERAL;
        }

        $iAdmin     = (int)($user->get('i_admin')      ?? 0);
        $iUserLevel = (int)($user->get('i_user_level') ?? 0);

        if ($iUserLevel === 1) {
            return AiUserRole::CHILD;
        }

        if (UserRole::isAdmin($iAdmin) || UserRole::isSystemAdmin($iAdmin)) {
            return AiUserRole::ADMIN;
        }

        if (UserRole::isBlockLeader($iAdmin)) {
            return AiUserRole::BLOCK_LEADER;
        }

        return AiUserRole::GENERAL;
    }

    /**
     * ユーザーの質問と文脈を組み合わせたプロンプトを構築する
     */
    private function buildPrompt(string $question, ?string $context): string
    {
        $prompt = '';
        if ($context) {
            $prompt .= "【現在の画面コンテキスト】\n" . $context . "\n\n";
        }
        $prompt .= "【ユーザーの質問】\n" . $question;

        return $prompt;
    }

    /**
     * メッセージ配列を検証・サニタイズして返す。
     *
     * user ロールは既知名前をトークン化し、個人情報が外部AIへ渡らないようにする。
     *
     * @param array<mixed> $messages
     * @return list<array{role: string, content: string}>
     */
    private function sanitizeMessages(array $messages): array
    {
        $masker    = $this->nameMasker();
        $sanitized = [];
        foreach (array_slice($messages, -self::MESSAGE_LIMIT) as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $msgRole    = $msg['role']    ?? '';
            $msgContent = $msg['content'] ?? '';
            if (!in_array($msgRole, ['user', 'assistant'], true)) {
                continue;
            }
            if (!is_string($msgContent) || $msgContent === '') {
                continue;
            }
            $content = mb_substr($msgContent, 0, self::CONTENT_MAX_LENGTH);
            if ($msgRole === 'user') {
                $content = $masker->mask($content);
            }
            $sanitized[] = ['role' => $msgRole, 'content' => $content];
        }

        return $sanitized;
    }

    /**
     * 氏名・部屋名マスク用のヘルパーを（リクエスト内で）1度だけ組み立てる。
     */
    private function nameMasker(): PersonalNameMasker
    {
        if ($this->nameMasker !== null) {
            return $this->nameMasker;
        }

        $users = $this->fetchTable('MUserInfo')->find('list', [
            'keyField'   => 'i_id_user',
            'valueField' => 'c_user_name',
        ])->where(['i_del_flag' => 0])->toArray();

        $rooms = $this->fetchTable('MRoomInfo')->find('list', [
            'keyField'   => 'i_id_room',
            'valueField' => 'c_room_name',
        ])->toArray();

        $this->nameMasker = PersonalNameMasker::fromNameLists($this->userTokenizer, $users, $rooms);

        return $this->nameMasker;
    }

    /**
     * Groq API を非ストリーミングで呼び出して回答テキストを返す。
     *
     * @param list<array{role: string, content: string}> $messages
     * @param string $apiKey
     * @return string
     * @throws \RuntimeException API呼び出し失敗時
     */
    private function callGroq(array $messages, string $apiKey): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::AI_ENDPOINT,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'model'       => self::AI_MODEL,
                'messages'    => $messages,
                'temperature' => 0.7,
            ]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SEC,
            CURLOPT_TIMEOUT        => 60,
        ]);

        $startedAt = microtime(true);
        $result    = curl_exec($ch);
        $duration  = microtime(true) - $startedAt;
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);

        Log::info(sprintf(
            'AI Groq call: status=%d duration=%.3fs model=%s',
            $httpCode,
            $duration,
            self::AI_MODEL
        ));

        if ($result === false || $curlError !== '') {
            throw new \RuntimeException('curl error: ' . $curlError);
        }

        if ($httpCode >= 400) {
            throw new \RuntimeException(
                sprintf('Groq HTTP %d: %s', $httpCode, GroqClient::extractApiError((string)$result)),
                $httpCode
            );
        }

        $json    = json_decode((string)$result, true);
        $content = $json['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || $content === '') {
            throw new \RuntimeException(
                'Groq response has no content: ' . mb_substr((string)$result, 0, 300)
            );
        }

        return $content;
    }

    /**
     * Groq API をストリーミングで呼び出し、SSE チャンクを標準出力に書き出す。
     *
     * @param list<array{role: string, content: string}> $apiMessages
     * @param string $apiKey
     * @param string $fullResponse 蓄積された応答テキスト（参照渡し）
     * @return bool curl 成功時 true
     */
    private function streamFromGroq(array $apiMessages, string $apiKey, string &$fullResponse): bool
    {
        $errorBody  = '';
        $lineBuffer = '';
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::AI_ENDPOINT,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'model'       => self::AI_MODEL,
                'messages'    => $apiMessages,
                'temperature' => 0.7,
                'stream'      => true,
            ]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SEC,
            CURLOPT_WRITEFUNCTION  => function ($ch, string $data) use (&$fullResponse, &$errorBody, &$lineBuffer): int {
                // 4xx/5xx のボディは SSE ではなく JSON エラーのため、クライアントへ流さず蓄積してログに使う
                $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($status >= 400) {
                    $errorBody .= $data;

                    return strlen($data);
                }

                // cURL は SSE の行境界を跨いでコールバックを呼ぶことがあるため、
                // 前回の未完了行と結合してから改行単位で処理する
                $lineBuffer .= $data;
                $lines       = explode("\n", $lineBuffer);
                $lineBuffer  = (string)array_pop($lines);

                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || !str_starts_with($trimmed, 'data: ')) {
                        continue;
                    }
                    $payload = substr($trimmed, 6);
                    if ($payload === '[DONE]') {
                        echo "data: [DONE]\n\n";
                        flush();
                        continue;
                    }
                    $decoded = json_decode($payload, true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    // 推論型モデル（gpt-oss等）は思考中に空のcontentを大量に送るため、空チャンクは転送しない
                    $content = $decoded['choices'][0]['delta']['content'] ?? null;
                    if ($content !== null && $content !== '') {
                        $fullResponse .= $content;
                        echo 'data: ' . json_encode(
                            ['content' => $content],
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        ) . "\n\n";
                        flush();
                    }
                }
                return strlen($data);
            },
            CURLOPT_TIMEOUT        => 60,
        ]);

        $startedAt  = microtime(true);
        $execResult = curl_exec($ch);
        $duration   = microtime(true) - $startedAt;
        $httpCode   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError  = curl_error($ch);

        Log::info(sprintf(
            'AI Groq stream: status=%d duration=%.3fs model=%s response_length=%d',
            $httpCode,
            $duration,
            self::AI_MODEL,
            mb_strlen($fullResponse)
        ));

        if ($execResult === false || $curlError !== '') {
            Log::error('AI stream curl error: ' . $curlError);
            $this->emitSseError('通信エラーが発生しました。');

            return false;
        }

        if ($httpCode >= 400) {
            Log::error(sprintf(
                'AI stream HTTP %d: %s',
                $httpCode,
                GroqClient::extractApiError($errorBody)
            ));
            $this->emitSseError(
                $httpCode === 429 ? self::RATE_LIMIT_MESSAGE : '通信エラーが発生しました。'
            );

            return false;
        }

        return true;
    }

    /**
     * SSE 形式でエラーメッセージをクライアントへ送出する。
     *
     * @param string $message ユーザー向けメッセージ
     * @return void
     */
    private function emitSseError(string $message): void
    {
        echo 'data: ' . json_encode(['error' => $message], JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    }
}
