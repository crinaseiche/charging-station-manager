<?php

declare(strict_types=1);

use App\Controller\HomeController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// The home route declared in PHP instead of a #[Route] attribute (a learning example of the third style
// next to attributes and YAML; see config/routes/api_sessions.yaml). Same name, path and method as before,
// so templates using path('app_home') and the existing tests are unaffected. A real team would pick one
// convention; this file exists to show the PHP format. Check with: bin/console debug:router app_home
return static function (RoutingConfigurator $routes): void {
    $routes->add('app_home', '/')
        ->controller(HomeController::class)
        ->methods(['GET']);
};
