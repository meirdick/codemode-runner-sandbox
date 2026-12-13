<?php

// The sandbox runner for the corpus diff tool of the code mode project
// (SPEC.md rule 16.5), one variant for each provider and bridge. The tool
// and the corpus are not in this repository. The tool loads this file with
// --runner=<this file>.

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, basename(__FILE__).": a runner file for the corpus diff tool of the code mode project. The tool and the corpus are not in this repository. This file does nothing alone.\n");
    exit(1);
}

use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;

require dirname(__DIR__).'/vendor/autoload.php';

$variants = [];
foreach (['docker', 'podman'] as $provider) {
    foreach (Bridge::cases() as $bridge) {
        $variants["{$provider}-{$bridge->value}"] = fn () => new SandboxRunner(new DockerCliAdapter($provider), $bridge);
    }
}

return $variants;
