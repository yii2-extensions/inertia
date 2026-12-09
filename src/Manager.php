<?php

declare(strict_types=1);

namespace yii\inertia;

use Closure;
use PHPForge\Inertia\{Exception\InvalidRequestContextException, PageInput, Protocol, RequestContext};
use PHPForge\Inertia\{Header, ResolvedPageObserver};
use PHPForge\Inertia\Result\{InertiaPageResult, InitialPageResult, PageResult, ProtocolResult};
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionFunction;
use Yii;
use yii\base\{Component, InvalidConfigException};
use yii\helpers\{ArrayHelper, Json, Url};
use yii\inertia\Exception\Message;
use yii\web\{BadRequestHttpException, Request, Response, Session};

use function array_is_list;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * Server-side Yii adapter registered as the `inertia` application component.
 *
 * Adapts Yii requests, application state, views, sessions, and responses to the framework-agnostic protocol core.
 */
final class Manager extends Component
{
    /**
     * Whether rendered pages clear the client-side history.
     */
    public bool $clearHistory = false;
    /**
     * Whether rendered pages encrypt their client-side history state.
     */
    public bool $encryptHistory = false;
    /**
     * Session flash key exposed as `props.errors` in every page payload.
     */
    public string $errorFlashKey = 'errors';
    /**
     * PSR-14 dispatcher the default protocol emits `ProtocolResultCreated` through, or `null` to emit no events.
     *
     * Ignored when {@see $protocol} is configured. A debugger registers its collector here.
     */
    public EventDispatcherInterface|null $eventDispatcher = null;
    /**
     * Whether rendered pages expose shared-prop metadata.
     */
    public bool $exposeSharedProps = true;
    /**
     * Root element DOM `id` used by the default root view.
     */
    public string $id = 'app';
    /**
     * Optional portable observer notified after page resolution and before response serialization.
     */
    public ResolvedPageObserver|null $pageObserver = null;
    /**
     * Whether rendered pages preserve the URL fragment.
     */
    public bool $preserveFragment = false;
    /**
     * Protocol service, or `null` to build the default one with {@see $eventDispatcher}.
     *
     * Configure this property to inject a custom core clock for deterministic tests.
     */
    public Protocol|null $protocol = null;
    /**
     * Root view file rendered for the initial HTML response.
     */
    public string $rootView = '@inertia/views/app.php';
    /**
     * Shared props applied to every rendered page in the current request.
     *
     * @var array<string, mixed>
     */
    public array $shared = [];
    /**
     * Asset version used for client-side mismatch detection through the page `version` field.
     *
     * @var (Closure(): (int|string|null))|(Closure(Request): (int|string|null))|int|string|null
     */
    public Closure|int|string|null $version = null;

    /**
     * Removes all shared props.
     */
    public function flushShared(): void
    {
        $this->shared = [];
    }

    /**
     * Returns all shared props or a nested value using dot notation.
     *
     * @param string|null $key Dot-notated key to retrieve, or `null` to return every shared prop.
     * @param mixed $default Value returned when `$key` does not exist.
     *
     * @return mixed Shared value at `$key`, or `$default` when the key does not exist.
     */
    public function getShared(string|null $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->shared : ArrayHelper::getValue($this->shared, $key, $default);
    }

    /**
     * Resolves the configured asset version.
     *
     * @return int|string Resolved version, or an empty `string` when no version is configured.
     */
    public function getVersion(): int|string
    {
        $version = $this->version;

        if ($version instanceof Closure) {
            $version = $this->invokeVersion($version);
        }

        return is_int($version) || is_string($version) ? $version : '';
    }

    /**
     * Returns whether a request carries the Inertia request marker.
     *
     * @param Request|null $request Request to inspect, or `null` to use the current application request.
     *
     * @return bool `true` when the request is Inertia-driven; otherwise, `false`.
     */
    public function isInertiaRequest(Request|null $request = null): bool
    {
        $value = ($request ?? Yii::$app->getRequest())
            ->getHeaders()
            ->get(Header::INERTIA->value);

        return is_string($value) && in_array(strtolower(trim($value)), ['true', '1'], true);
    }

    /**
     * Returns an Inertia location response or a standard redirect response.
     *
     * @param array<array-key, mixed>|string $url Destination URL or route array accepted by `Url::to()`.
     *
     * @throws BadRequestHttpException if the request context is invalid.
     *
     * @return Response Yii response containing the protocol location or redirect result.
     */
    public function location(array|string $url): Response
    {
        $request = Yii::$app->getRequest();

        $result = $this->getProtocol()->location(
            $this->createRequestContext($request),
            Url::to($url, true),
        );

        return $this->createResponse($result);
    }

    /**
     * Normalizes a Yii response immediately before it is sent to an Inertia client.
     *
     * @param Response $response Outgoing Yii response to normalize.
     *
     * @throws BadRequestHttpException if a redirect request context is invalid.
     */
    public function normalizeResponse(Response $response): void
    {
        if (!$this->isInertiaRequest()) {
            return;
        }

        $this->mergeVaryHeader($response, Header::INERTIA->value);

        $headers = $response->getHeaders();
        $location = $headers->get('X-Redirect') ?? $headers->get('Location');

        if (!is_string($location) || !in_array($response->statusCode, [301, 302, 303, 307, 308], true)) {
            return;
        }

        $request = $this->createRequestContext(Yii::$app->getRequest());

        $result = $this->getProtocol()->redirect(
            $request,
            $this->resolveRedirectUrl($request, $location),
            $response->statusCode,
        );

        $headers->remove('X-Redirect');
        $headers->remove('Location');

        $this->mapResultToResponse($result, $response);
    }

    /**
     * Renders an Inertia page through the framework-agnostic protocol core.
     *
     * Returns a JSON page payload for Inertia requests or the initial HTML document for standard browser requests.
     *
     * Session flashes, including validation errors, are read from an active session, from a session whose ID the
     * request carries, or from a session that does not use cookies. Otherwise the page has no flash data and no session
     * is started.
     *
     * @param string $component Client-side component name.
     * @param array<string, mixed> $props Page-specific props.
     * @param array<string, mixed> $viewData Additional data available to the initial root view.
     *
     * @throws BadRequestHttpException if the request context is invalid.
     *
     * @return Response Yii response containing the initial HTML document or Inertia JSON page.
     */
    public function render(string $component, array $props = [], array $viewData = []): Response
    {
        $request = Yii::$app->getRequest();

        // the session is chosen once: a callback that closes it must not leave delivered flashes stored.
        $session = $this->getFlashSession();

        [$errors, $flash, $pending] = $this->readFlashes($session);

        $input = PageInput::create($component, $props, $this->getVersion())
            ->withSharedProps($this->shared)
            ->withErrors($errors)
            ->withFlash($flash)
            ->withEncryptHistory($this->encryptHistory)
            ->withClearHistory($this->clearHistory)
            ->withPreserveFragment($this->preserveFragment)
            ->withSharedPropsExposure($this->exposeSharedProps);

        // Retain validated flashes across protocol or callback failures until a page succeeds.
        foreach ($pending as $key => $value) {
            $session?->setFlash($key, $value);
        }

        $result = $this->getProtocol()->page(
            $this->createRequestContext($request),
            $input,
        );

        if ($result instanceof PageResult) {
            $this->pageObserver?->observe($result->page());

            $this->consumeFlashes($session);
        }

        return $this->createResponse($result, $viewData);
    }

    /**
     * Registers props shared with subsequent page responses in the current request.
     *
     * @param array<string, mixed>|string $key Shared values or a dot-notated prop key.
     * @param mixed $value Value registered when `$key` is a string.
     */
    public function share(array|string $key, mixed $value = null): void
    {
        if (is_array($key)) {
            foreach ($key as $name => $item) {
                $this->shared = $this->withSharedValue($this->shared, explode('.', $name), $item);
            }

            return;
        }

        $this->shared = $this->withSharedValue($this->shared, explode('.', $key), $value);
    }

    /**
     * Applies protocol headers to a Yii response.
     *
     * The `Vary` header is merged with existing values instead of replacing them.
     *
     * @param Response $response Yii response that receives the headers.
     * @param array<string, string> $headers Protocol headers indexed by name.
     */
    private function applyHeaders(Response $response, array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Vary') === 0) {
                $this->mergeVaryHeader($response, $value);
            } else {
                $response
                    ->getHeaders()
                    ->set($name, $value);
            }
        }
    }

    /**
     * Consumes every flash of the session the page read them from, after a page result is rendered.
     *
     * @param Session|null $session Session selected by {@see getFlashSession()} before the page was built, or `null`
     * when no session was read.
     */
    private function consumeFlashes(Session|null $session): void
    {
        $session?->getAllFlashes(true);
    }

    /**
     * Creates a framework-neutral protocol context from a Yii request.
     *
     * @param Request $request Yii request to adapt.
     *
     * @throws BadRequestHttpException if Yii supplies invalid request data.
     *
     * @return RequestContext Validated request data consumed by the protocol core.
     */
    private function createRequestContext(Request $request): RequestContext
    {
        $supported = [
            Header::ERROR_BAG->value,
            Header::EXCEPT_ONCE_PROPS->value,
            Header::INERTIA->value,
            Header::INFINITE_SCROLL_MERGE_INTENT->value,
            Header::PARTIAL_COMPONENT->value,
            Header::PARTIAL_DATA->value,
            Header::PARTIAL_EXCEPT->value,
            Header::PURPOSE->value,
            Header::RESET->value,
            Header::VERSION->value,
        ];
        $headers = [];

        foreach ($supported as $name) {
            $value = $request->getHeaders()->get($name);

            if (is_string($value)) {
                $headers[$name] = $value;
            }
        }

        try {
            return new RequestContext(
                method: $request->getMethod(),
                url: $request->getUrl(),
                absoluteUrl: $request->getAbsoluteUrl(),
                headers: $headers,
            );
        } catch (InvalidRequestContextException $exception) {
            throw new BadRequestHttpException(
                $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * Creates a Yii response from a protocol result.
     *
     * @param ProtocolResult $result Protocol result to map.
     * @param array<string, mixed> $viewData Additional data available to the initial root view.
     *
     * @return Response Current application response populated from the protocol result.
     */
    private function createResponse(
        ProtocolResult $result,
        array $viewData = [],
    ): Response {
        return $this->mapResultToResponse($result, Yii::$app->getResponse(), $viewData);
    }

    /**
     * Returns the session whose flashes the current request can read without starting a session for a new visitor.
     *
     * An inactive session is used only when the request carries its ID, as reported by
     * {@see Session::getHasSessionId()}, or when it does not use cookies, so the adapter never emits a session cookie
     * for a visitor who has no session.
     *
     * @return Session|null Session to read, or `null` when there is no session component or no session to resume.
     */
    private function getFlashSession(): Session|null
    {
        if (!Yii::$app->has('session')) {
            return null;
        }

        $session = Yii::$app->getSession();

        return $session->getIsActive() || $session->getHasSessionId() || $session->getUseCookies() === false
            ? $session
            : null;
    }

    /**
     * Returns the configured protocol service or creates the default service lazily.
     *
     * @return Protocol Protocol service used to resolve Inertia responses.
     */
    private function getProtocol(): Protocol
    {
        return $this->protocol ??= Protocol::create(eventDispatcher: $this->eventDispatcher);
    }

    /**
     * Invokes the version resolver with zero arguments or the current request according to its declared arity.
     *
     * @param (Closure(): mixed)|(Closure(Request): mixed) $version Version resolver to invoke.
     *
     * @return mixed Value returned by the version resolver.
     */
    private function invokeVersion(Closure $version): mixed
    {
        return (new ReflectionFunction($version))->getNumberOfParameters() === 0
            ? $version()
            : $version(Yii::$app->getRequest());
    }

    /**
     * Applies a protocol result to the supplied Yii response.
     *
     * @param ProtocolResult $result Protocol result to map.
     * @param Response $response Yii response to populate.
     * @param array<string, mixed> $viewData Additional data available to the initial root view.
     *
     * @return Response Populated Yii response.
     */
    private function mapResultToResponse(
        ProtocolResult $result,
        Response $response,
        array $viewData = [],
    ): Response {
        $headers = $response->getHeaders();

        foreach ([Header::INERTIA, Header::LOCATION, Header::REDIRECT, Header::VERSION] as $header) {
            $headers->remove($header->value);
        }

        $response->setStatusCode($result->statusCode());

        $this->applyHeaders($response, $result->headers());

        if ($result instanceof InertiaPageResult) {
            $response->format = Response::FORMAT_JSON;

            $response->content = null;

            $response->data = $result->page();

            return $response;
        }

        if ($result instanceof InitialPageResult) {
            $page = $result->page();

            $response->format = Response::FORMAT_HTML;

            $response->data = null;

            $response->content = Yii::$app
                ->getView()
                ->renderFile(
                    $this->rootView,
                    [
                        ...$viewData,
                        'id' => $this->id,
                        'page' => $page,
                        'pageJson' => Json::htmlEncode($page->toArray()),
                    ],
                );

            return $response;
        }

        $response->format = Response::FORMAT_RAW;
        $response->content = '';
        $response->data = null;

        return $response;
    }

    /**
     * Merges comma-separated `Vary` values while treating token names case-insensitively.
     *
     * @param Response $response Yii response whose `Vary` header is updated.
     * @param string $value Header value containing the tokens to merge.
     */
    private function mergeVaryHeader(Response $response, string $value): void
    {
        $existing = $response
            ->getHeaders()
            ->get('Vary', [], false);

        $values = [];

        foreach ([...$existing, $value] as $header) {
            foreach (explode(',', $header) as $token) {
                $token = trim($token);

                if ($token !== '' && !isset($values[strtolower($token)])) {
                    $values[strtolower($token)] = $token;
                }
            }
        }

        if ($values !== []) {
            $response
                ->getHeaders()
                ->set('Vary', isset($values['*']) ? '*' : implode(', ', $values));
        }
    }

    /**
     * Reads session flashes without consuming them and separates validation errors from other flash data.
     *
     * Returns empty values without starting a session when there is no session to read.
     *
     * @param Session|null $session Session selected by {@see getFlashSession()}, or `null` when there is none to read.
     *
     * @throws InvalidConfigException if flash keys or validation errors have an unsupported structure.
     *
     * @return array{
     *   array<string, list<string>|string>,
     *   array<string, mixed>,
     *   array<string, mixed>,
     * } Validation errors, remaining flashes, and the complete flash snapshot.
     */
    private function readFlashes(Session|null $session): array
    {
        if ($session === null) {
            return [[], [], []];
        }

        $pending = [];

        foreach ($session->getAllFlashes() as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidConfigException(
                    Message::SESSION_FLASH_KEY_INVALID->getMessage(),
                );
            }

            $pending[$key] = $value;
        }

        $errors = [];
        $flashes = $pending;

        if (array_key_exists($this->errorFlashKey, $flashes)) {
            $errors = $this->validateErrors($flashes[$this->errorFlashKey]);

            unset($flashes[$this->errorFlashKey]);
        }

        return [$errors, $flashes, $pending];
    }

    /**
     * Resolves a Yii redirect reference against the current request before core URL validation.
     */
    private function resolveRedirectUrl(RequestContext $request, string $url): string
    {
        if (str_starts_with($url, '//')) {
            return Url::ensureScheme($url, explode(':', $request->absoluteUrl)[0]);
        }

        if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/)/i', $url) === 1) {
            return $url;
        }

        if ($url === '' || str_starts_with($url, '#')) {
            return "{$request->absoluteUrl}$url";
        }

        $base = explode('?', $request->absoluteUrl)[0];

        if (str_starts_with($url, '?')) {
            return "{$base}{$url}";
        }

        $segments = explode('/', $base);

        array_pop($segments);

        return implode('/', $segments) . '/' . $url;
    }

    /**
     * Validates and normalizes the configured validation-error flash value.
     *
     * @param mixed $value Error flash value to validate.
     *
     * @throws InvalidConfigException if the error value does not contain supported validation messages.
     *
     * @return array<string, list<string>|string> Validation messages indexed by field name.
     */
    private function validateErrors(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidConfigException(
                Message::ERROR_FLASH_INVALID->getMessage(),
            );
        }

        $errors = [];

        foreach ($value as $key => $messages) {
            if (!is_string($key)) {
                throw new InvalidConfigException(
                    Message::ERROR_KEY_INVALID->getMessage(),
                );
            }

            if (is_string($messages)) {
                $errors[$key] = $messages;

                continue;
            }

            if (!is_array($messages) || !array_is_list($messages)) {
                throw new InvalidConfigException(
                    Message::ERROR_VALUE_INVALID->getMessage(),
                );
            }

            $normalized = [];

            foreach ($messages as $message) {
                if (!is_string($message)) {
                    throw new InvalidConfigException(
                        Message::ERROR_MESSAGE_LIST_INVALID->getMessage(),
                    );
                }

                $normalized[] = $message;
            }

            $errors[$key] = $normalized;
        }

        return $errors;
    }

    /**
     * Returns a nested value tree with a value assigned at the supplied path.
     *
     * @param array<array-key, mixed> $values Existing value tree.
     * @param non-empty-list<string> $path Nested path segments.
     * @param mixed $value Value to assign.
     *
     * @return array<array-key, mixed> Updated value tree.
     */
    private function withNestedValue(array $values, array $path, mixed $value): array
    {
        $key = array_shift($path);

        if ($path === []) {
            $values[$key] = $value;

            return $values;
        }

        $nested = $values[$key] ?? [];

        $values[$key] = $this->withNestedValue(is_array($nested) ? $nested : [], $path, $value);

        return $values;
    }

    /**
     * Returns shared props with a value assigned at the supplied path.
     *
     * @param array<string, mixed> $values Existing shared props.
     * @param non-empty-list<string> $path Nested path segments.
     * @param mixed $value Value to assign.
     *
     * @return array<string, mixed> Updated shared props.
     */
    private function withSharedValue(array $values, array $path, mixed $value): array
    {
        $key = array_shift($path);

        if ($path === []) {
            $values[$key] = $value;

            return $values;
        }

        $nested = $values[$key] ?? [];

        $values[$key] = $this->withNestedValue(is_array($nested) ? $nested : [], $path, $value);

        return $values;
    }
}
