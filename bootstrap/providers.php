<?php

declare(strict_types=1);

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\AuditServiceProvider::class,
    App\Providers\AutomationServiceProvider::class,
    App\Providers\ConversationsServiceProvider::class,
    App\Providers\EgressServiceProvider::class,
    App\Providers\FortifyServiceProvider::class,
    App\Providers\HorizonServiceProvider::class,
    App\Providers\ModulesServiceProvider::class,
    App\Providers\TelegramServiceProvider::class,
    App\Providers\TenancyServiceProvider::class,
    App\Providers\KbServiceProvider::class,
    App\Providers\ManagedHostServiceProvider::class,
    App\Providers\WebchatServiceProvider::class,
];
