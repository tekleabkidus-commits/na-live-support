<?php

declare(strict_types=1);

use App\Domain\Branding\Assets\StaffPictures;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/BrandingSupport.php';

/* R-D10-2: a person's own picture beside their name, for colleagues and for nobody else. */

function putFace(User $user, string $bytes, string $name = 'me.png'): TestResponse
{
    $response = test()->actingAs($user, 'staff')->post('https://localhost/admin/settings/picture', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);
    bindTenant($GLOBALS['__settings_tenant']);

    return $response;
}

it('a person without any right puts up their own picture, changes it and takes it down, and all of it is on record', function (): void {
    brandScene();
    $agent = settingsPerson(['inbox.view'], 'Plain Agent');
    expect(settingsApi($agent, 'GET', '/picture')->assertOk()->json('picture'))->toBeNull();

    $first = putFace($agent, brandPng(600, 400))->assertCreated()->json('picture');
    expect(settingsApi($agent, 'GET', '/picture')->json('picture'))->toBe($first)->and(app(StaffPictures::class)->all())->toBe([$agent->identifier() => $first]);

    // Small and private: the browser may keep it, a proxy may not, and the address changes with the picture.
    $shown = test()->actingAs($agent, 'staff')->get('https://localhost'.$first)->assertOk();
    bindTenant($GLOBALS['__settings_tenant']);
    expect(getimagesizefromstring((string) $shown->getContent())[0])->toBeLessThanOrEqual(256)->and($shown->headers->get('Cache-Control'))->toContain('private');
    $second = putFace($agent, brandPng(500, 500, [200, 10, 10]))->assertCreated()->json('picture');
    expect($second)->not->toBe($first)->and(DB::table('brand_assets')->whereNull('removed_at')->count())->toBe(1);

    settingsApi($agent, 'DELETE', '/picture')->assertOk();
    settingsApi($agent, 'DELETE', '/picture')->assertOk(); // twice is no fault and no second entry
    expect(app(StaffPictures::class)->all())->toBe([])->and(auditPayloads('staff.picture_removed'))->toHaveCount(1)
        ->and(array_column(auditPayloads('branding.asset_uploaded'), 'kind'))->toBe(['staff_picture', 'staff_picture']);
});

it('the door for logos never answers with a face, and another company does not find it', function (): void {
    [, $admin] = brandScene();
    $face = putFace($admin, brandPng(300, 300))->assertCreated()->json('picture');
    $asset = DB::table('staff_pictures')->value('asset_id');
    test()->get("https://localhost/brand/{$asset}")->assertNotFound();
    test()->flushSession();

    [, $stranger] = settingsScene();
    test()->actingAs($stranger, 'staff')->get('https://localhost'.$face)->assertNotFound();
});

it('refuses what is no picture in words, and changes nothing', function (): void {
    brandScene();
    $agent = settingsPerson(['inbox.view'], 'Plain Agent');
    expect(putFace($agent, 'MZ not a picture', 'me.png')->assertStatus(422)->json('detail'))->toBeString()->not->toContain('branding.')
        ->and(DB::table('staff_pictures')->count())->toBe(0);
});
