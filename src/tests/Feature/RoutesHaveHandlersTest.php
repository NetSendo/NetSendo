<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Every declared route leads to code: a resource route without its method answers with a server error. */
class RoutesHaveHandlersTest extends TestCase
{
    public function test_every_route_points_to_a_method_that_exists(): void
    {
        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$controller, $method] = explode('@', $action);

            if (class_exists($controller) && ! method_exists($controller, $method)) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$action;
            }
        }

        $this->assertSame([], $missing, 'Routes without a controller method');
    }
}
