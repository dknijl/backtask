<?php

namespace Tests;

use Illuminate\Foundation\Application;

trait UsesNativeApplication
{
    public function createApplication(): Application
    {
        $previous = $_ENV['PLANE_RUNTIME'] ?? null;
        $server = $_SERVER['PLANE_RUNTIME'] ?? null;
        $_ENV['PLANE_RUNTIME'] = $_SERVER['PLANE_RUNTIME'] = 'native';
        try {
            return parent::createApplication();
        } finally {
            unset($_ENV['PLANE_RUNTIME'], $_SERVER['PLANE_RUNTIME']);
            if ($previous !== null) {
                $_ENV['PLANE_RUNTIME'] = $previous;
            }
            if ($server !== null) {
                $_SERVER['PLANE_RUNTIME'] = $server;
            }
        }
    }
}
