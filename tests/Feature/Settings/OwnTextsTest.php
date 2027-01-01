<?php

declare(strict_types=1);

use App\Domain\Translations\OperatorTexts;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-06(b), US-02, H-18, H-19 and B6-S14 N02: the words a company wrote itself, on one page,
| each saved through the module that sends it and with that module's own right.
*/

/** @return array<string, array<string, mixed>> */
function ownTexts(App\Models\User $user, string $language = 'am'): array
{
    return collect(settingsPage($user, '/texts?language='.$language.'&show=own')->assertOk()->viewData('page')['props']['operator'])->keyBy('id')->all();
}

it('lists the greeting of each bot and each web chat, the survey, the regulated texts, and the way to the SMS texts', function (): void {
    [$tenant, $widget] = widgetFixture();
    activateTenant($tenant);
    bindTenant($tenant);
    $GLOBALS['__settings_tenant'] = $tenant;
    $user = settingsPerson(['settings.view', 'languages.manage', ...array_values(OperatorTexts::RIGHTS)], 'Every Text Role');
    $bot = App\Models\TelegramBot::query()->create(['telegram_bot_id' => 7000000001, 'username' => 'fixture_words_bot', 'display_name' => 'Words', 'mode' => 'direct', 'status' => 'active'])->id;

    $rows = ownTexts($user);
    $kinds = array_count_values(array_column($rows, 'kind'));
    expect($kinds['survey'])->toBe(8)->and($kinds['rg'])->toBe(2)->and($kinds['welcome'])->toBe(1)->and($kinds['bot'])->toBeGreaterThan(0)
        ->and($rows['sms']['href'])->toBe('/admin/sms/templates')
        ->and($rows['rg:disclosure']['locked'])->toBeFalse();

    // US-02: a person who is no programmer words the greeting of the bot and of the chat anew.
    $greeting = array_values(array_filter(array_keys($rows), static fn (string $id): bool => str_starts_with($id, 'bot:'.$bot)))[0];
    $welcome = 'welcome:'.$widget->getKey();
    foreach ([$greeting => 'ሰላም {{first_name}}! እንዴት እንርዳዎት?', $welcome => 'ወደ ሰላም ቤት እንኳን ደህና መጡ', 'survey:widget.csat.thanks' => 'ስለ አስተያየትዎ እናመሰግናለን!', 'rg:disclosure' => 'እኔ የAI ረዳት ነኝ፤ ሰው አይደለሁም።'] as $id => $words) {
        settingsApi($user, 'PUT', '/texts/am/own', ['id' => $id, 'value' => $words])->assertOk();
        $row = ownTexts($user)[$id];
        expect($row['text'])->toBe($words, $id)->and($row['changed'])->toBeTrue($id);
    }
    expect(DB::table('telegram_templates')->where('bot_id', $bot)->where('language', 'am')->pluck('body')->all())->toContain('ሰላም {{first_name}}! እንዴት እንርዳዎት?')
        ->and(array_column(auditPayloads('translation.own_text_changed'), 'kind'))->toEqualCanonicalizing(['bot', 'welcome', 'rg']);

    // What could not be sent is refused in words.
    settingsApi($user, 'PUT', '/texts/am/own', ['id' => $greeting, 'value' => 'Hi {{surname}}'])->assertStatus(422);
    settingsApi($user, 'PUT', '/texts/am/own', ['id' => $welcome, 'value' => '<b>x</b>'])->assertStatus(422);
    settingsApi($user, 'PUT', '/texts/am/own', ['id' => $welcome, 'value' => str_repeat('a', 301)])->assertStatus(422);
});

it('shows a text whose module is another one\'s as locked, with the right it needs', function (): void {
    [, $user] = settingsScene(['settings.view', 'languages.manage']);
    $rows = ownTexts($user, 'en');
    expect($rows['rg:disclosure']['locked'])->toBeTrue()->and($rows['rg:disclosure']['right'])->toBe('ai.guardrails.edit')
        ->and($rows['survey:widget.csat.thanks']['locked'])->toBeFalse();
});
