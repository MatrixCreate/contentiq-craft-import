<?php

/**
 * Just enough of the web and console controller surface, and of Guzzle's
 * option names, for the real CpController::actionRunSync()/actionSyncStatus(),
 * SyncController::actionRun() and ImageImportService::_download() to run in the
 * standalone runner. Only ever loaded by tests/run-transforms.php.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */

namespace yii\web {
    class Response
    {
        public function __construct(public array $data = [])
        {
        }
    }
}

namespace craft\web {
    class Controller
    {
        public function requirePostRequest(): void
        {
        }

        public function requireAcceptsJson(): void
        {
        }

        /** @var string[] permissions asked for, newest last */
        public static array $required = [];

        /** @var bool refuse every permission */
        public static bool $deny = false;

        public function requirePermission(string $permission): void
        {
            self::$required[] = $permission;

            if (self::$deny) {
                throw new \RuntimeException("forbidden: {$permission}");
            }
        }

        public function asJson(array $data): \yii\web\Response
        {
            return new \yii\web\Response($data);
        }
    }
}

namespace craft\console {
    class Controller
    {
        public function options($actionID): array
        {
            return [];
        }

        public function stdout($string, ...$format): void
        {
        }

        public function stderr($string, ...$format): void
        {
        }
    }
}

namespace yii\console {
    class ExitCode
    {
        public const OK = 0;
        public const UNSPECIFIED_ERROR = 1;
    }
}

namespace craft\helpers {
    class Console
    {
        public const FG_GREEN = 32;
        public const FG_YELLOW = 33;
        public const FG_RED = 31;
    }

    class App
    {
        public static function maxPowerCaptain(): void
        {
        }
    }

    class Json
    {
        public static function decodeIfJson($value): mixed
        {
            $decoded = json_decode((string)$value, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        }
    }
}

namespace GuzzleHttp {
    class RequestOptions
    {
        public const SINK = 'sink';
        public const TIMEOUT = 'timeout';
        public const ALLOW_REDIRECTS = 'allow_redirects';
        public const ON_HEADERS = 'on_headers';
        public const PROGRESS = 'progress';
    }
}
