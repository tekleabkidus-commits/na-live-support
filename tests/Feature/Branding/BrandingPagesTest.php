<?php

declare(strict_types=1);

use App\Domain\Branding\BrandingDesk;

require_once __DIR__.'/../Settings/SettingsSupport.php';

it('opens every part of the branding pages for somebody who may read the settings', function (string $tab): void {
    [, $admin] = settingsScene(['settings.view', 'branding.edit']);
    settingsPage($admin, '/branding/'.$tab)->assertOk();
})->with(BrandingDesk::TABS);
