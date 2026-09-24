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

namespace Hyperf\ExceptionHandler\Listener;

use ErrorException;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\BootApplication;

use function str_contains;

use const E_DEPRECATED;

class ErrorExceptionHandler implements ListenerInterface
{
    public function listen(): array
    {
        return [
            BootApplication::class,
        ];
    }

    public function process(object $event): void
    {
        set_error_handler(static function ($level, $message, $file = '', $line = 0): bool {
            // PHP 8.5：忽略来自 vendor 第三方库的弃用（如 casbin/casbin 隐式 nullable），保留自有代码严格性。
            if (($level & E_DEPRECATED) && str_contains($file, '/vendor/')) {
                return true;
            }

            if (error_reporting() & $level) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }

            return true;
        });
    }
}
