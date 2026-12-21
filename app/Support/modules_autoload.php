<?php

// Loaded by composer ("autoload.files"): one autoload rule for every Modules/<Name>, no composer.json line per module.
require_once __DIR__.'/Modules/ModuleAutoloader.php';

\App\Support\Modules\ModuleAutoloader::register(dirname(__DIR__, 2).'/Modules');
