<?php

declare(strict_types=1);

namespace Goletter\Docs\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * 多 HTTP/SOCKS 代理轮询：当前代理连接失败时切换下一个，直到全部试完。
 *
 * 成功后粘滞在当前可用代理。支持：
 * - string：单个代理
 * - list&lt;string&gt;：代理池，失败切换
 * - associative array：Guzzle 协议映射（如 ['http'=>..., 'https'=>...]），不轮询
 */
trait RotatesProxies
{
    /** @var list<string> */
    protected array $proxies = [];

    protected int $proxyIndex = 0;

    protected ?string $proxy = null;

    /** @var null|array<string, string> Guzzle 静态 proxy map，不参与轮询 */
    protected ?array $staticProxyMap = null;

    /**
     * @param null|string|list<string>|array<string, string> $proxy
     */
    protected function bootstrapProxies(string|array|null $proxy): void
    {
        $this->proxies = [];
        $this->proxyIndex = 0;
        $this->proxy = null;
        $this->staticProxyMap = null;

        if ($proxy === null) {
            return;
        }

        if (is_string($proxy)) {
            $proxy = trim($proxy);
            if ($proxy !== '') {
                $this->proxies = [$proxy];
                $this->syncCurrentProxy();
            }

            return;
        }

        if ($proxy === []) {
            return;
        }

        // Guzzle 协议映射：['http' => '...', 'https' => '...']
        if (! array_is_list($proxy)) {
            $this->staticProxyMap = $proxy;

            return;
        }

        foreach ($proxy as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (! in_array($item, $this->proxies, true)) {
                $this->proxies[] = $item;
            }
        }
        $this->syncCurrentProxy();
    }

    protected function syncCurrentProxy(): void
    {
        $this->proxy = $this->proxies[$this->proxyIndex] ?? null;
    }

    /**
     * 供 Guzzle 使用的 proxy 配置。
     *
     * @return null|string|array<string, string>
     */
    protected function resolveGuzzleProxy(): string|array|null
    {
        if ($this->staticProxyMap !== null) {
            return $this->staticProxyMap;
        }

        return $this->proxy;
    }

    /**
     * @return list<string>
     */
    public function getProxies(): array
    {
        return $this->proxies;
    }

    public function getProxy(): ?string
    {
        return $this->proxy;
    }

    public function getProxyIndex(): int
    {
        return $this->proxyIndex;
    }

    /**
     * @param null|string|list<string>|array<string, string> $proxy
     */
    public function setProxies(string|array|null $proxy): static
    {
        $this->bootstrapProxies($proxy);
        if (method_exists($this, 'rebuildHttpClient')) {
            $this->rebuildHttpClient();
        }

        return $this;
    }

    /**
     * @param null|string|array $proxy
     */
    public static function isUsableProxy(string|array|null $proxy): bool
    {
        if ($proxy === null) {
            return false;
        }
        if (is_string($proxy)) {
            return trim($proxy) !== '';
        }

        return $proxy !== [];
    }

    /**
     * @param null|string|array $proxy
     */
    public static function isSocksProxy(string|array|null $proxy): bool
    {
        if (is_string($proxy)) {
            return (bool) preg_match('#^socks5#i', trim($proxy));
        }
        if (! is_array($proxy) || $proxy === []) {
            return false;
        }
        foreach ($proxy as $value) {
            if (is_string($value) && preg_match('#^socks5#i', trim($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 从当前 index 起依次尝试；网络/代理失败则下一个。
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    protected function withProxyFailover(callable $operation): mixed
    {
        $count = count($this->proxies);
        if ($count <= 1) {
            return $operation();
        }

        $start = $this->proxyIndex;
        $last = null;

        for ($i = 0; $i < $count; ++$i) {
            $this->proxyIndex = ($start + $i) % $count;
            $this->syncCurrentProxy();
            if (method_exists($this, 'rebuildHttpClient')) {
                $this->rebuildHttpClient();
            }

            try {
                return $operation();
            } catch (Throwable $e) {
                $last = $e;
                if ($i === $count - 1 || ! $this->shouldFailoverProxy($e)) {
                    throw $e;
                }
                $this->onProxyFailover($e, (string) $this->proxy, $i + 1, $count);
            }
        }

        throw $last ?? new \RuntimeException('Proxy failover exhausted');
    }

    /**
     * 是否因该异常切换下一个代理（连接失败、无响应等）。
     */
    protected function shouldFailoverProxy(Throwable $e): bool
    {
        if ($e instanceof ConnectException) {
            return true;
        }

        if ($e instanceof RequestException && $e->getResponse() === null) {
            return true;
        }

        $previous = $e->getPrevious();
        if ($previous instanceof ConnectException) {
            return true;
        }
        if ($previous instanceof RequestException && $previous->getResponse() === null) {
            return true;
        }

        $message = strtolower($e->getMessage());
        foreach (['curl error 7', 'curl error 28', 'curl error 35', 'connection timed out', 'failed to connect', 'proxy'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function onProxyFailover(
        Throwable $e,
        string $failedProxy,
        int $tried,
        int $total
    ): void {
    }
}
