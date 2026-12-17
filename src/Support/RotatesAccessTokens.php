<?php

declare(strict_types=1);

namespace Goletter\Docs\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * 多 Access Token 轮询：当前 token 鉴权失败时切换下一个，直到全部试完。
 *
 * 成功后粘滞在当前可用 token。支持：
 * - string：单个 token
 * - list&lt;string&gt;：token 池，失败切换
 */
trait RotatesAccessTokens
{
    /** @var list<string> */
    protected array $accessTokens = [];

    protected int $tokenIndex = 0;

    protected string $accessToken = '';

    /**
     * @param string|list<string> $accessToken
     */
    protected function bootstrapAccessTokens(string|array $accessToken): void
    {
        $list = is_array($accessToken) ? $accessToken : [$accessToken];
        $normalized = [];
        foreach ($list as $token) {
            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }
            if (! in_array($token, $normalized, true)) {
                $normalized[] = $token;
            }
        }

        if ($normalized === []) {
            $normalized = [is_string($accessToken) ? (string) $accessToken : ''];
        }

        // 列表未变则保留粘滞 index
        if ($normalized === $this->accessTokens) {
            $this->syncCurrentAccessToken();

            return;
        }

        $this->accessTokens = $normalized;
        $this->tokenIndex = 0;
        $this->syncCurrentAccessToken();
    }

    protected function syncCurrentAccessToken(): void
    {
        $this->accessToken = $this->accessTokens[$this->tokenIndex] ?? '';
    }

    /**
     * @return list<string>
     */
    public function getAccessTokens(): array
    {
        return $this->accessTokens;
    }

    public function getAccessToken(): string
    {
        return $this->accessToken;
    }

    public function getAccessTokenIndex(): int
    {
        return $this->tokenIndex;
    }

    /**
     * @param string|list<string> $accessToken
     */
    public function setAccessTokens(string|array $accessToken): static
    {
        $this->bootstrapAccessTokens($accessToken);

        return $this;
    }

    /**
     * 从当前 index 起依次尝试；鉴权失败则下一个，全部失败抛最后一次异常。
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    protected function withTokenFailover(callable $operation): mixed
    {
        $count = count($this->accessTokens);
        if ($count <= 1) {
            return $operation();
        }

        $start = $this->tokenIndex;
        $last = null;

        for ($i = 0; $i < $count; ++$i) {
            $this->tokenIndex = ($start + $i) % $count;
            $this->syncCurrentAccessToken();

            try {
                return $operation();
            } catch (Throwable $e) {
                $last = $e;
                if ($i === $count - 1 || ! $this->shouldFailoverAccessToken($e)) {
                    throw $e;
                }
                $this->onAccessTokenFailover($e, $this->accessToken, $i + 1, $count);
            }
        }

        throw $last ?? new \RuntimeException('Access token failover exhausted');
    }

    /**
     * 是否因该异常切换下一个 token。
     * 默认：鉴权失效；网络/代理失败不切换 token（交给代理层）。
     */
    protected function shouldFailoverAccessToken(Throwable $e): bool
    {
        if ($e instanceof ConnectException) {
            return false;
        }
        if ($e instanceof RequestException && $e->getResponse() === null) {
            return false;
        }

        $previous = $e->getPrevious();
        if ($previous instanceof ConnectException) {
            return false;
        }
        if ($previous instanceof RequestException && $previous->getResponse() === null) {
            return false;
        }

        $class = $e::class;
        if (str_contains($class, 'TokenExpired')) {
            return true;
        }

        if (str_contains($class, 'ApiException') && (int) $e->getCode() === 401) {
            return true;
        }

        $message = strtolower($e->getMessage());
        foreach (['unauthenticated', 'invalid credentials', 'token expired', 'invalid_grant', 'invalid_token'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function onAccessTokenFailover(
        Throwable $e,
        string $failedToken,
        int $tried,
        int $total
    ): void {
    }
}
