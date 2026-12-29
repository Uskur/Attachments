<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\TestApp;

use Cake\Error\Middleware\ErrorHandlerMiddleware;
use Cake\Http\BaseApplication;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\Middleware\RoutingMiddleware;
use Uskur\Attachments\AttachmentsPlugin;

class Application extends BaseApplication
{
    public function bootstrap(): void
    {
        // BaseApplication loads the plugin's routes as this test application's routes.
        $this->addPlugin(AttachmentsPlugin::class, ['bootstrap' => false, 'routes' => false]);
    }

    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        return $middlewareQueue
            ->add(new ErrorHandlerMiddleware())
            ->add(new RoutingMiddleware($this));
    }
}
