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

namespace Hyperf\Nacos\Provider\V3;

use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Hyperf\Nacos\AbstractProvider;
use JetBrains\PhpStorm\ArrayShape;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

use function array_key_exists;
use function is_array;
use function is_string;
use function json_decode;
use function json_last_error;
use function strlen;

class ConfigProvider extends AbstractProvider
{
    public const WORD_SEPARATOR = "\x02";

    public const LINE_SEPARATOR = "\x01";

    public function get(string $dataId, string $group, ?string $tenant = null): ResponseInterface
    {
        $response = $this->request('GET', 'nacos/v3/admin/cs/config', [
            RequestOptions::QUERY => $this->filter([
                'dataId' => $dataId,
                'groupName' => $group,
                'namespaceId' => $tenant,
            ]),
        ]);

        return self::normalizeGetResponse($response);
    }

    public function set(string $dataId, string $group, string $content, ?string $type = null, ?string $tenant = null): ResponseInterface
    {
        return $this->request('POST', 'nacos/v3/admin/cs/config', [
            RequestOptions::FORM_PARAMS => $this->filter([
                'dataId' => $dataId,
                'groupName' => $group,
                'namespaceId' => $tenant,
                'type' => $type,
                'content' => $content,
            ]),
        ]);
    }

    public function delete(string $dataId, string $group, ?string $tenant = null): ResponseInterface
    {
        return $this->request('DELETE', 'nacos/v3/admin/cs/config', [
            RequestOptions::QUERY => $this->filter([
                'dataId' => $dataId,
                'groupName' => $group,
                'namespaceId' => $tenant,
            ]),
        ]);
    }

    public function listener(
        #[ArrayShape([
            'dataId' => 'string',
            'group' => 'string',
            'groupName' => 'string',
            'contentMD5' => 'string', // md5(file_get_contents($configPath))
            'tenant' => 'string',
            'namespaceId' => 'string',
        ])]
        array $options = []
    ): ResponseInterface {
        $group = $options['groupName'] ?? $options['group'] ?? null;
        $namespaceId = $options['namespaceId'] ?? $options['tenant'] ?? null;
        $config = ($options['dataId'] ?? null) . self::WORD_SEPARATOR
            . $group . self::WORD_SEPARATOR
            . ($options['contentMD5'] ?? null) . self::WORD_SEPARATOR
            . $namespaceId . self::LINE_SEPARATOR;
        return $this->request('POST', 'nacos/v3/admin/cs/config/listener', [
            RequestOptions::QUERY => [
                'Listening-Configs' => $config,
            ],
            RequestOptions::HEADERS => [
                'Long-Pulling-Timeout' => 30,
            ],
        ]);
    }

    /**
     * 将 Nacos 3.3 V3 GET 的 JSON 信封 `{code,data:{content},message}` 归一化为原始配置正文。
     *
     * 仅当 HTTP 200、响应体为 JSON 对象、同时包含 `code` 与 `message` 信封键、且 `data` 为数组
     * 且 `data['content']` 为 string 时才解包；其他情况（普通 JSON/YAML/文本配置、非 200、
     * 非法 JSON）原样返回并恢复可定位流指针，避免误解析用户配置。保留原响应状态/头/reason/version，
     * 若原响应带 `Content-Length` 则按新正文长度更新。
     */
    public static function normalizeGetResponse(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $stream = $response->getBody();
        $body = (string) $stream;
        if ($body === '') {
            return $response;
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            self::rewindBody($stream);
            return $response;
        }

        if (! array_key_exists('code', $decoded) || ! array_key_exists('message', $decoded)) {
            self::rewindBody($stream);
            return $response;
        }

        $data = $decoded['data'] ?? null;
        if (! is_array($data) || ! array_key_exists('content', $data) || ! is_string($data['content'])) {
            self::rewindBody($stream);
            return $response;
        }

        $content = $data['content'];
        $normalized = $response->withBody(Utils::streamFor($content));
        if ($response->hasHeader('Content-Length')) {
            $normalized = $normalized->withHeader('Content-Length', (string) strlen($content));
        }

        return $normalized;
    }

    /**
     * 读完响应体后回卷可定位流，避免原样返回时流指针停在末尾导致后续读取为空。
     */
    private static function rewindBody(StreamInterface $stream): void
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
    }
}
