<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\Nacos\Cases\Provider;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Hyperf\Nacos\Application;
use Hyperf\Nacos\Config;
use Hyperf\Nacos\Provider\ConfigProvider as V1ConfigProvider;
use Hyperf\Nacos\Provider\V2\ConfigProvider as V2ConfigProvider;
use Hyperf\Nacos\Provider\V3\ConfigProvider as V3ConfigProvider;
use HyperfTest\Nacos\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../../AbstractTestCase.php';

/**
 * Nacos 3.3 V3 ConfigProvider 协议契约：
 * - get/set/delete 使用 groupName / namespaceId（不再发送 group / tenant）；
 * - GET 200 的 JSON 信封 `{code,data:{content},message}` 归一化为原始配置正文；
 * - 非信封/非 200/普通 JSON 配置原样返回；V1/V2 参数保持旧键。
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class NacosConfigV3Test extends AbstractTestCase
{
    public function testSetUsesGroupNameAndNamespaceIdFormParams(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [new Response(200, [], 'ok')]);

        self::assertInstanceOf(V3ConfigProvider::class, $application->config);
        $response = $application->config->set('data-id', 'MY_GROUP', 'A: 1', 'yaml', 'MY_NS');

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $requests);
        $request = $requests[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/nacos/v3/admin/cs/config', $request->getUri()->getPath());

        parse_str((string) $request->getBody(), $form);
        self::assertSame('data-id', $form['dataId'] ?? null);
        self::assertSame('MY_GROUP', $form['groupName'] ?? null);
        self::assertSame('MY_NS', $form['namespaceId'] ?? null);
        self::assertSame('yaml', $form['type'] ?? null);
        self::assertSame('A: 1', $form['content'] ?? null);
        self::assertArrayNotHasKey('group', $form);
        self::assertArrayNotHasKey('tenant', $form);
    }

    public function testGetUsesGroupNameAndNamespaceIdQueryAndUnwrapsEnvelope(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [
            new Response(200, ['X-Test' => 'yes', 'Content-Length' => '999'], '{"code":0,"data":{"content":"A: 1\n"},"message":""}'),
        ]);

        $response = $application->config->get('data-id', 'MY_GROUP', 'MY_NS');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("A: 1\n", (string) $response->getBody());
        self::assertSame('yes', $response->getHeaderLine('X-Test'), '归一化保留其他响应头');
        self::assertSame((string) strlen("A: 1\n"), $response->getHeaderLine('Content-Length'), 'Content-Length 按新正文长度更新');
        self::assertCount(1, $requests);

        $request = $requests[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/nacos/v3/admin/cs/config', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('data-id', $query['dataId'] ?? null);
        self::assertSame('MY_GROUP', $query['groupName'] ?? null);
        self::assertSame('MY_NS', $query['namespaceId'] ?? null);
        self::assertArrayNotHasKey('group', $query);
        self::assertArrayNotHasKey('tenant', $query);
    }

    public function testGetUnwrappedEnvelopeDoesNotAddContentLengthWhenAbsent(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [
            new Response(200, [], '{"code":0,"data":{"content":"A: 1\n"},"message":""}'),
        ]);

        $response = $application->config->get('data-id', 'MY_GROUP', 'MY_NS');

        self::assertSame("A: 1\n", (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Length'), '原响应无 Content-Length 时不新增');
    }

    public function testGetRewindsSeekableBodyStreamForRawNonEnvelopeResponses(): void
    {
        foreach (["A: 1\n", '{"data":{"content":"inner"}}'] as $rawBody) {
            $requests = [];
            $application = $this->makeApplication($requests, [new Response(200, [], $rawBody)]);
            $response = $application->config->get('data-id', 'MY_GROUP', 'MY_NS');

            $stream = $response->getBody();
            self::assertTrue($stream->isSeekable());
            self::assertSame($rawBody, $stream->getContents(), '原样返回后流指针必须回到开头');
            $stream->rewind();
            self::assertSame($rawBody, $stream->getContents(), '可再次完整读取');
        }
    }

    public function testDeleteUsesGroupNameAndNamespaceIdQueryParams(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [new Response(200, [], 'ok')]);

        $response = $application->config->delete('data-id', 'MY_GROUP', 'MY_NS');

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $requests);
        $request = $requests[0]['request'];
        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('/nacos/v3/admin/cs/config', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('data-id', $query['dataId'] ?? null);
        self::assertSame('MY_GROUP', $query['groupName'] ?? null);
        self::assertSame('MY_NS', $query['namespaceId'] ?? null);
        self::assertArrayNotHasKey('group', $query);
        self::assertArrayNotHasKey('tenant', $query);
    }

    public function testV3OmitsNullOptionalParameters(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [
            new Response(200, [], '{"code":0,"data":{"content":"raw"},"message":""}'),
            new Response(200, [], 'ok'),
        ]);

        $application->config->get('data-id', 'MY_GROUP');
        parse_str($requests[0]['request']->getUri()->getQuery(), $query);
        self::assertArrayHasKey('groupName', $query);
        self::assertArrayNotHasKey('namespaceId', $query);

        $application->config->set('data-id', 'MY_GROUP', 'content');
        parse_str((string) $requests[1]['request']->getBody(), $form);
        self::assertArrayHasKey('groupName', $form);
        self::assertArrayNotHasKey('namespaceId', $form);
        self::assertArrayNotHasKey('type', $form);
    }

    #[DataProvider('envelopeContentProvider')]
    public function testGetUnwrapsEnvelopeContentOnce(string $content): void
    {
        $requests = [];
        $envelope = json_encode(
            ['code' => 0, 'data' => ['content' => $content], 'message' => ''],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $application = $this->makeApplication($requests, [new Response(200, [], (string) $envelope)]);

        $response = $application->config->get('data-id', 'MY_GROUP', 'MY_NS');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($content, (string) $response->getBody());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function envelopeContentProvider(): array
    {
        return [
            'yaml' => ["A: 1\n"],
            'json' => ['{"id":1,"name":"demo"}'],
            'xml' => ['<root><id>1</id></root>'],
            'text' => ['Hello World'],
            'empty' => [''],
            'envelope-like content remains raw string' => ['{"code":0,"data":{"content":"inner"},"message":""}'],
        ];
    }

    #[DataProvider('nonEnvelopeProvider')]
    public function testGetReturnsRawBodyForNonEnvelopeResponses(int $status, string $body): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [new Response($status, [], $body)]);

        $response = $application->config->get('data-id', 'MY_GROUP', 'MY_NS');

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($body, (string) $response->getBody());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function nonEnvelopeProvider(): array
    {
        return [
            'plain yaml body' => [200, "A: 1\n"],
            'plain json config with data.content but no code/message' => [200, '{"data":{"content":"inner"}}'],
            'message-only json with data.content is not an envelope' => [200, '{"message":"hi","data":{"content":"inner"}}'],
            'code-only json with data.content is not an envelope' => [200, '{"code":0,"data":{"content":"inner"}}'],
            'json config with code and non-string data.content' => [200, '{"code":0,"data":{"content":{"nested":true}},"message":""}'],
            'json config with code and scalar data' => [200, '{"code":0,"data":"hello","message":""}'],
            'invalid json body' => [200, 'not-json{'],
            'non 200 envelope shaped body' => [404, '{"code":0,"data":{"content":"inner"},"message":""}'],
            'code with root content but no data array' => [200, '{"code":0,"content":"x"}'],
        ];
    }

    public function testListenerAcceptsV3AndLegacyOptionKeys(): void
    {
        $requests = [];
        $application = $this->makeApplication($requests, [
            new Response(200, [], 'ok'),
            new Response(200, [], 'ok'),
        ]);

        $application->config->listener([
            'dataId' => 'data-id',
            'group' => 'MY_GROUP',
            'contentMD5' => 'abc',
            'tenant' => 'MY_NS',
        ]);
        $application->config->listener([
            'dataId' => 'data-id',
            'groupName' => 'MY_GROUP',
            'contentMD5' => 'abc',
            'namespaceId' => 'MY_NS',
        ]);

        self::assertCount(2, $requests);
        foreach ($requests as $entry) {
            $request = $entry['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame('/nacos/v3/admin/cs/config/listener', $request->getUri()->getPath());
            parse_str($request->getUri()->getQuery(), $query);
            self::assertSame(
                'data-id' . "\x02" . 'MY_GROUP' . "\x02" . 'abc' . "\x02" . 'MY_NS' . "\x01",
                $query['Listening-Configs'] ?? null
            );
        }
    }

    public function testGetMseSignHeadersSupportsV3AndLegacyKeys(): void
    {
        $config = new Config(['access_key' => 'ak', 'access_secret' => 'secret']);
        $application = new Application($config);
        $provider = new class($application, $config) extends V3ConfigProvider {
            /**
             * @param array<string, mixed> $data
             * @return array<string, mixed>
             */
            public function sign(array $data, string $secret): array
            {
                return $this->getMseSignHeaders($data, $secret);
            }
        };

        $v3 = $provider->sign(['groupName' => 'MY_GROUP', 'namespaceId' => 'MY_NS'], 'secret');
        $legacy = $provider->sign(['group' => 'MY_GROUP', 'tenant' => 'MY_NS'], 'secret');

        self::assertSame(
            base64_encode(hash_hmac('sha1', 'MY_NS+MY_GROUP+' . $v3['timeStamp'], 'secret', true)),
            $v3['Spas-Signature']
        );
        self::assertSame(
            base64_encode(hash_hmac('sha1', 'MY_NS+MY_GROUP+' . $legacy['timeStamp'], 'secret', true)),
            $legacy['Spas-Signature']
        );
    }

    public function testV1AndV2ProvidersKeepLegacyParameters(): void
    {
        $v1Requests = [];
        $v1 = $this->makeApplication($v1Requests, [new Response(200, [], 'A: 1')], '1.0');
        self::assertInstanceOf(V1ConfigProvider::class, $v1->config);
        $v1Response = $v1->config->get('data-id', 'MY_GROUP', 'MY_NS');
        self::assertSame('A: 1', (string) $v1Response->getBody());
        self::assertSame('/nacos/v1/cs/configs', $v1Requests[0]['request']->getUri()->getPath());
        parse_str($v1Requests[0]['request']->getUri()->getQuery(), $v1Query);
        self::assertSame('MY_GROUP', $v1Query['group'] ?? null);
        self::assertSame('MY_NS', $v1Query['tenant'] ?? null);
        self::assertArrayNotHasKey('groupName', $v1Query);
        self::assertArrayNotHasKey('namespaceId', $v1Query);

        $v2Requests = [];
        $v2 = $this->makeApplication($v2Requests, [
            new Response(200, [], 'A: 1'),
            new Response(200, [], 'ok'),
        ], '2.0');
        self::assertInstanceOf(V2ConfigProvider::class, $v2->config);
        $v2->config->get('data-id', 'MY_GROUP', 'MY_NS');
        self::assertSame('/nacos/v2/cs/config', $v2Requests[0]['request']->getUri()->getPath());
        parse_str($v2Requests[0]['request']->getUri()->getQuery(), $v2Query);
        self::assertSame('MY_GROUP', $v2Query['group'] ?? null);
        self::assertSame('MY_NS', $v2Query['tenant'] ?? null);
        self::assertArrayNotHasKey('groupName', $v2Query);
        self::assertArrayNotHasKey('namespaceId', $v2Query);

        $v2->config->set('data-id', 'MY_GROUP', 'content', 'yaml', 'MY_NS');
        parse_str((string) $v2Requests[1]['request']->getBody(), $v2Form);
        self::assertSame('MY_GROUP', $v2Form['group'] ?? null);
        self::assertSame('MY_NS', $v2Form['tenant'] ?? null);
        self::assertArrayNotHasKey('groupName', $v2Form);
        self::assertArrayNotHasKey('namespaceId', $v2Form);
    }

    /**
     * @param list<array{request: RequestInterface, options: array<string, mixed>}> $requests
     * @param list<ResponseInterface> $responses
     */
    private function makeApplication(array &$requests, array $responses, string $version = '3.3'): Application
    {
        $queue = $responses;

        return new Application(new Config([
            'version' => $version,
            'guzzle_config' => [
                'headers' => ['charset' => 'UTF-8'],
                'http_errors' => false,
                'handler' => static function (RequestInterface $request, array $options) use (&$requests, &$queue) {
                    $requests[] = ['request' => $request, 'options' => $options];
                    $response = array_shift($queue) ?? new Response(200, [], 'ok');

                    return new FulfilledPromise($response);
                },
            ],
        ]));
    }
}
