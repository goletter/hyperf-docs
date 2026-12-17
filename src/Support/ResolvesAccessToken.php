<?php

declare(strict_types=1);

namespace Goletter\Docs\Support;

use InvalidArgumentException;

trait ResolvesAccessToken
{
    use RotatesAccessTokens;

    /**
     * 解析单个 access_token（withAccessTokenFailover 后 payload 已是 string）.
     *
     * @param array{access_token?: string|list<string>, open_id?: string|list<string>, user_id?: string|list<string>} $token
     */
    protected function accessToken(array $token): string
    {
        $raw = $token['access_token'] ?? '';
        if (is_array($raw)) {
            $accessToken = (string) ($raw[$this->tokenIndex] ?? $raw[0] ?? '');
        } else {
            $accessToken = (string) $raw;
        }
        if ($accessToken === '') {
            throw new InvalidArgumentException('token.access_token is required.');
        }

        return $accessToken;
    }

    /**
     * @param array{access_token?: string|list<string>, open_id?: string|list<string>, user_id?: string|list<string>} $token
     */
    protected function openId(array $token): string
    {
        $raw = $token['open_id'] ?? $token['user_id'] ?? '';
        if (is_array($raw)) {
            $openId = (string) ($raw[$this->tokenIndex] ?? $raw[0] ?? '');
        } else {
            $openId = (string) $raw;
        }
        if ($openId === '') {
            throw new InvalidArgumentException('token.open_id (or user_id) is required for Tencent Docs.');
        }

        return $openId;
    }

    /**
     * 多 token 失败切换：access_token 可为 string 或 list。
     * 腾讯 open_id 可为与 access_token 等长的 list，按同一 index 配对。
     *
     * @param array{access_token?: string|list<string>, open_id?: string|list<string>, user_id?: string|list<string>} $token
     * @param callable(array): mixed $operation 接收已解析为单 token 的 payload
     */
    protected function withAccessTokenFailover(array $token, callable $operation): mixed
    {
        $raw = $token['access_token'] ?? '';
        $this->bootstrapAccessTokens(is_string($raw) || is_array($raw) ? $raw : '');

        return $this->withTokenFailover(function () use ($token, $operation) {
            $resolved = $token;
            $resolved['access_token'] = $this->getAccessToken();

            foreach (['open_id', 'user_id'] as $key) {
                if (! isset($token[$key]) || ! is_array($token[$key])) {
                    continue;
                }
                $list = array_values($token[$key]);
                $resolved[$key] = (string) ($list[$this->tokenIndex] ?? $list[0] ?? '');
            }

            return $operation($resolved);
        });
    }
}
