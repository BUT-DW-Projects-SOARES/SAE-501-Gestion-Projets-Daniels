<?php

use App\Kernel;

require_once dirname(__DIR__, 2) . '/app-sae501/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
