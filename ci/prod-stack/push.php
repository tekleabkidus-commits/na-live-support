<?php

/** TEST ONLY: publish one live update the way the application does (run.sh). */

declare(strict_types=1);

use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
require getcwd().'/bootstrap/app.php';
app(Kernel::class)->bootstrap();

$reverb = app(Factory::class)->connection('reverb');
assert($reverb instanceof Broadcaster);
$reverb->broadcast(['production-proof'], 'proof.push', ['text' => 'hello from the app']);
echo "published\n";
