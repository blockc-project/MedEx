<?php

declare(strict_types=1);

namespace MedEx\Core;

use MedEx\Exceptions\HttpException;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Http\Router;
use MedEx\Middleware\FieldRules;
use MedEx\Middleware\Middleware;
use MedEx\Middleware\SecurityHeaders;
use PDOException;
use Throwable;

/**
 * The application: receives a Request, runs it through middleware, finds the
 * controller action in the Router, and turns any error into a JSON answer.
 *
 *   Request -> SecurityHeaders -> FieldRules -> Router -> Controller -> Response
 */
final class App
{
    /** @var Middleware[] */
    private array $middleware;

    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
        ?array $middleware = null
    ) {
        $this->middleware = $middleware ?? [new SecurityHeaders(), new FieldRules()];
    }

    public static function create(?Container $container = null): self
    {
        $router = new Router();
        (require MEDEX_BACKEND_ROOT . '/routes.php')($router);
        return new self($router, $container ?? new Container());
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $request): Response
    {
        $pipeline = array_reduce(
            array_reverse($this->middleware),
            fn (callable $next, Middleware $mw) => fn (Request $r) => $this->guard(fn () => $mw->handle($r, $next)),
            fn (Request $r) => $this->guard(fn () => $this->dispatch($r))
        );
        return $pipeline($request);
    }

    private function dispatch(Request $request): Response
    {
        $match = $this->router->match($request->method(), $request->path());
        [$class, $method] = $match['handler'];

        // Create the PHP backend's own tables on first use (API calls only, not image downloads).
        if (str_starts_with($request->path(), '/api/') && $this->container->db()->isConfigured() && $this->container->db()->isConnected()) {
            $this->container->schema()->ensure();
        }
        $controller = new $class($this->container);
        return $controller->{$method}($request->withParams($match['params']));
    }

    /** Converts exceptions into {"ok": false, "error": "..."} responses. */
    private function guard(callable $fn): Response
    {
        try {
            return $fn();
        } catch (HttpException $e) {
            $response = Response::error($e->status(), $e->getMessage(), $e->extra());
            foreach ($e->headers() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
            return $response;
        } catch (PDOException $e) {
            // Log the real database error on the server; never send SQL details to the browser.
            error_log('[MedEx DB Error] ' . $e->getMessage());
            return Response::error(500, 'Database operation failed. Please retry.');
        } catch (Throwable $e) {
            error_log('[MedEx Error] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return Response::error(500, 'Unexpected server error. Please retry.');
        }
    }
}
