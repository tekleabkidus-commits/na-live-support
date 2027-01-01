<?php

declare(strict_types=1);

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use Illuminate\Support\Facades\Cache;

/*
| ADR 0088: a picture and a sound over the wire, through the egress proxy, to mock-ai — which answers only to the
| documented shape. (The jobs around it: NormalizeTest. No real provider is ever called from here.)
*/

beforeEach(function (): void {
    bindTenant(createTenant());
    Cache::flush();
    config([
        'ai.providers.media' => ['driver' => 'openai-compatible', 'base_url' => rtrim((string) env('MOCK_AI_URL', 'http://mock-ai:8083'), '/').'/v1', 'key' => 'fixture', 'proxy' => config('media.egress_proxy')],
        'ai.default_routing.image' => [['provider' => 'media', 'model' => 'mock-sees']],
        'ai.default_routing.audio' => [['provider' => 'media', 'model' => 'mock-hears']],
    ]);
});

it('sends a picture inside the chat request', function (): void {
    ob_start();
    imagejpeg(imagecreatetruecolor(40, 30));
    $result = app(AiOrchestrator::class)->executeImage('ocr_receipt', 'Read.', (string) ob_get_clean(), '[FIXTURE]');
    expect($result['response'])->content->toContain('MOCK-88412')->tokensIn->toBe(900)->tokensOut->toBe(60);
});

it('sends a sound as a form with a file, and counts its seconds when no tokens are named', function (): void {
    $result = app(AiOrchestrator::class)->executeAudio('transcribe_voice', 'OggS fixture', 'voice.ogg', 12, '[FIXTURE]');
    expect($result['response'])->content->toBe('[FIXTURE] where is my deposit')->tokensIn->toBe(120);
});
