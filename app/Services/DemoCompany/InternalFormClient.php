<?php

namespace App\Services\DemoCompany;

use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a form to the app the way the browser does, inside this PHP process.
 *
 * Every demo record goes through the real route, middleware, Form Request and controller, so
 * the statements, settlements and balances come out exactly as when a user saves the screen.
 * Nothing the controllers do is copied here.
 *
 * Only for the console process that builds the demo company (see DemoCompanyBuilder::guardRoutes):
 * it turns off the CSRF and maintenance checks for that process alone.
 */
class InternalFormClient
{
    /**
     * Middleware that would stop a request coming from this process: no CSRF token exists here,
     * deploy.sh runs migrations while the site is in maintenance, and the locale redirects
     * expect a browser session. Auth, company scoping and permissions stay on.
     */
    private const SKIPPED_MIDDLEWARE = [
        \App\Http\Middleware\VerifyCsrfToken::class,
        \App\Http\Middleware\CheckForMaintenanceMode::class,
        \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
        \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
        \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
    ];

    /**
     * Memos the app keeps in static properties for ONE request. In a browser every request is a
     * new PHP process; here they all share one, so each request starts with them empty, as
     * tests/TestCase.php does between tests.
     */
    private const PER_REQUEST_MEMOS = [
        \App\Support\Permissions\PermissionResolver::class => ['nameCache' => [], 'keyCache' => []],
        \App\Models\ForeignExchangeRate::class => ['exchangeRateRequestMemo' => []],
        \App\Services\Api\OdooSync::class => ['deferred' => [], 'depth' => 0],
        \App\Support\Serials\SerialAssigner::class => ['preserved' => []],
        \App\Support\Activity\ActivityLogger::class => ['capture' => [], 'muted' => 0],
        \App\Support\ShareholderAccounts\AccountNumberLabel::class => ['nameCache' => []],
        \App\Http\Middleware\EnforcePermission::class => ['logged' => []],
    ];

    private int $sent = 0;

    /** @var array<string, int> route name => how many times it was sent */
    private array $sentRoutes = [];

    public function __construct(private readonly Application $app) {}

    public function actAs(User $user): void
    {
        config([
            'session.driver' => 'array',
            'mail.default' => 'array',
            'queue.default' => 'sync',
        ]);

        $passThrough = new class
        {
            public function handle($request, \Closure $next)
            {
                return $next($request);
            }
        };

        foreach (self::SKIPPED_MIDDLEWARE as $middleware) {
            $this->app->instance($middleware, $passThrough);
        }

        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');
    }

    /**
     * @param  array<string, mixed>  $routeParameters
     * @param  array<string, mixed>  $payload
     * @param  array<string, UploadedFile>  $files
     */
    public function send(string $method, string $routeName, array $routeParameters, array $payload = [], array $files = []): Response
    {
        $url = route($routeName, $routeParameters);

        return $this->sendToUrl($method, $url, $payload, $files, $routeName);
    }

    /** @param  array<string, mixed>  $payload */
    public function post(string $routeName, array $routeParameters, array $payload = []): Response
    {
        return $this->send('POST', $routeName, $routeParameters, $payload);
    }

    /** @param  array<string, mixed>  $payload */
    public function get(string $routeName, array $routeParameters, array $payload = []): Response
    {
        return $this->send('GET', $routeName, $routeParameters, $payload);
    }

    public function sentCount(): int
    {
        return $this->sent;
    }

    /** @return array<string, int> route name => how many times it was sent */
    public function sentRoutes(): array
    {
        return $this->sentRoutes;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, UploadedFile>  $files
     */
    private function sendToUrl(string $method, string $url, array $payload, array $files, string $label): Response
    {
        $this->forgetPerRequestState();

        $request = Request::create($url, $method, $payload, [], $files, [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        /** @var HttpKernel $kernel */
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $this->sent++;
        $this->sentRoutes[$label] = ($this->sentRoutes[$label] ?? 0) + 1;

        $this->assertAccepted($label, $method, $url, $payload, $request, $response);

        return $response;
    }

    /**
     * The app keeps the company of the current request in a singleton and the user's company
     * list on the user object. Both are read again for every request, like a new page load.
     */
    private function forgetPerRequestState(): void
    {
        $this->app->forgetInstance('currentCompany');

        foreach (self::PER_REQUEST_MEMOS as $class => $properties) {
            if (! class_exists($class)) {
                continue;
            }
            foreach ($properties as $property => $emptyValue) {
                if (property_exists($class, $property)) {
                    (new \ReflectionProperty($class, $property))->setValue(null, $emptyValue);
                }
            }
        }

        Auth::guard('web')->user()?->unsetRelation('companies')->unsetRelation('roles');
    }

    /**
     * A refused form is a failed demo build: a validation error, an error page, or a redirect
     * carrying an error message (most controllers answer a refused business rule with
     * ->with('fail', ...) and a 302).
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertAccepted(string $label, string $method, string $url, array $payload, Request $request, Response $response): void
    {
        $status = $response->getStatusCode();
        $problems = [];

        if (property_exists($response, 'exception') && $response->exception) {
            throw new DemoStepFailed("{$label}: {$method} {$url} threw ".get_class($response->exception).': '.$response->exception->getMessage()
                ."\nPayload: ".mb_substr(json_encode($payload), 0, 3000), 0, $response->exception);
        }

        if ($status >= 400) {
            $problems[] = "HTTP {$status}: ".mb_substr((string) $response->getContent(), 0, 1500);
        }

        // Some inline endpoints answer 200 with {"status": false, "message": ...} when they refuse.
        $json = json_decode((string) $response->getContent(), true);
        if (is_array($json) && array_key_exists('status', $json) && $json['status'] === false) {
            $problems[] = 'status false: '.json_encode($json['message'] ?? $json);
        }

        if ($request->hasSession()) {
            $session = $request->session();
            foreach (['fail', 'error', 'warning'] as $key) {
                if ($session->has($key)) {
                    $problems[] = "{$key}: ".json_encode($session->get($key));
                }
            }
            $errors = $session->get('errors');
            if ($errors && method_exists($errors, 'all') && $errors->all() !== []) {
                $problems[] = 'errors: '.json_encode($errors->all());
            }
            foreach ((array) $session->get('flasher::envelopes', []) as $envelope) {
                // php-flasher keeps each message serialized in the session (Flasher\Laravel\Storage\SessionBag).
                $envelope = is_string($envelope) ? @unserialize($envelope) : $envelope;
                if (is_object($envelope) && method_exists($envelope, 'getType') && $envelope->getType() === 'error') {
                    $problems[] = 'toastr: '.$envelope->getMessage();
                }
            }
        }

        if ($problems !== []) {
            throw new DemoStepFailed("{$label}: {$method} {$url} was refused.\n".implode("\n", $problems)."\nPayload: ".mb_substr(json_encode($payload), 0, 3000));
        }
    }
}
