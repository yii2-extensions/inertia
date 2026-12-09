<?php

declare(strict_types=1);

namespace yii\inertia\tests\providers;

/**
 * Data provider for {@see \yii\inertia\tests\ManagerTest}.
 */
final class ManagerProvider
{
    /**
     * @phpstan-return array<string, array{non-empty-string, non-empty-string, 303|409}>
     */
    public static function redirectReferences(): array
    {
        return [
            'relative path' => [
                'next',
                'https://example.test:8443/posts/next',
                303,
            ],
            'parent directory' => [
                '../next',
                'https://example.test:8443/posts/../next',
                303,
            ],
            'query only' => [
                '?page=2',
                'https://example.test:8443/posts/42?page=2',
                303,
            ],
            'fragment only' => [
                '#details',
                'https://example.test:8443/posts/42?tab=main#details',
                409,
            ],
            'relative path with query and fragment' => [
                'next?page=2#details',
                'https://example.test:8443/posts/next?page=2#details',
                409,
            ],
            'scheme relative' => [
                '//other.test/next',
                'https://other.test/next',
                303,
            ],
            'root relative' => [
                '/next',
                'https://example.test:8443/next',
                303,
            ],
            'absolute URL' => [
                'https://other.test/next',
                'https://other.test/next',
                303,
            ],
            'uppercase scheme' => [
                'HTTPS://other.test/next',
                'HTTPS://other.test/next',
                303,
            ],
        ];
    }

    /**
     * Returns how a request reports the session ID, with the expected page object and session state.
     *
     * Each case renders after a previous request stored a `success` flash. A `null` session ID flag keeps Yii's
     * detection from the request cookie; a `bool` flag is set as a worker runtime sets it from the bound PSR-7 request.
     *
     * @phpstan-return array<string, array{bool, bool|null, string, bool}>
     */
    public static function sessionIdStates(): array
    {
        $withFlash = <<<JSON
        {
            "component": "Dashboard",
            "props": {
                "errors": {}
            },
            "url": "/dashboard",
            "version": "",
            "flash": {
                "success": "Profile saved."
            }
        }
        JSON;
        $withoutFlash = <<<JSON
        {
            "component": "Dashboard",
            "props": {
                "errors": {}
            },
            "url": "/dashboard",
            "version": ""
        }
        JSON;

        return [
            'request without session cookie' => [
                false,
                null,
                $withoutFlash,
                false,
            ],
            'request with session cookie' => [
                true,
                null,
                $withFlash,
                true,
            ],
            'worker request with session ID' => [
                false,
                true,
                $withFlash,
                true,
            ],
            'worker request without session ID' => [
                true,
                false,
                $withoutFlash,
                false,
            ],
        ];
    }
}
