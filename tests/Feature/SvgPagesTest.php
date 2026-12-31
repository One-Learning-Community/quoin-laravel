<?php

declare(strict_types=1);

namespace Quoin\Laravel\Tests\Feature;

use Illuminate\Http\Request;
use Quoin\{Document, OverflowMode, Page, PageBreak, PdfPage, Text};
use Quoin\Exception\UnsupportedFeature;
use Quoin\Laravel\Facades\Quoin;
use Quoin\Laravel\{PendingOutput, QuoinManager};
use Quoin\Laravel\Tests\TestCase;

final class SvgPagesTest extends TestCase
{
    private static function twoPages(): Document
    {
        return Document::make(Page::a5()->body(Text::make('One'), PageBreak::make(), Text::make('Two')));
    }

    public function testAPageIsAResponse(): void
    {
        $response = Quoin::make(self::twoPages())->svg()->page(2)->toResponse(Request::create('/'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename=page-2.svg', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('<svg', (string) $response->getContent());
    }

    public function testPagesCountAndIterate(): void
    {
        $svg = Quoin::make(self::twoPages())->svg();
        $pages = array_map(static fn (PendingOutput $p): string => $p->toString(), iterator_to_array($svg));

        $this->assertCount(2, $svg);
        $this->assertSame([$svg->page(1)->toString(), $svg->page(2)->toString()], $pages);
        $this->assertNotSame($pages[0], $pages[1]);
    }

    public function testPagesRenderOnce(): void
    {
        $doc = Quoin::make(self::twoPages());
        $output = $doc->svg()->page(1)->output();

        $this->assertSame($output, $doc->svg()->page(1)->output());
        $this->assertSame($output, iterator_to_array($doc->svg())[0]->output());
    }

    public function testConfigReachesTheOptions(): void
    {
        config(['quoin.strict' => true, 'quoin.overflow' => 'clip']);
        app()->forgetInstance(QuoinManager::class);
        $this->assertSame(OverflowMode::Clip, app(QuoinManager::class)->svgOptions()->overflow());

        $this->expectException(UnsupportedFeature::class);
        app(QuoinManager::class)->make(Document::make(Page::a5()->body(PdfPage::bytes(self::twoPages()->toPdf()->bytes()))))->svg()->count();
    }
}
