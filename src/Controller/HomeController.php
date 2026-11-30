<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * The route (app_home, GET /) is declared in config/routes/home.php, not with an attribute.
 */
final class HomeController extends AbstractController
{
    public function __invoke(): Response
    {
        return $this->redirectToRoute('app_station_index');
    }
}
