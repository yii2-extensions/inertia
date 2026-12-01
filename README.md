<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">Inertia for Yii2</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/inertia/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/inertia/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii2-extensions/inertia" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii2-extensions/inertia.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii2-extensions/inertia/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii2-extensions%2Finertia%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii2-extensions/inertia/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/inertia/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <em>Connect Yii requests, responses, views, sessions, and redirects to the Inertia protocol</em>
</p>

## Architecture

[`php-forge/inertia`](https://github.com/php-forge/inertia) owns the Inertia protocol, page model, prop resolution,
headers, redirects, and result objects. This package connects that core to Yii requests, responses, views, and sessions.
The application supplies its JavaScript client, component resolver, and asset build.

## Installation

Applications on Yii 2.0 need a Bower asset source such as Asset Packagist; the installation guide covers it.

```bash
composer require yii2-extensions/inertia:^0.6
```

See the [installation guide](https://github.com/yii2-extensions/inertia/blob/main/docs/installation.md) for Yii
development-line resolution, bootstrap registration, CSRF configuration, and frontend setup.

## Quick start

A billing application: an invoice list with filters, totals that load after the page is on screen, a form that reports
validation errors, and a checkout hosted by a payment provider.

Register the adapter in the existing web application configuration:

```php
use yii\inertia\{Bootstrap, Manager};
use yii\inertia\web\Request;
use yii\web\JsonParser;

return [
    'bootstrap' => [Bootstrap::class],
    'components' => [
        'inertia' => [
            'class' => Manager::class,
            // Changes with the build output. An Inertia GET from an outdated client gets a 409 and reloads the page.
            'version' => static fn(): string => (string) hash_file(
                'sha256',
                Yii::getAlias('@webroot/build/manifest.json'),
            ),
            // Sent with every page. A partial reload that does not ask for `auth` never runs the closure.
            'shared' => [
                'auth' => [
                    'user' => static fn(): array|null => Yii::$app->user->isGuest
                        ? null
                        : ['id' => Yii::$app->user->getId()],
                ],
            ],
        ],
        'request' => [
            // Reads the CSRF token from the X-XSRF-TOKEN header, which the client fills from the XSRF-TOKEN cookie.
            'class' => Request::class,
            'cookieValidationKey' => getenv('COOKIE_VALIDATION_KEY'),
            'parsers' => ['application/json' => JsonParser::class],
        ],
    ],
];
```

Return pages and ordinary Yii redirects from the controller:

```php
use Yii;
use yii\filters\VerbFilter;
use yii\inertia\Inertia;
use yii\inertia\web\Controller;
use yii\web\Response;

final class InvoiceController extends Controller
{
    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['create' => ['POST'], 'delete' => ['DELETE']],
            ],
        ];
    }

    public function actionIndex(string $status = 'open'): Response
    {
        return $this->inertia(
            'Invoices/Index',
            [
                'filters' => ['status' => $status],
                // A closure runs only when its prop is sent: a partial reload asking for `totals` skips this query.
                'invoices' => static fn(): array => Invoice::find()->where(['status' => $status])->asArray()->all(),
                // Left out of the first response. The client fetches it once the page is on screen.
                'totals' => Inertia::defer(
                    static fn(): array => ['outstanding' => Invoice::find()->where(['status' => 'open'])->sum('amount')],
                ),
                // Sent once, then kept by the client for an hour and left out of its later visits.
                'currencies' => Inertia::once(static fn(): array => Currency::find()->select('code')->column())
                    ->until(3600),
                // Resolved only when a partial reload names it, such as when the user opens the history panel.
                'history' => Inertia::optional(static fn(): array => AuditLog::find()->limit(20)->asArray()->all()),
            ],
        );
    }

    public function actionCreate(): Response
    {
        $invoice = new Invoice();

        $invoice->load($this->request->post(), '');

        if (!$invoice->save()) {
            // The `errors` flash becomes `props.errors` on the page that follows the redirect.
            Yii::$app->session->setFlash('errors', $invoice->getErrors());

            return $this->redirect(['index']);
        }

        // Every other flash arrives in the page's top-level `flash` field.
        Yii::$app->session->setFlash('success', 'Invoice created.');

        return $this->redirect(['index']);
    }

    public function actionDelete(int $id): Response
    {
        Invoice::findOne($id)?->delete();

        // Yii answers 302. For an Inertia DELETE, PUT or PATCH the adapter sends 303, so the client follows with GET.
        return $this->redirect(['index']);
    }

    public function actionPay(int $id): Response
    {
        // Leaves the application: 409 with X-Inertia-Location for an Inertia visit, a plain 302 otherwise.
        return $this->location("https://pay.example.com/checkout/{$id}");
    }
}
```

The first visit to `/invoice/index` returns the HTML document with the page embedded as JSON. The client's next visit
carries `X-Inertia: true` and receives only the page:

```json
{
    "component": "Invoices/Index",
    "props": {
        "auth": { "user": { "id": 1 } },
        "filters": { "status": "paid" },
        "invoices": [{ "id": 7, "status": "paid", "amount": 120 }],
        "currencies": ["EUR", "USD"],
        "errors": {}
    },
    "url": "/invoice/index?status=paid",
    "version": "1796120000",
    "deferredProps": { "default": ["totals"] },
    "sharedProps": ["auth"],
    "onceProps": {
        "currencies": { "prop": "currencies", "expiresAt": 1796123600000 }
    }
}
```

`totals` and `history` are absent: the client requests `totals` in a partial reload as soon as the page renders, and
`history` only when the component asks for it. After a rejected `actionCreate()`, the same page arrives with
`"errors": { "amount": ["Amount cannot be blank."] }`.

The default root view carries the page payload but loads no frontend bundle. The
[Configuration Guide](https://github.com/yii2-extensions/inertia/blob/main/docs/configuration.md) covers the
application-owned root view and the CSRF cookie, and the
[Usage Examples](https://github.com/yii2-extensions/inertia/blob/main/docs/examples.md) cover merge and infinite-scroll
props.

## Documentation

Practical guides and examples for page responses, shared props, and form validation.

- 📚 [Installation guide](https://github.com/yii2-extensions/inertia/blob/main/docs/installation.md): Composer,
  bootstrap, CSRF, and frontend setup.
- ⚙️ [Configuration and adapter reference](https://github.com/yii2-extensions/inertia/blob/main/docs/configuration.md):
  manager options, props, root views, and responses.
- 💡 [Usage examples](https://github.com/yii2-extensions/inertia/blob/main/docs/examples.md): controllers, prop recipes,
  validation, and redirects.
- 🔄 [Upgrade guide](UPGRADE.md) and
  [migration guide](https://github.com/yii2-extensions/inertia/blob/main/docs/migration.md): application changes for
  existing installations.
- 🧪 [Testing guide](https://github.com/yii2-extensions/inertia/blob/main/docs/testing.md): PHPUnit, static analysis,
  mutation, and documentation checks.

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/inertia/reference/) generated from
the PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/inertia/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://yii2-framework.github.io/docs/project/ai-agents/) covers skill installation, client setup and
verification.

- 🤖 [`yii2-inertia-integration` skill](https://github.com/yii2-extensions/inertia/blob/main/docs/agents.md): Yii 22
  adapter setup, root views, props, validation flashes, signed CSRF cookies, redirects, observers and 0.1 upgrades.
- 🧭 [`yii2-framework` skill](https://yii2-framework.github.io/docs/guide/skills/yii2-framework/): Yii 22.0 application
  conventions.

The hosted documentation covers Yii 22.0. If it does not match the installed revision or is unavailable, use the
[repository guides](#documentation), the [skill source](skills/yii2-inertia-integration/SKILL.md), the source PHPDoc and
the [changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii 2.0.55+](https://img.shields.io/badge/%3E%3D2.0.55-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.55)
[![Yii 22.0.x](https://img.shields.io/badge/22.0.x-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)
[![Latest Stable Version](https://img.shields.io/packagist/v/yii2-extensions/inertia.svg?style=for-the-badge&logo=packagist&logoColor=white&label=Stable)](https://packagist.org/packages/yii2-extensions/inertia)
[![Total Downloads](https://img.shields.io/packagist/dt/yii2-extensions/inertia.svg?style=for-the-badge&logo=composer&logoColor=white&label=Downloads)](https://packagist.org/packages/yii2-extensions/inertia)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii2-extensions/inertia/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii2-extensions/inertia/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii2-extensions/inertia/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F1196150046%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/1196150046?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/inertia/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/inertia)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/inertia/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/inertia/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
