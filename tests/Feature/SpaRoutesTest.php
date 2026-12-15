<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every GET route that renders an Inertia page must be recognised by resources/js/inertiaRoutes.js. When it is not,
 * SmartLink renders a plain <a> and the click becomes a full browser reload (slow) instead of a single-page navigation.
 */
class SpaRoutesTest extends TestCase
{
    /** Routes that intentionally stay full page loads (auth pages: they render before the app shell exists). */
    private const PLAIN = ['login', 'login/two-factor'];

    private function jsLists(): array
    {
        $js = file_get_contents(base_path('resources/js/inertiaRoutes.js'));
        $grab = function (string $name) use ($js): array {
            preg_match('/export const '.$name.' = \[(.*?)\];/s', $js, $m);
            preg_match_all("/'([^']+)'/", $m[1] ?? '', $items);

            return $items[1];
        };

        return [$grab('INERTIA_ROUTES'), $grab('INERTIA_PREFIXES')];
    }

    private function isSpaPath(string $path, array $exact, array $prefixes): bool
    {
        if (in_array($path, $exact, true)) {
            return true;
        }
        foreach ($prefixes as $p) {
            if (str_starts_with($path, $p)) {
                return true;
            }
        }

        return false;
    }

    private function rendersInertia(LaravelRoute $route): bool
    {
        $action = $route->getActionName();
        if (! str_contains($action, '@')) {
            return false;
        }
        [$class, $method] = explode('@', $action);
        if (! class_exists($class) || ! method_exists($class, $method)) {
            return false;
        }
        $ref = new ReflectionMethod($class, $method);
        $src = implode('', array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        return (bool) preg_match('/Inertia::render|\binertia\(/', $src);
    }

    public function test_every_inertia_page_is_a_single_page_navigation(): void
    {
        [$exact, $prefixes] = $this->jsLists();
        $missing = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || in_array($route->uri(), self::PLAIN, true) || str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            if (! $this->rendersInertia($route)) {
                continue;
            }
            $path = '/'.ltrim(preg_replace('#/\{[^}]+\}.*$#', '', $route->uri()), '/');
            // A detail route like shopify/products/{id} is reached through its prefix; the list page itself must match exactly.
            if (! $this->isSpaPath($path, $exact, $prefixes) && ! $this->isSpaPath($path.'/', $exact, $prefixes)) {
                $missing[] = $route->uri();
            }
        }

        $this->assertSame([], $missing, "Inertia pages missing from resources/js/inertiaRoutes.js (links to them reload the whole page):\n".implode("\n", $missing));
    }
}
