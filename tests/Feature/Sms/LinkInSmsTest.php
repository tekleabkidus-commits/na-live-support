<?php

declare(strict_types=1);

use App\Domain\Sms\Catalog\SendableEvent;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Domain\Sms\Templates\TemplateWriter;
use App\Models\SmsTemplate;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/PipelineSupport.php';
require_once __DIR__.'/../CustomerPages/CustomerPageSupport.php';

/*
| Doc 14 FR-04 / FR-06 / SEC-05 / AC-10, ADR 0086 — a link in an SMS opens a page: the template names the article, the
| gateway gets an address that answers, and when there is nothing to open no SMS leaves with a dead link.
*/

/** The pipeline scene plus a published article and an `en` ticket_resolved template that links to it. */
function smsLinkScene(): array
{
    Queue::fake();
    $scene = smsPipeScene();
    $s = $scene + ['admin' => kbActor(['kb.categories.manage', 'kb.articles.create', 'kb.articles.edit', 'kb.articles.publish', 'kb.view_internal'], 'sms link admin')];
    $s['category_id'] = test()->actingAs($s['admin'], 'staff')->postJson('https://localhost/admin/kb/categories', ['name' => ['en' => '[FIXTURE] Help', 'am' => 'እገዛ'], 'slug' => 'help'])->assertStatus(201)->json('id');
    bindTenant($s['tenant']);
    $article = customerPageArticle($s);
    DB::table('customers')->where('id', $s['ticket']->customer_id)->update(['language' => 'en']);

    config(['sms.links.hosts' => ['s.nabet.example']]);
    app(SettingsRepository::class)->set('sms.link.domain', 's.nabet.example');
    $template = SmsTemplate::query()->where('event', 'ticket_resolved')->where('language', 'en')->firstOrFail();
    app(TemplateWriter::class)->publish($template, 'Resolved. Read more: {{link}}', $s['user']->identifier(), linkArticleId: $article['article_id']);

    return $s + ['article' => $article, 'template' => $template];
}

/** @return object{state: string, rendered_body: ?string, skip_reason: ?string} */
function smsLinkSend(array $s): object
{
    $id = (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(new SendRequest(SendableEvent::TicketResolved, $s['ticket']->customer_id, $s['ticket']->identifier())))->smsMessageId;
    smsPipeRunJob($id);
    bindTenant($s['tenant']);

    return DB::table('sms_messages')->where('id', $id)->first(['state', 'rendered_body', 'skip_reason']);
}

it('the address in the SMS that reached the gateway opens the article', function (): void {
    $s = smsLinkScene();
    $sms = smsLinkSend($s);
    expect($sms->state)->toBe('sent')->and($sms->rendered_body)->toMatch('~^Resolved\. Read more: https://s\.nabet\.example/s/a\.en\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{8}$~');

    customerOpens((string) parse_url(trim((string) strrchr((string) $sms->rendered_body, ' ')), PHP_URL_PATH))->assertOk()->assertSee('[FIXTURE] Withdrawal times');
});

it('no dead link leaves: without a domain, with one that does not lead here, or after the article is gone, the template\'s own policy decides (FR-06)', function (string $broken): void {
    $s = smsLinkScene();
    match ($broken) {
        'no domain' => app(SettingsRepository::class)->set('sms.link.domain', ''),
        'a domain that is not ours' => config(['sms.links.hosts' => []]),
        'the article was taken back' => $this->actingAs($s['admin'], 'staff')->postJson('https://localhost/admin/kb/variants/'.$s['article']['variant_id'].'/unpublish')->assertOk(),
    };
    bindTenant($s['tenant']);

    $skipped = smsLinkSend($s);
    expect($skipped->state)->toBe('skipped')->and($skipped->skip_reason)->toBe('render_missing_variable')->and($skipped->rendered_body)->toBeNull();

    app(TemplateWriter::class)->update($s['template']->refresh(), ['on_missing' => 'fallback_text', 'fallback_text' => 'Resolved. Ask us in the chat.'], $s['user']->identifier());
    $fallback = smsLinkSend($s);
    expect($fallback->state)->toBe('sent')->and($fallback->rendered_body)->toBe('Resolved. Ask us in the chat.');
})->with(['no domain', 'a domain that is not ours', 'the article was taken back']);

it('a version keeps its own article: a rollback brings the old link back, and a version without {{link}} keeps none', function (): void {
    $s = smsLinkScene();
    $writer = app(TemplateWriter::class);
    $template = $s['template']->refresh();
    $linked = (int) DB::table('sms_template_versions')->where('id', $template->live_version_id)->value('version');

    $plain = $writer->publish($template, 'Resolved.', $s['user']->identifier(), linkArticleId: $s['article']['article_id']);
    expect($plain->link_article_id)->toBeNull();
    expect($writer->rollback($template->refresh(), $linked, $s['user']->identifier())->link_article_id)->toBe($s['article']['article_id']);
});

it('the screens offer only what works: the names that lead here, and the published public articles', function (): void {
    $s = smsLinkScene();
    customerPageArticle($s, '[FIXTURE] Inside', 'internal');
    kbArticle($s, '[FIXTURE] Only a draft');
    $admin = ticketActor(['sms.templates.view', 'settings.view', 'settings.edit', 'sms.gateways.view'], 'sms link screens');
    bindTenant($s['tenant']);

    $this->actingAs($admin, 'staff')->get('https://localhost/admin/sms/templates')->assertOk()
        ->assertInertia(fn ($page) => $page->where('link_articles', [['id' => $s['article']['article_id'], 'title' => '[FIXTURE] Withdrawal times']]));
    bindTenant($s['tenant']);

    $save = fn (string $domain) => $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/sms/settings', ['link_domain' => $domain]);
    $save('somebody-else.example')->assertStatus(422);
    bindTenant($s['tenant']);
    expect(app(SettingsRepository::class)->get('sms.link.domain'))->toBe('s.nabet.example');
    $save('')->assertOk();
    bindTenant($s['tenant']);
    expect(app(SettingsRepository::class)->get('sms.link.domain'))->toBe('');
});
