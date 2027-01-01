<?php

declare(strict_types=1);

use App\Domain\Sms\Rendering\LinkTarget;
use App\Domain\Sms\Rendering\ShortLink;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/CustomerPageSupport.php';

/*
| ADR 0086 — the pages that links to customers open: `/s/…` from an SMS (Doc 14 SEC-05) and `/kb/cite/…` from a chat
| answer (Doc 10 FR-16 / T-06). Read by somebody without a session; the company is found from the article; whatever
| is not a page of ours looks the same (C-10).
*/

// An address of its own for every test, so that no test meets the limit of another one.
beforeEach(fn () => $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]));

function shortPath(string $articleId, string $language = 'en', bool $test = false): string
{
    return '/s/'.ShortLink::write(new LinkTarget('kb_article', $articleId, $language, $test));
}

function viewsOf(string $articleId): int
{
    return DB::table('outbox')->where('name', 'kb.article.viewed')->where('payload->article_id', $articleId)->where('payload->surface', 'link')->count();
}

it('SEC-05: the short link opens the article: the company\'s name, every kind of block, no session, no script, not for search robots', function (): void {
    $s = kbScene();
    $a = kbArticle($s, '[FIXTURE] Withdrawal times');
    customerPagePublish($s, $a['variant_id'], [
        ['id' => 'b1', 'type' => 'heading', 'text' => '[FIXTURE] To telebirr'],
        ['id' => 'b2', 'type' => 'paragraph', 'text' => '[FIXTURE] It takes <b>15</b> minutes & no more.'],
        ['id' => 'b3', 'type' => 'list', 'ordered' => true, 'items' => ['[FIXTURE] First', '[FIXTURE] Second']],
        ['id' => 'b4', 'type' => 'table', 'rows' => [['CBE', '30 min']]],
        ['id' => 'b5', 'type' => 'callout', 'text' => '[FIXTURE] Keep the receipt.'],
    ]);

    $page = customerOpens(shortPath($a['article_id']));

    $page->assertOk()->assertSee((string) $s['tenant']->name)->assertSee('[FIXTURE] Withdrawal times')
        ->assertSee('<h2>[FIXTURE] To telebirr</h2>', false)->assertSee('It takes &lt;b&gt;15&lt;/b&gt; minutes &amp; no more.', false)
        ->assertSee('<ol><li>[FIXTURE] First</li>', false)->assertSee('<td>30 min</td>', false)->assertSee('[FIXTURE] Keep the receipt.')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('X-Frame-Options', 'DENY');
    expect($page->headers->getCookies())->toBe([])
        ->and((string) $page->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $page->getContent())->not->toContain('<script')->not->toContain('<form');
});

it('SEC-05 / C-10 / N-02: a changed link, a wrong signature, an unknown and an internal article and a suspended company get one and the same page', function (): void {
    $s = kbScene();
    $a = customerPageArticle($s);
    $internal = customerPageArticle($s, '[FIXTURE] Payout playbook', 'internal');
    $good = shortPath($a['article_id']);
    $of = static fn (string $path): string => (string) customerOpens($path)->assertNotFound()->getContent();
    $clean = static fn (string $html): string => (string) preg_replace('/nonce="[^"]*"/', '', $html);

    $unknown = $clean($of(shortPath('018f6b2e-0000-7000-8000-00000000dead')));
    expect($unknown)->toContain('This article is no longer available.')->not->toContain((string) $s['tenant']->name);

    $other = substr($good, -1) === 'A' ? 'B' : 'A';
    foreach ([substr($good, 0, -1).$other, str_replace('/s/a.', '/s/t.', $good), str_replace('.en.', '.am.', $good), '/s/x', '/s/a.en.zz.zz', shortPath($internal['article_id']),
        '/kb/cite/'.$internal['article_id'].'/'.$internal['version_id'], '/kb/cite/'.$a['article_id'].'/018f6b2e-0000-7000-8000-00000000dead', '/kb/cite/not-an-id/x'] as $path) {
        expect($clean($of($path)))->toBe($unknown, $path);
    }

    customerOpens($good)->assertOk();
    bindTenant($s['tenant']);
    DB::table('tenants')->where('id', $s['tenant_id'])->update(['state' => 'suspended']);
    expect($clean($of($good)))->toBe($unknown, 'a suspended company does not appear to be operating (Doc 01 FR-05)');
    expect(app(TenantContext::class)->isBound())->toBeFalse('nothing of the company stays bound after the request');
});

it('N-01 / N-02: a link of one company shows that company, whatever the request claims', function (): void {
    $one = kbScene();
    $a = customerPageArticle($one, '[FIXTURE] Of the first');
    $two = kbScene();
    $b = customerPageArticle($two, '[FIXTURE] Of the second');

    customerOpens(shortPath($a['article_id']).'?tenant_id='.$two['tenant_id'], ['X-Tenant-Key' => $two['tenant_id'], 'X-Tenant-Id' => $two['tenant_id']])
        ->assertOk()->assertSee('[FIXTURE] Of the first')->assertDontSee('[FIXTURE] Of the second');
    customerOpens('/kb/cite/'.$a['article_id'].'/'.$b['version_id'])->assertNotFound();
});

it('Doc 10 FR-16 / B9-S03: an old citation says that the article was updated and leads to the current one; after the article is gone it says so; never a 404 for a page that was shown', function (): void {
    $s = kbScene();
    $a = customerPageArticle($s);
    $old = '/kb/cite/'.$a['article_id'].'/'.$a['version_id'];
    customerOpens($old)->assertOk()->assertSee('settle within 30 minutes')->assertSee('data-state="article"', false);

    bindTenant($s['tenant']);
    $newer = customerPagePublish($s, $a['variant_id'], [['id' => 'b1', 'type' => 'paragraph', 'text' => '[FIXTURE] Two hours now.']]);
    $current = '/kb/cite/'.$a['article_id'].'/'.$newer;
    customerOpens($old)->assertOk()->assertSee('data-state="updated"', false)->assertSee('This article was updated.')->assertSee('[FIXTURE] Withdrawal times')
        ->assertSee('href="'.$current.'"', false)->assertDontSee('settle within 30 minutes');
    customerOpens($current)->assertOk()->assertSee('[FIXTURE] Two hours now.');

    bindTenant($s['tenant']);
    $this->actingAs($s['admin'], 'staff')->postJson('https://localhost/admin/kb/variants/'.$a['variant_id'].'/unpublish')->assertOk();
    foreach ([$old, $current, shortPath($a['article_id'])] as $path) {
        customerOpens($path)->assertOk()->assertSee('data-state="removed"', false)->assertSee('This article was updated or removed.')->assertDontSee('Withdrawal times');
    }
});

it('C-08 / BR-05: the page speaks the language of the link, and says it when the article exists only in another one; the neutral page follows the phone', function (): void {
    $s = kbScene();
    $a = customerPageArticle($s);

    customerOpens(shortPath($a['article_id'], 'am'))->assertOk()->assertSee('<html lang="am"', false)->assertSee(__('kb.page.other_language', [], 'am'))->assertSee('<article lang="en">', false);
    customerOpens(shortPath($a['article_id'], 'en'))->assertOk()->assertDontSee(__('kb.page.other_language', [], 'en'));
    customerOpens('/s/none', ['Accept-Language' => 'am-ET,am;q=0.9,en;q=0.5'])->assertNotFound()->assertSee(__('kb.page.unknown', [], 'am'));
});

it('Doc 10 FR-12 / N-14: a reader counts once per opening; a link of a test-send, a preview robot and a HEAD request do not', function (): void {
    $s = kbScene();
    $a = customerPageArticle($s);

    customerOpens(shortPath($a['article_id']))->assertOk();
    customerOpens(shortPath($a['article_id'], test: true))->assertOk()->assertSee('settle within 30 minutes');
    customerOpens(shortPath($a['article_id']), ['User-Agent' => 'TelegramBot (like TwitterBot)'])->assertOk();
    test()->withHeaders(['User-Agent' => 'Mozilla/5.0'])->head('https://localhost'.shortPath($a['article_id']))->assertOk();
    bindTenant($s['tenant']);
    expect(viewsOf($a['article_id']))->toBe(1);

    customerOpens('/kb/cite/'.$a['article_id'].'/'.$a['version_id'])->assertOk();
    bindTenant($s['tenant']);
    expect(viewsOf($a['article_id']))->toBe(2);
});

it('Doc 10 SEC-02: a picture is served only while its article is public and published', function (): void {
    $s = kbScene();
    $a = customerPageArticle($s);
    $internal = customerPageArticle($s, '[FIXTURE] Inside', 'internal');
    $disk = app(Illuminate\Contracts\Filesystem\Factory::class)->disk((string) config('media.disk'));
    $file = '0192a3b4-0000-7000-8000-00000000abcd.png';
    foreach ([$a, $internal] as $article) {
        $disk->put('t/'.$s['tenant_id'].'/kb/'.$article['article_id'].'/'.$file, 'x');
    }

    expect((string) customerOpens('/kb/media/'.$a['article_id'].'/'.$file)->assertRedirect()->headers->get('Location'))->toContain($file);
    customerOpens('/kb/media/'.$internal['article_id'].'/'.$file)->assertNotFound();
    customerOpens('/kb/media/'.$a['article_id'].'/..%2f..%2fsecret.png')->assertNotFound();
});

it('a robot that opens many links is stopped, and hears it in the same plain page', function (): void {
    $robot = '2001:db8::1:'.bin2hex(random_bytes(2));
    $this->withServerVariables(['REMOTE_ADDR' => $robot]);
    customerOpens('/s/none')->assertNotFound()->assertHeader('X-RateLimit-Limit', '120');
    app(Illuminate\Cache\RateLimiter::class)->increment(md5('customer-page'.'customer-page:'.$robot), 60, 119);
    customerOpens('/s/none')->assertStatus(429)->assertSee(__('kb.page.busy'))->assertHeader('Retry-After');
});

it('the signature is ours alone, and a replaced key is honoured only while it is listed', function (): void {
    $id = '018f6b2e-0000-7000-8000-00000000babe';
    $reference = (string) ShortLink::write(new LinkTarget('kb_article', $id, 'am'));
    expect(strlen($reference))->toBeLessThanOrEqual(38)->and(ShortLink::read($reference)?->id)->toBe($id)->and(ShortLink::read($reference)?->language)->toBe('am');

    $before = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    expect(ShortLink::read($reference))->toBeNull();
    config(['app.previous_keys' => [$before]]);
    expect(ShortLink::read($reference)?->id)->toBe($id);
});
