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

namespace HyperfTest\ModelCache;

use DateInterval;
use Hyperf\Config\Config as HyperfConfig;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\DbConnection\Collector\TableCollector;
use Hyperf\ModelCache\Config;
use Hyperf\Support\Reflection\ClassInvoker;
use HyperfTest\ModelCache\Stub\ManagerStub;
use HyperfTest\ModelCache\Stub\NonHandler;
use HyperfTest\ModelCache\Stub\StdoutLogger;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class TtlJitterTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testConfigDefaultTtlJitter()
    {
        $config = new Config([], 'default');

        $this->assertSame(0.1, $config->getTtlJitter());
    }

    public function testConfigTtlJitterCanBeConfigured()
    {
        $this->assertSame(0.2, (new Config(['ttl_jitter' => 0.2], 'default'))->getTtlJitter());
        $this->assertSame(0.0, (new Config(['ttl_jitter' => 0], 'default'))->getTtlJitter());

        $config = new Config([], 'default');
        $this->assertSame($config, $config->setTtlJitter(0.3));
        $this->assertSame(0.3, $config->getTtlJitter());
    }

    public function testJitterTtlIsWithinExpectedRange()
    {
        $invoker = $this->createInvoker();

        $ttl = 604800;
        $min = (int) floor(0.9 * $ttl);
        $max = (int) ceil(1.1 * $ttl);

        for ($i = 0; $i < 1000; ++$i) {
            $value = $invoker->jitterTtl($ttl, 0.1);

            $this->assertIsInt($value);
            $this->assertGreaterThanOrEqual($min, $value);
            $this->assertLessThanOrEqual($max, $value);
        }
    }

    public function testJitterTtlSpreadsValues()
    {
        $invoker = $this->createInvoker();

        $values = [];
        for ($i = 0; $i < 1000; ++$i) {
            $values[$invoker->jitterTtl(604800, 0.1)] = true;
        }

        $this->assertGreaterThan(1, count($values));
    }

    public function testJitterTtlDisabledIsExact()
    {
        $invoker = $this->createInvoker();

        $this->assertSame(604800, $invoker->jitterTtl(604800, 0.0));
    }

    public function testJitterTtlReturnsDateIntervalUnchanged()
    {
        $invoker = $this->createInvoker();

        $interval = new DateInterval('PT1H');
        $this->assertSame($interval, $invoker->jitterTtl($interval, 0.1));
    }

    protected function createInvoker(): ClassInvoker
    {
        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->once()->with(StdoutLoggerInterface::class)->andReturn(new StdoutLogger());
        $container->shouldReceive('get')->once()->with(ConfigInterface::class)->andReturn(new HyperfConfig($this->getConfig()));
        $container->shouldReceive('make')->with(ContainerInterface::class)->andReturn($container);
        $container->shouldReceive('get')->with(EventDispatcherInterface::class)->andReturn(null);
        $container->shouldReceive('get')->with(TableCollector::class)->andReturn(new TableCollector());

        ApplicationContext::setContainer($container);

        return new ClassInvoker(new ManagerStub($container));
    }

    protected function getConfig(): array
    {
        return [
            'databases' => [
                'default' => [
                    'cache' => [
                        'handler' => NonHandler::class,
                        'cache_key' => 'mc:%s:m:%s:%s:%s',
                        'prefix' => 'default',
                        'pool' => 'default',
                        'ttl' => 3600 * 24,
                        'ttl_jitter' => 0.1,
                        'empty_model_ttl' => 3600,
                    ],
                ],
            ],
        ];
    }
}
