<?php

declare(strict_types=1);

namespace yii\inertia\tests;

use DateTimeImmutable;
use DOMDocument;
use PHPForge\Inertia\Clock\Clock;
use PHPForge\Inertia\Event\ProtocolResultCreated;
use PHPForge\Inertia\Exception\{InvalidPageInputException, InvalidRequestContextException, PropResolutionException};
use PHPForge\Inertia\{Page, Protocol, ResolvedPageObserver};
use PHPForge\Inertia\Result\PageResult;
use PHPUnit\Framework\Attributes\{DataProviderExternal, TestWith};
use RuntimeException;
use Yii;
use yii\base\InvalidConfigException;
use yii\helpers\Json;
use yii\inertia\{Inertia, Manager};
use yii\inertia\tests\providers\ManagerProvider;
use yii\inertia\tests\support\RecordingDispatcher;
use yii\web\{BadRequestHttpException, Request, Response, Session};

/**
 * Integration tests for {@see Manager} as the Yii2 adapter for the protocol core.
 */
final class ManagerTest extends TestCase
{
    public function testAdapterRejectsInvalidErrorFlashStructuresWithoutConsumingThem(): void
    {
        $invalidErrors = [
            'scalar' => [
                'Invalid',
                'The Inertia error flash must be an array.',
            ],
            'numeric key' => [
                [0 => 'Invalid'],
                'Inertia error keys must be strings.',
            ],
            'non-string value' => [
                ['email' => 42],
                'Inertia errors must contain strings or lists of strings.',
            ],
            'non-list messages' => [
                ['email' => ['first' => 'Invalid']],
                'Inertia errors must contain strings or lists of strings.',
            ],
            'non-string message' => [
                [
                    'email' => [
                        'Invalid',
                        42,
                    ],
                ],
                'Inertia error message lists must contain only strings.',
            ],
        ];

        foreach ($invalidErrors as $case => [$errors, $expectedMessage]) {
            Yii::$app
                ->getSession()
                ->setFlash('errors', $errors);

            try {
                Inertia::render('Dashboard');

                self::fail(
                    "The {$case} error flash should be rejected.",
                );
            } catch (InvalidConfigException $exception) {
                self::assertSame(
                    $expectedMessage,
                    $exception->getMessage(),
                    "The {$case} error flash exception should describe the invalid structure.",
                );
                self::assertSame(
                    ['errors' => $errors],
                    Yii::$app->getSession()->getAllFlashes(false),
                    "The {$case} error flash should remain available after rejection.",
                );
            }
        }
    }

    public function testAdapterRejectsNonStringFlashKeysWithoutConsumingThem(): void
    {
        $session = Yii::$app->getSession();

        $session->setFlash('42', 'Invalid flash key.');

        try {
            Inertia::render('Dashboard');

            self::fail(
                'A non-string flash key should be rejected.',
            );
        } catch (InvalidConfigException $exception) {
            self::assertSame(
                'Inertia session flash keys must be strings.',
                $exception->getMessage(),
                'The exception should identify the unsupported flash key.',
            );
            self::assertSame(
                [42 => 'Invalid flash key.'],
                $session->getAllFlashes(false),
                'A rejected flash should remain available in the current request.',
            );
        }
    }

    public function testConfiguredProtocolIgnoresEventDispatcher(): void
    {
        $this->prepareInertiaRequest();

        $this->setAbsoluteUrl('/settings');

        $dispatcher = new RecordingDispatcher();

        $manager = $this->manager();

        $manager->protocol = Protocol::create();

        $manager->eventDispatcher = $dispatcher;

        $manager->render('Settings');

        self::assertSame(
            [],
            $dispatcher->events,
            'A configured protocol must keep its own dispatcher.',
        );
    }

    public function testDefaultProtocolEmitsResultsThroughEventDispatcher(): void
    {
        $this->prepareInertiaRequest();

        $this->setAbsoluteUrl('/settings');

        $dispatcher = new RecordingDispatcher();

        $manager = $this->manager();

        $manager->eventDispatcher = $dispatcher;

        $manager->render(
            'Settings',
            ['settings' => ['theme' => 'dark']],
        );

        self::assertCount(
            1,
            $dispatcher->events,
            'One event per render.',
        );

        $event = $dispatcher->events[0];

        self::assertInstanceOf(
            ProtocolResultCreated::class,
            $event,
            'Event must be the protocol result.',
        );
        self::assertInstanceOf(
            PageResult::class,
            $event->result,
            'Result must be the rendered page.',
        );
        self::assertSame(
            '/settings',
            $event->request->url,
            'Event must carry the request context.',
        );
    }

    public function testFlushSharedRemovesAllSharedProps(): void
    {
        $manager = $this->manager();

        $manager->share('auth.user', ['id' => 7]);
        $manager->flushShared();

        self::assertSame(
            [],
            $manager->getShared(),
            'Flushing should remove every shared prop.',
        );
    }

    public function testGetVersionResolvesClosureWithoutArguments(): void
    {
        $manager = $this->manager();

        $manager->version = static fn(): string => 'asset-version';

        self::assertSame(
            'asset-version',
            $manager->getVersion(),
            'The Yii adapter should invoke zero-argument version callbacks without a request.',
        );
    }

    public function testGetVersionResolvesClosureWithYiiRequest(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $manager = $this->manager();

        $manager->version = static fn(Request $request): string => $request->getAbsoluteUrl();

        self::assertSame(
            'https://example.test/dashboard',
            $manager->getVersion(),
            'The Yii adapter should resolve version callbacks with the current Yii request.',
        );
    }

    public function testHistoryConfigurationIsForwardedToCorePage(): void
    {
        $manager = $this->manager();

        $manager->clearHistory = true;
        $manager->encryptHistory = true;
        $manager->preserveFragment = true;

        $this->setAbsoluteUrl('/dashboard');

        $page = $this->extractPage($manager->render('Dashboard'));

        self::assertArrayHasKey(
            'clearHistory',
            $page,
            'The page should contain clearHistory.',
        );
        self::assertArrayHasKey(
            'encryptHistory',
            $page,
            'The page should contain encryptHistory.',
        );
        self::assertArrayHasKey(
            'preserveFragment',
            $page,
            'The page should contain preserveFragment.',
        );
        self::assertTrue(
            $page['clearHistory'],
            'clearHistory should be forwarded to the core page.',
        );
        self::assertTrue(
            $page['encryptHistory'],
            'encryptHistory should be forwarded to the core page.',
        );
        self::assertTrue(
            $page['preserveFragment'],
            'preserveFragment should be forwarded to the core page.',
        );
    }

    /**
     * @param array<string, string>|string $errors
     * @param class-string<InvalidConfigException|InvalidPageInputException> $exceptionClass
     */
    #[TestWith(['Invalid', InvalidConfigException::class], 'scalar errors')]
    #[TestWith([['' => 'Invalid'], InvalidPageInputException::class], 'empty field key')]
    public function testInvalidErrorFlashesExpireAfterRejectedRender(array|string $errors, string $exceptionClass): void
    {
        $this->prepareInertiaRequest();

        $session = Yii::$app->getSession();

        $session->setFlash('errors', $errors);

        try {
            Inertia::render('Dashboard');

            self::fail(
                'Invalid error data should fail before a response is created.',
            );
        } catch (InvalidConfigException|InvalidPageInputException $exception) {
            self::assertInstanceOf(
                $exceptionClass,
                $exception,
                'The invalid error flash should retain its validation exception type.',
            );
        }

        self::assertSame(
            $errors,
            $session->get('errors'),
            'The rejected flash should remain available in the current request.',
        );

        $this->startNextSessionRequest();

        $page = $this->extractPage(Inertia::render('Dashboard'));

        self::assertArrayHasKey(
            'errors',
            $page['props'],
            'The next page should include the validation error prop.',
        );
        self::assertSame(
            [],
            (array) $page['props']['errors'],
            'The rejected flash should expire before the next request renders.',
        );
    }

    #[TestWith(['render', 'header'])]
    #[TestWith(['location', 'header'])]
    #[TestWith(['redirect', 'header'])]
    #[TestWith(['render', 'body'])]
    #[TestWith(['location', 'body'])]
    #[TestWith(['redirect', 'body'])]
    public function testInvalidRequestContextThrowsBadRequestHttpException(string $operation, string $source): void
    {
        $this->prepareInertiaRequest('POST');
        $this->setAbsoluteUrl('/settings');

        $originalPost = $_POST;

        if ($source === 'header') {
            Yii::$app
                ->getRequest()
                ->getHeaders()
                ->set('X-Http-Method-Override', 'BAD METHOD');
        } else {
            $_POST['_method'] = 'BAD METHOD';
        }

        try {
            $manager = $this->manager();

            if ($operation === 'render') {
                $manager->render('Settings');
            } elseif ($operation === 'location') {
                $manager->location('/target');
            } else {
                $response = new Response(['statusCode' => 302]);

                $response
                    ->getHeaders()
                    ->set('Location', '/target');
                $manager->normalizeResponse($response);
            }

            self::fail(
                'Malformed request data should produce an HTTP client error.',
            );
        } catch (BadRequestHttpException $exception) {
            $response = new Response();

            $response->setStatusCodeByException($exception);

            self::assertSame(
                400,
                $response->statusCode,
                'Yii should classify malformed request data as HTTP 400.',
            );
            self::assertInstanceOf(
                InvalidRequestContextException::class,
                $exception->getPrevious(),
                'The HTTP exception should retain the core validation failure.',
            );
            self::assertSame(
                $exception->getPrevious()->getMessage(),
                $exception->getMessage(),
                'The HTTP exception should preserve the validation diagnostic.',
            );
        } finally {
            $_POST = $originalPost;
        }
    }

    public function testIsInertiaRequestAcceptsCanonicalAndNumericMarkers(): void
    {
        $manager = $this->manager();

        $request = new Request();

        $request
            ->getHeaders()
            ->set('X-Inertia', 'true');

        self::assertTrue(
            $manager->isInertiaRequest($request),
            'The canonical true marker should be accepted.',
        );

        $request->getHeaders()->set('X-Inertia', '1');

        self::assertTrue(
            $manager->isInertiaRequest($request),
            'The numeric marker should be accepted.',
        );

        $request->getHeaders()->set('X-Inertia', 'false');

        self::assertFalse(
            $manager->isInertiaRequest($request),
            'Other marker values should be rejected.',
        );
    }

    public function testLocationReturnsInertiaConflict(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $response = $this
            ->manager()
            ->location(['/login']);

        self::assertSame(
            409,
            $response->statusCode,
            "An Inertia location visit should return '409'.",
        );
        self::assertSame(
            Response::FORMAT_RAW,
            $response->format,
            'A location response should have an empty raw body.',
        );
        self::assertSame(
            '',
            $response->content,
            'A location response should have an empty body.',
        );
        self::assertSame(
            'https://example.test/index.php?r=login',
            $response->getHeaders()->get('X-Inertia-Location'),
            'The location header should contain the absolute Yii route URL.',
        );
        self::assertSame(
            'X-Inertia',
            $response->getHeaders()->get('Vary'),
            'The response should vary on X-Inertia.',
        );
    }

    public function testLocationReturnsStandardRedirect(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $response = $this
            ->manager()
            ->location('/login');

        self::assertSame(
            302,
            $response->statusCode,
            'A standard location visit should return 302.',
        );
        self::assertSame(
            'https://example.test/login',
            $response->getHeaders()->get('Location'),
            'The standard redirect should use an absolute location URL.',
        );
    }

    public function testManagerUsesConfiguredProtocolInstance(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/settings');

        $clock = new class implements Clock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@1720000000');
            }
        };

        $manager = $this->manager();

        $manager->protocol = Protocol::create($clock);

        $response = $manager->render(
            'Settings',
            ['settings' => Inertia::once(static fn(): array => [])->until(60)],
        );

        self::assertInstanceOf(
            Page::class,
            $response->data,
            'An Inertia response should contain the core page.',
        );
        self::assertSame(
            [
                'settings' => [
                    'prop' => 'settings',
                    'expiresAt' => 1_720_000_060_000,
                ],
            ],
            $response->data->onceProps(),
            'The configured protocol clock should resolve once-prop expiration metadata.',
        );
    }

    public function testNewProtocolResultReplacesPreviousControlHeaders(): void
    {
        $this->prepareInertiaRequest();

        $manager = $this->manager();

        $manager->version = 'new';

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Version', 'old');

        $response = $manager->render('Dashboard');

        self::assertSame(
            409,
            $response->statusCode,
            'The first result must be a version conflict.',
        );

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Version', 'new');

        $response = $manager->render('Dashboard');

        self::assertFalse(
            $response->getHeaders()->has('X-Inertia-Location'),
            'A page must clear the previous reload target.',
        );
        self::assertFalse(
            $response->getHeaders()->has('X-Inertia-Version'),
            'A page must clear the conflict version header.',
        );
        self::assertSame(
            'true',
            $response->getHeaders()->get('X-Inertia'),
            'A resolved visit must carry the page marker.',
        );

        $response = $manager->location('https://example.test/login');

        self::assertFalse(
            $response->getHeaders()->has('X-Inertia'),
            'A location response must clear the page marker.',
        );
        self::assertSame(
            'https://example.test/login',
            $response->getHeaders()->get('X-Inertia-Location'),
            'The new location result must supply its own target.',
        );
    }

    public function testNormalizedInertiaMarkerMatchesCoreResponseAndRedirects(): void
    {
        $this->prepareInertiaRequest('PATCH');

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia', ' TRUE ');

        $manager = $this->manager();

        self::assertTrue(
            $manager->isInertiaRequest(),
            'Marker detection must agree with the core normalization.',
        );

        $response = $manager->render('Dashboard');

        self::assertSame(
            Response::FORMAT_JSON,
            $response->format,
            'The normalized marker must produce an Inertia page.',
        );

        $response->redirect('/dashboard');
        $manager->normalizeResponse($response);

        self::assertSame(
            303,
            $response->statusCode,
            'A normalized Inertia marker must also normalize write redirects.',
        );
        self::assertFalse(
            $response->getHeaders()->has('X-Inertia'),
            'A redirect must not retain a page response marker.',
        );
    }

    public function testNormalizeResponseLeavesStandardResponseUntouched(): void
    {
        $response = new Response();

        $response->setStatusCode(302);
        $response
            ->getHeaders()
            ->set('Location', '/login');

        $this
            ->manager()
            ->normalizeResponse($response);

        self::assertSame(
            302,
            $response->statusCode,
            'A standard redirect should preserve its status code.',
        );
        self::assertSame(
            '/login',
            $response->getHeaders()->get('Location'),
            'A standard redirect should preserve its location header.',
        );
        self::assertNull(
            $response->getHeaders()->get('Vary'),
            'A standard response should not gain the Inertia Vary token.',
        );
    }

    public function testNormalizeResponseResolvesEmptyLocationToCurrentUrl(): void
    {
        $this->prepareInertiaRequest('PUT');
        $this->setAbsoluteUrl('/posts/42?tab=main');

        $response = Yii::$app->getResponse();

        $response->setStatusCode(302);
        $response
            ->getHeaders()
            ->set('Location', '');

        $this
            ->manager()
            ->normalizeResponse($response);

        self::assertSame(
            303,
            $response->statusCode,
            'Empty Location should resolve to the current URL with status 303.',
        );
        self::assertSame(
            'https://example.test/posts/42?tab=main',
            $response->getHeaders()->get('Location'),
            'The Location header should be resolved to the current URL.',
        );
    }

    #[DataProviderExternal(ManagerProvider::class, 'redirectReferences')]
    public function testNormalizeResponseResolvesYiiRedirectReferences(string $target, string $expected, int $status): void
    {
        $this->prepareInertiaRequest('PUT');

        $request = Yii::$app->getRequest();

        $request->setHostInfo('https://example.test:8443');
        $request->setUrl('/posts/42?tab=main');

        $response = Yii::$app
            ->getResponse()
            ->redirect($target);

        $this
            ->manager()
            ->normalizeResponse($response);

        self::assertSame(
            $status,
            $response->statusCode,
            'The redirect reference must preserve protocol semantics.',
        );
        self::assertSame(
            $expected,
            $response->getHeaders()->get($status === 409 ? 'X-Inertia-Redirect' : 'Location'),
            'The resolved URL should match the expected value.',
        );
        self::assertFalse(
            $response->getHeaders()->has('X-Redirect'),
            'Normalization should remove X-Redirect.',
        );
    }

    #[TestWith(['/', 'https://example.test/next'])]
    #[TestWith(['/posts/', 'https://example.test/posts/next'])]
    #[TestWith(['/posts', 'https://example.test/next'])]
    public function testNormalizeResponseUsesCurrentDirectory(string $requestUrl, string $expected): void
    {
        $this->prepareInertiaRequest('PUT');
        $this->setAbsoluteUrl($requestUrl);

        $response = Yii::$app
            ->getResponse()
            ->redirect('next');

        $this
            ->manager()
            ->normalizeResponse($response);

        self::assertSame(
            $expected,
            $response->getHeaders()->get('Location'),
            'The Location header should match the expected value.',
        );
    }

    public function testPartialReloadHeadersAreForwardedToCore(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $headers = Yii::$app
            ->getRequest()
            ->getHeaders();

        $headers->set('X-Inertia-Partial-Component', 'Dashboard');
        $headers->set('X-Inertia-Partial-Data', 'stats');

        $unrequestedResolved = false;

        $page = $this->extractPage(
            $this
                ->manager()
                ->render(
                    'Dashboard',
                    [
                        'stats' => static fn(): array => ['visits' => 42],
                        'unrequested' => static function () use (&$unrequestedResolved): array {
                            $unrequestedResolved = true;

                            return ['secret'];
                        },
                    ],
                ),
        );

        $props = $page['props'];

        self::assertArrayHasKey(
            'stats',
            $props,
            'The requested prop should be present.',
        );
        self::assertSame(
            ['visits' => 42],
            $props['stats'],
            'The requested prop should be resolved.',
        );
        self::assertArrayNotHasKey(
            'unrequested',
            $props,
            'Unrequested props should be omitted.',
        );
        self::assertFalse(
            $unrequestedResolved,
            'Unrequested callbacks should not execute in the adapter.',
        );
    }

    public function testPortableObserverReceivesInitialAndInertiaPages(): void
    {
        $observed = [];

        $manager = $this->manager();

        $manager->share('user', ['name' => 'Ada']);

        $manager->pageObserver = new ResolvedPageObserver(
            static function (array $payload, array $sharedKeys) use (&$observed): void {
                self::assertArrayHasKey(
                    'component',
                    $payload,
                    'The observer must receive the resolved component.',
                );

                $observed[] = [$payload['component'], $sharedKeys];
            },
        );

        $manager->render('Initial');

        $this->prepareInertiaRequest();

        $manager->render('Visit');

        self::assertSame(
            [
                [
                    'Initial',
                    ['user'],
                ],
                [
                    'Visit',
                    ['user'],
                ],
            ],
            $observed,
            'Both response modes must notify the portable observer once with resolved shared keys.',
        );
    }

    #[TestWith(['header'])]
    #[TestWith(['body'])]
    public function testRenderAcceptsValidExtensionMethodOverride(string $source): void
    {
        $this->prepareInertiaRequest('POST');
        $this->setAbsoluteUrl('/settings');

        $originalPost = $_POST;

        if ($source === 'header') {
            Yii::$app
                ->getRequest()
                ->getHeaders()
                ->set('X-Http-Method-Override', 'PROPFIND');
        } else {
            $_POST['_method'] = 'PROPFIND';
        }

        try {
            self::assertSame(
                200,
                $this->manager()->render('Settings')->statusCode,
                'A valid extension method should remain accepted by the protocol core.',
            );
        } finally {
            $_POST = $originalPost;
        }
    }

    public function testRenderConsumesAndMapsSessionErrorsAndFlash(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/profile');

        $session = Yii::$app->getSession();

        $session->setFlash('errors', ['email' => ['Invalid email.']]);
        $session->setFlash('success', 'Profile saved.');

        $page = $this->extractPage($this->manager()->render('Profile'));

        $props = $page['props'];

        self::assertArrayHasKey(
            'errors',
            $props,
            'The page should contain validation errors.',
        );
        self::assertArrayHasKey(
            'flash',
            $page,
            'The page should contain non-empty flash data.',
        );
        self::assertSame(
            ['email' => ['Invalid email.']],
            (array) $props['errors'],
            'Validation errors should be forwarded through the dedicated core input.',
        );
        self::assertSame(
            ['success' => 'Profile saved.'],
            (array) $page['flash'],
            'General session flashes should be emitted as top-level Inertia flash data.',
        );
        self::assertSame(
            [],
            $session->getAllFlashes(false),
            'A successful page response should consume flashes.',
        );
    }

    public function testRenderConsumesFlashWhenPropCallbackClosesTheSession(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $session = Yii::$app->getSession();

        $session->setFlash('success', 'Profile saved.');

        $response = $this
            ->manager()
            ->render(
                'Dashboard',
                [
                    'closed' => static function () use ($session): bool {
                        $session->close();

                        return true;
                    },
                ],
            );

        self::assertJsonStringEqualsJsonString(
            <<<JSON
            {
                "component": "Dashboard",
                "props": {
                    "errors": {},
                    "closed": true
                },
                "url": "/dashboard",
                "version": "",
                "flash": {
                    "success": "Profile saved."
                }
            }
            JSON,
            Json::encode($response->data),
            'The flash read before the callback must reach the page.',
        );
        self::assertSame(
            [],
            $session->getAllFlashes(false),
            'A delivered flash must be consumed even when a prop callback closed the session.',
        );
    }

    public function testRenderDeliversFlashSetInCurrentRequestWithoutSessionCookie(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $session = Yii::$app->getSession();

        $session->setFlash('success', 'Profile saved.');

        self::assertFalse(
            $session->getHasSessionId(),
            'The request must not carry a session cookie.',
        );

        $response = $this
            ->manager()
            ->render('Dashboard');

        self::assertJsonStringEqualsJsonString(
            <<<JSON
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
            JSON,
            Json::encode($response->data),
            'The flash must reach the top-level flash field.',
        );
        self::assertSame(
            [],
            $session->getAllFlashes(false),
            'The delivered flash must be consumed.',
        );
    }

    public function testRenderForwardsErrorBagHeader(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/login');

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Error-Bag', 'login');
        Yii::$app
            ->getSession()
            ->setFlash('errors', ['email' => 'Invalid credentials.']);

        $page = $this->extractPage($this->manager()->render('Login'));

        $props = $page['props'];

        self::assertArrayHasKey(
            'errors',
            $props,
            'The page should contain the error bag.',
        );
        self::assertSame(
            ['login' => ['email' => 'Invalid credentials.']],
            (array) $props['errors'],
            'The adapter should forward the error bag header to the protocol core.',
        );
    }

    public function testRenderInitialPageWithoutSessionCookieLeavesSessionInactive(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $page = $this->extractPage($this->manager()->render('Dashboard'));

        $props = $page['props'];

        self::assertArrayHasKey(
            'errors',
            $props,
            'The page should contain its errors prop.',
        );
        self::assertSame(
            [],
            $props['errors'],
            'Errors must be empty.',
        );
        self::assertArrayNotHasKey(
            'flash',
            $page,
            'The page must omit the flash field.',
        );
        self::assertFalse(
            Yii::$app->getSession()->getIsActive(),
            'Rendering must not start a session.',
        );
    }

    public function testRenderMapsInertiaPageResultToJsonResponse(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $response = $this
            ->manager()
            ->render(
                'Dashboard',
                ['answer' => 42],
            );

        self::assertSame(
            200,
            $response->statusCode,
            "An Inertia page should return '200'.",
        );
        self::assertSame(
            Response::FORMAT_JSON,
            $response->format,
            'An Inertia page should use Yii JSON formatting.',
        );
        self::assertInstanceOf(
            Page::class,
            $response->data,
            'The response data should be the neutral core page.',
        );
        self::assertSame(
            'true',
            $response->getHeaders()->get('X-Inertia'),
            'The response should mark Inertia JSON.',
        );
        self::assertSame(
            'X-Inertia',
            $response->getHeaders()->get('Vary'),
            'The response should vary on X-Inertia.',
        );

        $props = $this->extractPage($response)['props'];

        self::assertArrayHasKey(
            'answer',
            $props,
            'The page should contain its answer prop.',
        );
        self::assertSame(
            42,
            $props['answer'],
            'Page props should be preserved.',
        );
    }

    public function testRenderMapsInitialPageResultToRootView(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $response = $this->manager()->render('Dashboard', ['answer' => 42]);
        $page = $this->extractPage($response);

        self::assertSame(
            200,
            $response->statusCode,
            "An initial page should return '200'.",
        );
        self::assertSame(
            Response::FORMAT_HTML,
            $response->format,
            'An initial page should render HTML.',
        );

        $props = $page['props'];

        self::assertArrayHasKey(
            'answer',
            $props,
            'The embedded page should contain its answer prop.',
        );
        self::assertArrayHasKey(
            'errors',
            $props,
            'The embedded page should contain its errors prop.',
        );
        self::assertSame(
            'Dashboard',
            $page['component'],
            'The root view should embed the core page.',
        );
        self::assertSame(
            42,
            $props['answer'],
            'The embedded page should contain its props.',
        );
        self::assertSame(
            [],
            $props['errors'],
            'Empty errors should serialize as an object and decode as an array.',
        );
    }

    public function testRenderMergesAllVaryHeaderLines(): void
    {
        $headers = Yii::$app->getResponse()->getHeaders();

        $headers->set('Vary', 'Accept-Encoding');
        $headers->add('Vary', 'Accept-Language, x-inertia');

        $response = $this
            ->manager(
            )->render('Dashboard');

        self::assertSame(
            'Accept-Encoding, Accept-Language, x-inertia',
            $response->getHeaders()->get('Vary'),
            'Every Vary line must survive without duplicate protocol tokens.',
        );
    }

    public function testRenderMergesVaryHeader(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        Yii::$app
            ->getResponse()
            ->getHeaders()
            ->set('Vary', 'Accept-Encoding');

        $response = $this
            ->manager()
            ->render('Dashboard');

        self::assertSame(
            'Accept-Encoding, X-Inertia',
            $response->getHeaders()->get('Vary'),
            'Protocol Vary values should be merged with application values.',
        );
    }

    public function testRenderPassesAdditionalRootViewData(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $manager = $this->manager();

        $manager->rootView = '@tests/data/views/custom-app.php';

        $response = $manager->render(
            'Dashboard',
            viewData: ['title' => 'Custom title'],
        );

        self::assertStringContainsString(
            '<title>Custom title</title>',
            (string) $response->content,
            'Additional view data should remain available to the Yii root view.',
        );
    }

    public function testRenderPreservesAllValidErrorEntries(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/profile');

        Yii::$app
            ->getSession()
            ->setFlash(
                'errors',
                [
                    'email' => 'Invalid email.',
                    'name' => ['Name is required.', 'Name is too short.'],
                ],
            );

        $page = $this->extractPage($this->manager()->render('Profile'));

        self::assertArrayHasKey(
            'errors',
            $page['props'],
            'The page should contain all validation errors.',
        );
        self::assertSame(
            [
                'email' => 'Invalid email.',
                'name' => [
                    'Name is required.',
                    'Name is too short.',
                ],
            ],
            (array) $page['props']['errors'],
            'The adapter should retain string and list messages for every error key.',
        );
    }

    public function testRenderPreservesVaryWildcard(): void
    {
        Yii::$app
            ->getResponse()
            ->getHeaders()
            ->set('Vary', '*');

        self::assertSame(
            '*',
            $this->manager()->render('Dashboard')->getHeaders()->get('Vary'),
            'A Vary wildcard must remain valid without extra field names.',
        );
    }

    public function testRenderReadsFlashesFromSessionWithoutCookies(): void
    {
        $useCookies = ini_get('session.use_cookies');
        $useOnlyCookies = ini_get('session.use_only_cookies');

        try {
            Yii::$app->set('session', ['class' => Session::class, 'useCookies' => false]);
            Yii::$app
                ->getSession()
                ->setFlash('success', 'Profile saved.');
            Yii::$app
                ->getSession()
                ->close();
            Yii::$app->set('session', ['class' => Session::class, 'useCookies' => false]);

            $session = Yii::$app->getSession();

            self::assertFalse(
                $session->getHasSessionId(),
                'A session without cookies must not report a request session ID.',
            );

            $this->prepareInertiaRequest();
            $this->setAbsoluteUrl('/dashboard');

            $page = $this->extractPage($this->manager()->render('Dashboard'));

            self::assertSame(
                ['success' => 'Profile saved.'],
                (array) ($page['flash'] ?? null),
                'The stored flash must reach the top-level flash field.',
            );
            self::assertTrue(
                $session->getIsActive(),
                'The session must be opened to read its flashes.',
            );
        } finally {
            Yii::$app
                ->getSession()
                ->close();

            ini_set('session.use_cookies', (string) $useCookies);
            ini_set('session.use_only_cookies', (string) $useOnlyCookies);
        }
    }

    #[DataProviderExternal(ManagerProvider::class, 'sessionIdStates')]
    public function testRenderReadsStoredFlashesOnlyWhenRequestCarriesSessionId(
        bool $cookie,
        bool|null $hasSessionId,
        string $expectedPage,
        bool $expectedActive,
    ): void {
        Yii::$app
            ->getSession()
            ->setFlash('success', 'Profile saved.');

        $this->startNextSessionRequest($cookie);

        $session = Yii::$app->getSession();

        if ($hasSessionId !== null) {
            $session->setHasSessionId($hasSessionId);
        }

        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        $response = $this
            ->manager()
            ->render('Dashboard');

        self::assertJsonStringEqualsJsonString(
            $expectedPage,
            Json::encode($response->data),
            'The page object must match the session state.',
        );
        self::assertSame(
            $expectedActive,
            $session->getIsActive(),
            'Only a request with a session ID may start the session.',
        );
    }

    public function testRenderWithoutSessionUsesEmptyErrors(): void
    {
        $this->destroyApplication();
        $this->mockWebApplicationWithoutSession();
        $this->setAbsoluteUrl('/dashboard');

        $page = $this->extractPage($this->manager()->render('Dashboard'));

        $props = $page['props'];

        self::assertArrayHasKey(
            'errors',
            $props,
            'The page should contain empty errors.',
        );
        self::assertSame(
            [],
            $props['errors'],
            'Rendering without a session should use empty errors.',
        );
        self::assertArrayNotHasKey(
            'flash',
            $page,
            'Empty flash data should be omitted.',
        );
    }

    public function testRootViewIdentifiesPageJsonForClient(): void
    {
        $manager = $this->manager();

        $manager->id = 'portal"&';
        $value = '</script><script>alert("prop")</script>';

        $response = $manager->render(
            'Dashboard',
            ['value' => $value],
        );

        $document = new DOMDocument();

        self::assertIsString(
            $response->content,
            'The initial response must contain HTML.',
        );
        self::assertNotSame(
            '',
            $response->content,
            'The initial response must contain HTML.',
        );

        $document->loadHTML($response->content);

        $scripts = $document->getElementsByTagName('script');

        self::assertCount(
            1,
            $scripts,
            'Prop content must not create extra script elements.',
        );

        $script = $scripts->item(0);

        self::assertNotNull(
            $script,
            'The initial page must contain its JSON script.',
        );
        self::assertSame(
            'application/json',
            $script->getAttribute('type'),
            'Page data must remain inert JSON.',
        );
        self::assertSame(
            $manager->id,
            $script->getAttribute('data-page'),
            'The client must find data for its root ID.',
        );
        self::assertSame(
            $value,
            $this->extractPage($response)['props']['value'] ?? null,
            'Safe embedding must preserve prop data.',
        );
    }

    public function testSharedPropsUseDotNotationAndPagePropsWin(): void
    {
        $this->setAbsoluteUrl('/dashboard');

        $manager = $this->manager();

        $manager->share('auth.user.name', 'Shared name');

        $page = $this->extractPage(
            $manager->render(
                'Dashboard',
                ['auth' => ['user' => ['name' => 'Page name']]],
            ),
        );

        $props = $page['props'];

        self::assertArrayHasKey(
            'auth',
            $props,
            'The page should contain the auth prop.',
        );
        self::assertIsArray(
            $props['auth'],
            'The auth prop should be an array.',
        );
        self::assertArrayHasKey(
            'user',
            $props['auth'],
            'The auth prop should contain the user.',
        );
        self::assertIsArray(
            $props['auth']['user'],
            'The auth user prop should be an array.',
        );
        self::assertArrayHasKey(
            'name',
            $props['auth']['user'],
            'The auth user should contain its name.',
        );
        self::assertSame(
            'Page name',
            $props['auth']['user']['name'],
            'Page props should override shared props after dot-notation expansion.',
        );
        self::assertArrayHasKey(
            'sharedProps',
            $page,
            'The page should contain shared prop metadata.',
        );
    }

    public function testSharePreservesNestedAndTopLevelSiblings(): void
    {
        $manager = $this->manager();

        $manager->share(['auth.roles' => ['admin'], 'navigation.items' => ['home']]);
        $manager->share('auth.user.name', 'Jane');
        $manager->share('auth.user.email.primary', 'jane@example.test');
        $manager->share('auth.user.email.secondary', 'backup@example.test');

        self::assertSame(
            [
                'auth' => [
                    'roles' => ['admin'],
                    'user' => [
                        'name' => 'Jane',
                        'email' => [
                            'primary' => 'jane@example.test',
                            'secondary' => 'backup@example.test',
                        ],
                    ],
                ],
                'navigation' => ['items' => ['home']],
            ],
            $manager->getShared(),
            'Dot-notation sharing should preserve existing nested and top-level siblings.',
        );
    }

    public function testShareReplacesScalarIntermediateValue(): void
    {
        $manager = $this->manager();

        $manager->share('auth', 'unresolved');
        $manager->share('auth.user.name', 'Jane');

        self::assertSame(
            ['auth' => ['user' => ['name' => 'Jane']]],
            $manager->getShared(),
            'A nested shared prop should replace a scalar intermediate value.',
        );
    }

    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['//user:password@other.test/next'])]
    #[TestWith(["next\nheader"])]
    public function testThrowInvalidArgumentExceptionForUnsafeRedirectReferences(string $target): void
    {
        $this->prepareInertiaRequest('PUT');

        $response = Yii::$app->getResponse();

        $response->setStatusCode(302);
        $response
            ->getHeaders()
            ->set('Location', $target);

        $this->expectException(\InvalidArgumentException::class);

        $this
            ->manager()
            ->normalizeResponse($response);
    }

    public function testThrowPropResolutionExceptionWhenPropFailsWithoutExpiringFlashes(): void
    {
        $session = Yii::$app->getSession();

        $session->setFlash('errors', ['email' => ['Invalid email.']]);
        $session->setFlash('notice', 'Retry the page.');

        try {
            $this
                ->manager()
                ->render(
                    'Dashboard',
                    [
                        'broken' => static fn(): never => throw new RuntimeException('prop failed'),
                    ],
                );

            self::fail(
                'A failed prop must propagate its exception.',
            );
        } catch (PropResolutionException $exception) {
            self::assertSame(
                'prop failed',
                $exception->getPrevious()?->getMessage(),
                'The prop failure must remain the cause.',
            );
        }

        $this->startNextSessionRequest();

        $page = $this->extractPage($this->manager()->render('Dashboard'));

        self::assertSame(
            ['email' => ['Invalid email.']],
            $page['props']['errors'] ?? null,
            'A failed prop must leave valid error flashes available to the next request.',
        );
        self::assertSame(
            ['notice' => 'Retry the page.'],
            $page['flash'] ?? null,
            'A failed prop must leave flashes available to the next request.',
        );
    }

    public function testThrowRuntimeExceptionWhenPageObserverFailsWithoutConsumingFlashes(): void
    {
        $failure = new RuntimeException(
            'observer failed',
        );

        $manager = $this->manager();

        $manager->pageObserver = new ResolvedPageObserver(
            static function (array $payload, array $sharedKeys) use ($failure): never {
                throw $failure;
            },
        );

        Yii::$app
            ->getSession()
            ->setFlash('success', 'Profile saved.');

        try {
            $manager->render('Dashboard');

            self::fail(
                'An observer failure should propagate instead of being swallowed.',
            );
        } catch (RuntimeException $caught) {
            self::assertSame(
                $failure,
                $caught,
                'The observer failure should stay primary.',
            );
            self::assertSame(
                ['success' => 'Profile saved.'],
                Yii::$app->getSession()->getAllFlashes(false),
                'A failed observer should leave session flashes available for the next request.',
            );
        }
    }

    public function testVersionConflictDoesNotNotifyPortableObserver(): void
    {
        $this->prepareInertiaRequest();

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Version', 'old');

        $observed = false;

        $manager = $this->manager();

        $manager->version = 'new';

        $manager->pageObserver = new ResolvedPageObserver(
            static function () use (&$observed): void {
                $observed = true;
            },
        );

        self::assertSame(
            409,
            $manager->render('Dashboard')->statusCode,
            'The adapter must retain version-conflict handling.',
        );
        self::assertFalse(
            $observed,
            'A version conflict must not notify the page observer.',
        );
    }

    public function testVersionConflictDoesNotResolvePropsOrConsumeFlashes(): void
    {
        $this->prepareInertiaRequest();
        $this->setAbsoluteUrl('/dashboard');

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Version', 'old-version');
        Yii::$app
            ->getSession()
            ->setFlash('notice', 'Keep me.');

        $manager = $this->manager();

        $manager->version = 'new-version';
        $resolved = false;

        $response = $manager->render(
            'Dashboard',
            [
                'expensive' => static function () use (&$resolved): string {
                    $resolved = true;

                    return 'resolved';
                },
            ],
        );

        self::assertSame(
            409,
            $response->statusCode,
            "A mismatched Inertia GET version should return '409'.",
        );
        self::assertSame(
            Response::FORMAT_RAW,
            $response->format,
            'A conflict should return an empty raw response.',
        );
        self::assertSame(
            'https://example.test/dashboard',
            $response->getHeaders()->get('X-Inertia-Location'),
            'A conflict should target the current absolute URL.',
        );
        self::assertSame(
            'new-version',
            $response->getHeaders()->get('X-Inertia-Version'),
            'A conflict should expose the current version.',
        );
        self::assertFalse(
            $resolved,
            'Version conflicts should be decided before prop callbacks execute.',
        );
        self::assertSame(
            ['notice' => 'Keep me.'],
            Yii::$app->getSession()->getAllFlashes(false),
            'Version conflicts should preserve session flashes.',
        );
    }

    public function testVersionConflictPreservesFlashesForNextRequest(): void
    {
        $this->prepareInertiaRequest();

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->set('X-Inertia-Version', 'old');

        $session = Yii::$app->getSession();

        $session->setFlash('errors', ['email' => ['Invalid email.']]);
        $session->setFlash('notice', 'Keep across the asset reload.', false);

        $manager = $this->manager();

        $manager->version = 'new';

        self::assertSame(
            409,
            $manager->render('Dashboard')->statusCode,
            'An outdated GET must request an asset reload.',
        );

        $this->startNextSessionRequest();

        Yii::$app
            ->getRequest()
            ->getHeaders()
            ->remove('X-Inertia');
        Yii::$app
            ->getResponse()
            ->clear();

        $page = $this->extractPage($manager->render('Dashboard'));

        self::assertSame(
            ['email' => ['Invalid email.']],
            $page['props']['errors'] ?? null,
            'Validation errors must reach the HTML reload after a version conflict.',
        );
        self::assertSame(
            ['notice' => 'Keep across the asset reload.'],
            $page['flash'] ?? null,
            'Timed flashes must reach the request after a version conflict.',
        );
        self::assertSame(
            [],
            Yii::$app->getSession()->getAllFlashes(false),
            'A successful reload must consume flashes.',
        );
    }

    private function manager(): Manager
    {
        $manager = Yii::$app->get('inertia');

        self::assertInstanceOf(
            Manager::class,
            $manager,
            'The application should expose the Yii2 Inertia manager.',
        );

        return $manager;
    }
}
