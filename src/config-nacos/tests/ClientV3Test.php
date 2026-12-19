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

namespace HyperfTest\ConfigNacos;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Hyperf\ConfigNacos\Client;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

require_once __DIR__ . '/ContainerStub.php';
require_once __DIR__ . '/HandlerMockery.php';

/**
 * Nacos 3.3 V3 协议形状的 pull 契约测试（无真实网络）：
 * - V3 GET 请求带 groupName / namespaceId；
 * - JSON 信封 `data.content` 经 V3 ConfigProvider 归一化后由 Client 按 type 解码；
 * - 仅解包一次（普通 JSON 配置不被二次解析）；V1 旧参数保持。
 *
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class ClientV3Test extends TestCase
{
    public function testV3PullDecodesEnvelopeForJsonYamlXmlText(): void
    {
        $requests = [];
        $contents = [
            'json' => '{"id":1,"name":"demo"}',
            'yaml' => "a: 1\nb:\n  - one\n  - two\n",
            'xml' => '<root><id>1</id><name>demo</name></root>',
            'text' => 'Hello World',
        ];
        $listenerConfig = [
            'nacos_config' => ['data_id' => 'json', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'json'],
            'nacos_config.yaml' => ['data_id' => 'yaml', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'yaml'],
            'nacos_config.xml' => ['data_id' => 'xml', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'xml'],
            'nacos_config.text' => ['data_id' => 'text', 'group' => 'G1', 'tenant' => 'NS1'],
        ];
        $container = ContainerStub::getContainer($this->handler($requests, $contents), '3.3', $listenerConfig);
        $client = new Client($container);

        $data = $client->pull();

        self::assertSame([
            'nacos_config' => ['id' => 1, 'name' => 'demo'],
            'nacos_config.yaml' => ['a' => 1, 'b' => ['one', 'two']],
            'nacos_config.xml' => ['id' => '1', 'name' => 'demo'],
            'nacos_config.text' => 'Hello World',
        ], $data);
        self::assertCount(4, $requests);
        foreach ($requests as $entry) {
            $request = $entry['request'];
            self::assertSame('GET', $request->getMethod());
            self::assertSame('/nacos/v3/admin/cs/config', $request->getUri()->getPath());
            parse_str($request->getUri()->getQuery(), $query);
            self::assertContains($query['dataId'] ?? null, ['json', 'yaml', 'xml', 'text']);
            self::assertSame('G1', $query['groupName'] ?? null);
            self::assertSame('NS1', $query['namespaceId'] ?? null);
            self::assertArrayNotHasKey('group', $query);
            self::assertArrayNotHasKey('tenant', $query);
        }
    }

    public function testV3PullDoesNotDoubleUnwrapEnvelopeLikeJsonConfig(): void
    {
        $requests = [];
        $content = '{"code":0,"data":{"content":"inner"},"message":""}';
        $listenerConfig = [
            'nested' => ['data_id' => 'nested', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'json'],
        ];
        $container = ContainerStub::getContainer($this->handler($requests, ['nested' => $content]), '3.3', $listenerConfig);
        $client = new Client($container);

        $data = $client->pull();

        self::assertSame([
            'nested' => ['code' => 0, 'data' => ['content' => 'inner'], 'message' => ''],
        ], $data, 'Client 不得对 provider 归一化后的正文做二次解包');
        self::assertCount(1, $requests);
        parse_str($requests[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('G1', $query['groupName'] ?? null);
        self::assertSame('NS1', $query['namespaceId'] ?? null);
    }

    public function testV3PullKeepsRawBodyForNonEnvelopeResponse(): void
    {
        $requests = [];
        $listenerConfig = [
            'raw' => ['data_id' => 'raw', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'json'],
        ];
        $container = ContainerStub::getContainer(
            $this->handler($requests, ['raw' => '{"id":9}'], false),
            '3.3',
            $listenerConfig
        );
        $client = new Client($container);

        self::assertSame(['raw' => ['id' => 9]], $client->pull());
        self::assertCount(1, $requests);
        self::assertSame('/nacos/v3/admin/cs/config', $requests[0]['request']->getUri()->getPath());
    }

    public function testV1PullStillUsesLegacyGroupAndTenant(): void
    {
        $requests = [];
        $contents = ['json' => '{"id":1}', 'text' => 'Hello World'];
        $listenerConfig = [
            'cfg_json' => ['data_id' => 'json', 'group' => 'G1', 'tenant' => 'NS1', 'type' => 'json'],
            'cfg_text' => ['data_id' => 'text', 'group' => 'G1', 'tenant' => 'NS1'],
        ];
        $container = ContainerStub::getContainer(
            $this->handler($requests, $contents, false),
            '1.0',
            $listenerConfig
        );
        $client = new Client($container);

        self::assertSame(['cfg_json' => ['id' => 1], 'cfg_text' => 'Hello World'], $client->pull());
        self::assertCount(2, $requests);
        foreach ($requests as $entry) {
            $request = $entry['request'];
            self::assertSame('/nacos/v1/cs/configs', $request->getUri()->getPath());
            parse_str($request->getUri()->getQuery(), $query);
            self::assertSame('G1', $query['group'] ?? null);
            self::assertSame('NS1', $query['tenant'] ?? null);
            self::assertArrayNotHasKey('groupName', $query);
            self::assertArrayNotHasKey('namespaceId', $query);
        }
    }

    /**
     * @param list<array{request: RequestInterface, options: array<string, mixed>}> $requests
     * @param array<string, string> $contents
     */
    private function handler(array &$requests, array $contents, bool $wrapEnvelope = true): callable
    {
        return static function (RequestInterface $request, array $options) use (&$requests, $contents, $wrapEnvelope) {
            $requests[] = ['request' => $request, 'options' => $options];
            parse_str($request->getUri()->getQuery(), $query);
            $dataId = (string) ($query['dataId'] ?? '');
            $content = $contents[$dataId] ?? '';
            $body = $wrapEnvelope
                ? (string) json_encode(['code' => 0, 'data' => ['content' => $content], 'message' => ''])
                : $content;

            return new FulfilledPromise(new Response(200, [], $body));
        };
    }
}
