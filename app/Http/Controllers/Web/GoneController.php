<?php
declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Response;
use App\Http\Controllers\Controller;

/**
 * The page for 410 Gone and 451 answers from the redirect rules (1.4.0):
 * the theme's 404 template, with its own message.
 */
class GoneController extends Controller
{
    use RendersTheme;

    public function page(string $message = 'This page has been removed.'): Response
    {
        return $this->notFound($message);
    }
}
