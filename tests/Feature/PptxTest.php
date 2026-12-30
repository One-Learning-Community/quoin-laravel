<?php

declare(strict_types=1);

namespace Quoin\Laravel\Tests\Feature;

use Orchestra\Testbench\Attributes\DefineEnvironment;
use Quoin\{Document, OverflowMode, Page, Text};
use Quoin\Exception\MissingExporter;
use Quoin\Laravel\Facades\Quoin;
use Quoin\Laravel\QuoinManager;
use Quoin\Laravel\Preview\PreviewRegistry;
use Quoin\Laravel\Rendering\NodeRegistry;
use Quoin\Laravel\Tests\TestCase;
use Quoin\Pptx\PptxOptions;

final class PptxTest extends TestCase
{
    private const string MIME = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

    public function testDownloadsAPowerPointFile(): void
    {
        $response = Quoin::view('pdf.hello', ['name' => 'World'])->pptx()->download();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::MIME, $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=document.pptx', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', (string) $response->getContent());
    }

    public function testMissingPackageSaysHowToInstallIt(): void
    {
        $this->expectException(MissingExporter::class);
        $this->expectExceptionMessage('PPTX export needs quoin/pptx: run "composer require quoin/pptx".');
        self::withoutThePackage()->make(Document::make(Page::a4()->body(Text::make('x'))))->pptx()->toString();
    }

    public function testRsvgConvertConfigReachesTheOptions(): void
    {
        foreach (['/usr/local/bin/rsvg-convert' => '/usr/local/bin/rsvg-convert', '' => null] as $set => $expected) {
            config(['quoin.pptx.rsvg_convert' => $set]);
            app()->forgetInstance(QuoinManager::class);
            $options = app(QuoinManager::class)->pptxOptions();
            $this->assertInstanceOf(PptxOptions::class, $options);
            $this->assertSame($expected, $options->rsvgConvert());
        }
    }

    public function testOverflowConfigReachesTheOptions(): void
    {
        foreach (['clip' => OverflowMode::Clip, 'throw' => OverflowMode::Throw] as $set => $expected) {
            config(['quoin.overflow' => $set]);
            app()->forgetInstance(QuoinManager::class);
            $options = app(QuoinManager::class)->pptxOptions();
            $this->assertInstanceOf(PptxOptions::class, $options);
            $this->assertSame($expected, $options->overflow());
        }
    }

    public function testBadRsvgConvertConfig(): void
    {
        config(['quoin.pptx.rsvg_convert' => true]);
        app()->forgetInstance(QuoinManager::class);
        $this->expectExceptionMessage('Invalid quoin.pptx.rsvg_convert: true; expected null or the path to rsvg-convert');
        app(QuoinManager::class)->pptxOptions();
    }

    public function testNotesAndSlideLayoutReachThePage(): void
    {
        $page = $this->page('<x-doc::page slide-layout="Title Slide">Body<x-slot:notes><x-doc::text>Say hello</x-doc::text></x-slot:notes></x-doc::page>');

        $this->assertSame('Title Slide', $page->slideLayoutName());
        $this->assertCount(1, $page->notesNodes());
        $this->assertCount(1, $page->bodyNodes());
    }

    public function testAnEmptySlideLayoutIsRefused(): void
    {
        $this->expectExceptionMessage('expected the name of a layout in the template');
        $this->page('<x-doc::page slide-layout="">Body</x-doc::page>');
    }

    public function testTheTemplateComesFromTheCallOrTheConfig(): void
    {
        config(['quoin.pptx.template' => '/templates/school.potx']);
        app()->forgetInstance(QuoinManager::class);
        $manager = app(QuoinManager::class);
        $template = static function (?string $path) use ($manager): ?string {
            $options = $manager->pptxOptions($path);

            return $options instanceof PptxOptions ? $options->template() : 'no PptxOptions';
        };

        $this->assertSame('/templates/school.potx', $template(null));
        $this->assertSame('/templates/other.potx', $template('/templates/other.potx'));
        $this->assertSame('/templates/school.potx', $template(null));

        $this->expectExceptionMessage('/templates/other.potx');
        $manager->make(Document::make(Page::a4()->body('x')))->pptx('/templates/other.potx')->toString();
    }

    /** @param \Illuminate\Foundation\Application $app */
    protected function previewLocal($app): void
    {
        $app['config']->set('quoin.preview.enabled', true);
        $app['env'] = 'local';
    }

    #[DefineEnvironment('previewLocal')]
    public function testPreviewsAsPptx(): void
    {
        Quoin::preview('pdf.hello', ['name' => 'World']);

        $this->get('/_quoin/pdf.hello?format=pptx')->assertOk()->assertHeader('Content-Type', self::MIME);
    }

    #[DefineEnvironment('previewLocal')]
    public function testPreviewWithoutThePackageIsNotFound(): void
    {
        app()->instance(QuoinManager::class, self::withoutThePackage());
        Quoin::preview('pdf.hello', ['name' => 'World']);

        $this->get('/_quoin/pdf.hello?format=pptx')->assertNotFound()->assertSee('composer require quoin/pptx');
    }

    private function page(string $blade): Page
    {
        $page = $this->nodeFrom($blade);
        self::assertInstanceOf(Page::class, $page);

        return $page;
    }

    private static function withoutThePackage(): QuoinManager
    {
        return new QuoinManager(app(NodeRegistry::class), app(PreviewRegistry::class), pptxExporterClass: 'Missing\\Exporter');
    }

    public function testAPageTakesFitContent(): void
    {
        $this->assertSame(0.7, $this->page('<x-doc::page fit-content>Body</x-doc::page>')->contentFit()?->min);
        $page = $this->page('<x-doc::page fit-content="0.5" min-text="9pt">Body</x-doc::page>');
        $this->assertSame([0.5, 9.0], [$page->contentFit()?->min, $page->contentFit()?->minText?->points]);
        $this->assertNull($this->page('<x-doc::page :fit-content="false">Body</x-doc::page>')->contentFit()?->min);
        $this->assertNull($this->page('<x-doc::page>Body</x-doc::page>')->contentFit()?->min);
    }

    public function testTextAndBoxTagsTakeFitContent(): void
    {
        $fits = function (string $tag): ?\Quoin\Support\Fit {
            $node = $this->page("<x-doc::page>$tag</x-doc::page>")->bodyNodes()[0];

            return $node instanceof \Quoin\Text || $node instanceof \Quoin\View ? $node->contentFit() : null;
        };
        foreach (['text', 'p', 'h1', 'h2', 'h3', 'h4'] as $tag) {
            $fit = $fits("<x-doc::$tag fit-content=\"0.5\" lines=\"2\" min-text=\"9pt\">a</x-doc::$tag>");
            $this->assertSame([0.5, 2, 9.0], [$fit?->min, $fit?->lines, $fit?->minText?->points], $tag);
        }
        foreach (['column', 'row', 'view'] as $tag) {
            $this->assertSame(0.7, $fits("<x-doc::$tag height=\"2in\" fit-content>a</x-doc::$tag>")?->min, $tag);
            $this->assertNull($fits("<x-doc::$tag>a</x-doc::$tag>"));
            $this->assertNull($fits("<x-doc::$tag :fit-content=\"false\" min-text=\"9pt\">a</x-doc::$tag>"));
        }
        $this->expectExceptionMessageMatches('~lines on <x-doc::p> only works with fit-content~');
        $fits('<x-doc::p lines="2">a</x-doc::p>');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badFits')]
    public function testABadFitContentIsRefused(string $attributes, string $message): void
    {
        $this->expectExceptionMessageMatches($message);
        $this->page("<x-doc::page $attributes>Body</x-doc::page>");
    }

    /** @return iterable<string, array{string, string}> */
    public static function badFits(): iterable
    {
        yield 'too small' => ['fit-content="0"', '~"0" for fit-content on <x-doc::page>: expected a number from 0.1 to 1~'];
        yield 'not a number' => ['fit-content="small"', '~fit-content on <x-doc::page>~'];
        yield 'a percentage' => ['fit-content="70%"', '~"70%" for fit-content on <x-doc::page>: expected a number from 0.1 to 1~'];
        yield 'bad size' => ['fit-content min-text="big"', '~min-text on <x-doc::page>~'];
        yield 'alone' => ['min-text="9pt"', '~min-text on <x-doc::page> only works with fit-content~'];
    }
}
