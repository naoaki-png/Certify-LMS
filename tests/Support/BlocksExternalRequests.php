<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Providers\GoogleCalendarServiceProvider;
use Closure;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface as StripeHttpClient;

/**
 * モックしていない外部通信を止めて、テストを失敗させる。
 *
 * 連携ごとに通信のしかたが違うため、3 つの入口をそれぞれふさぐ。
 *
 * - Laravel の HTTP クライアント(Gemini): `Http::preventStrayRequests()`
 * - Google の SDK: 渡す HTTP クライアントを差し替える(`Http::fake()` では止まらない)
 * - Stripe の SDK: SDK が使う HTTP クライアントを差し替える(同上)
 */
trait BlocksExternalRequests
{
    /** @var list<string> 止めた通信の宛先 */
    private array $blockedRequests = [];

    protected function blockExternalRequests(): void
    {
        $this->blockedRequests = [];
        $block = function (string $url): never {
            $this->blockedRequests[] = $url;

            throw new RuntimeException('モックしていない外部通信です: '.$url);
        };

        $this->blockLaravelHttpClient();
        $this->app->instance(GoogleCalendarServiceProvider::HTTP_CLIENT, new HttpClient([
            'handler' => HandlerStack::create(fn (RequestInterface $request) => $block((string) $request->getUri())),
        ]));
        ApiRequestor::setHttpClient($this->blockedStripeClient($block));
    }

    protected function assertNoExternalRequests(): void
    {
        $this->assertSame([], $this->blockedRequests, 'モックしていない外部通信が発生しました。');
    }

    /**
     * 止める仕組みそのものを確かめるテスト用。止めた宛先を返し、記録を空にする。
     *
     * @return list<string>
     */
    protected function pullBlockedRequests(): array
    {
        $blocked = $this->blockedRequests;
        $this->blockedRequests = [];

        return $blocked;
    }

    private function blockLaravelHttpClient(): void
    {
        Http::preventStrayRequests();
        Http::globalMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            try {
                return $handler($request, $options);
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), 'without a matching fake')) {
                    $this->blockedRequests[] = (string) $request->getUri();
                }

                throw $e;
            }
        });
    }

    private function blockedStripeClient(Closure $block): StripeHttpClient
    {
        return new class($block) implements StripeHttpClient
        {
            public function __construct(private readonly Closure $block) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                ($this->block)($absUrl);
            }
        };
    }
}
