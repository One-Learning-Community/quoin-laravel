<?php

declare(strict_types=1);

namespace Quoin\Laravel;

use Illuminate\Support\Traits\Macroable;
use Quoin\Code\{CodeHighlighting, CodeTheme, PhikiHighlighter};
use Quoin\Document;
use Quoin\Exception\{InvalidArgument, InvalidStructure, InvalidValue, MissingExporter, UnknownAttribute};
use Quoin\Laravel\Preview\PreviewRegistry;
use Quoin\Laravel\Rendering\NodeRegistry;
use Quoin\OverflowMode;
use Quoin\Export\{Exporter, ExportOptions, FidelityLevel, FidelityReport, FontMode, HtmlOptions, PdfA, PdfOptions, SvgOptions};
use Quoin\Html\FontSource;
use Quoin\Markup\{BlankParagraphs, MarkupOptions, StyleMode};
use Quoin\Style\{Style, Theme};
use Quoin\Text\{FontFace, FontSet};

final class QuoinManager
{
    use Macroable;

    private ?ExportOptions $export = null;
    private ?PdfOptions $pdf = null;
    private ?ExportOptions $docx = null;
    private ?ExportOptions $pptx = null;
    private ?HtmlOptions $html = null;
    private ?MarkupOptions $markup = null;
    private ?CodeHighlighting $code = null;

    /** @var array<string, \Closure> markup image resolvers by class name without a leading backslash, one instance per class */
    private array $imageResolvers = [];

    /**
     * @param string|null $docxExporterClass test seam: the Word exporter's class name, default quoin/docx's
     * @param bool|null $phikiAvailable test seam: whether phiki/phiki counts as installed, default asks the class
     * @param string|null $pptxExporterClass test seam: the PowerPoint exporter's class name, default quoin/pptx's
     *
     * @internal The container builds the manager; the arguments after the registries are for tests.
     */
    public function __construct(
        private readonly NodeRegistry $registry,
        private readonly PreviewRegistry $previews,
        private readonly ?string $docxExporterClass = null,
        private readonly ?bool $phikiAvailable = null,
        private readonly ?string $pptxExporterClass = null,
    ) {
    }

    /** @param \Closure|array<string, mixed> $data */
    public function preview(string $view, \Closure|array $data = []): void
    {
        $this->previews->register($view, $data);
    }

    /** @param array<string, mixed> $data */
    public function view(string $view, array $data = []): PendingDocument
    {
        $document = $this->registry->scope(function () use ($view, $data): object {
            $html = view($view, $data)->render();
            $segments = array_values(array_filter(
                $this->registry->segments($html),
                static fn (object|string $s): bool => !is_string($s) || trim($s) !== '',
            ));

            if (count($segments) !== 1 || !$segments[0] instanceof Document) {
                throw new InvalidStructure('A view must have exactly one ' . Tag::of('document') . ' root; found ' . $this->describe($segments) . " in view [$view]");
            }
            if ($this->registry->remaining() > 0) {
                if (preg_match('/\[\[pc:[0-9a-f]{16}:\d+\]\]/i', $html) === 1) {
                    throw new InvalidStructure('A slot containing ' . Tag::any() . " tags was modified as a string (e.g. strtoupper(\$slot)) in view [$view]");
                }
                throw new InvalidStructure('Some ' . Tag::any() . " elements were rendered outside the document in view [$view]");
            }

            return $segments[0];
        }, $view);
        assert($document instanceof Document);

        return $this->make($document);
    }

    public function make(Document $doc): PendingDocument
    {
        return new PendingDocument($doc, $this);
    }

    /**
     * Options shared by every format: theme, fonts, warning sink and strict mode.
     *
     * @internal
     */
    public function exportOptions(): ExportOptions
    {
        return $this->export ??= $this->buildExportOptions();
    }

    /**
     * @return list<string> the bundled and registered font family names
     *
     * @internal
     */
    public function fontFamilies(): array
    {
        return array_map(static fn (FontFace $face): string => $face->family, $this->exportOptions()->fonts()->effectiveFaces());
    }

    /**
     * Options for Word export: the export options, as quoin/docx's DocxOptions with `quoin.docx` applied when
     * that package is installed. The class is named as a string, like the exporter.
     *
     * @internal
     */
    public function docxOptions(): ExportOptions
    {
        if ($this->docx !== null) {
            return $this->docx;
        }
        $pageNumbers = config('quoin.docx.toc_page_numbers', true);
        if (!is_bool($pageNumbers)) {
            throw new InvalidArgument('Invalid quoin.docx.toc_page_numbers: ' . self::shown($pageNumbers) . '; expected true or false');
        }
        $rsvg = self::rsvgConvert('quoin.docx.rsvg_convert');
        $base = $this->exportOptions();
        $class = 'Quoin\\Docx\\DocxOptions';
        if (!class_exists($class)) {
            return $this->docx = $base;
        }

        return $this->docx = new $class(theme: $base->theme(), fonts: $base->fonts(), onWarning: $base->onWarning(), strict: $base->strict(), tocPageNumbers: $pageNumbers, rsvgConvert: $rsvg);
    }

    /**
     * Options for PowerPoint export: the export options, as quoin/pptx's PptxOptions with `quoin.pptx` applied when
     * that package is installed. The class is named as a string, like the exporter.
     *
     * @internal
     */
    public function pptxOptions(?string $template = null): ExportOptions
    {
        if ($this->pptx !== null && $template === null) {
            return $this->pptx;
        }
        $rsvg = self::rsvgConvert('quoin.pptx.rsvg_convert');
        $default = config('quoin.pptx.template');
        if ($default !== null && !is_string($default)) {
            throw new InvalidArgument('Invalid quoin.pptx.template: ' . self::shown($default) . '; expected null or the path of a PowerPoint template');
        }
        $path = $template ?? ($default === '' ? null : $default);
        $base = $this->exportOptions();
        $class = 'Quoin\\Pptx\\PptxOptions';
        if (!class_exists($class)) {
            return $this->pptx = $base;
        }
        $options = new $class(theme: $base->theme(), fonts: $base->fonts(), onWarning: $base->onWarning(), strict: $base->strict(), rsvgConvert: $rsvg, template: $path, overflow: self::overflow());

        return $template === null ? $this->pptx = $options : $options;
    }

    private static function rsvgConvert(string $key): ?string
    {
        // An empty QUOIN_RSVG_CONVERT= in .env reads as '': off, like null.
        $rsvg = config($key);
        $rsvg = $rsvg === '' ? null : $rsvg;
        if ($rsvg !== null && !is_string($rsvg)) {
            throw new InvalidArgument("Invalid $key: " . self::shown($rsvg) . '; expected null or the path to rsvg-convert');
        }

        return $rsvg;
    }

    /** @internal */
    public function pdfOptions(): PdfOptions
    {
        return $this->pdf ??= $this->buildPdfOptions();
    }

    /** @internal */
    public function svgOptions(): SvgOptions
    {
        $base = $this->exportOptions();

        return new SvgOptions(theme: $base->theme(), fonts: $base->fonts(), onWarning: $base->onWarning(), strict: $base->strict(), overflow: self::overflow(), cacheDir: self::cacheDir());
    }

    /** @internal */
    public function htmlOptions(): HtmlOptions
    {
        return $this->html ??= $this->buildHtmlOptions();
    }

    /**
     * The Word exporter from quoin/docx, which is optional: the class is named as a string, never imported.
     *
     * @throws MissingExporter when quoin/docx is not installed
     *
     * @internal
     */
    public function docxExporter(): Exporter
    {
        $class = $this->docxExporterClass ?? 'Quoin\\Docx\\DocxExporter';
        if (!class_exists($class) || !is_subclass_of($class, Exporter::class)) {
            throw MissingExporter::for('docx', 'quoin/docx');
        }

        return new $class();
    }

    /**
     * The PowerPoint exporter from quoin/pptx, which is optional: the class is named as a string, never imported.
     *
     * @throws MissingExporter when quoin/pptx is not installed
     *
     * @internal
     */
    public function pptxExporter(): Exporter
    {
        $class = $this->pptxExporterClass ?? 'Quoin\\Pptx\\PptxExporter';
        if (!class_exists($class) || !is_subclass_of($class, Exporter::class)) {
            throw MissingExporter::for('pptx', 'quoin/pptx');
        }

        return new $class();
    }

    /**
     * Options for `<x-doc::markup>`, built from `quoin.markup` on first use.
     *
     * @internal
     */
    public function markupOptions(): MarkupOptions
    {
        return $this->markup ??= $this->buildMarkupOptions();
    }

    /**
     * Code block highlighting, built from `quoin.code` on first use.
     *
     * @internal
     */
    public function codeHighlighting(): CodeHighlighting
    {
        return $this->code ??= $this->buildCodeHighlighting();
    }

    /**
     * The resolver for a markup tag's `images` attribute: the class is built through the container once per manager and
     * shared by every markup tag naming it, and by `quoin.markup.images` when that names the same class.
     *
     * @return \Closure(string): ?string
     *
     * @internal
     */
    public function markupImageResolver(mixed $class): \Closure
    {
        if (!is_string($class) || !is_subclass_of($class, Markup\ImageResolver::class)) {
            throw self::invalidMarkupImages($class);
        }

        return $this->sharedImageResolver($class, 'markup.images', Tag::of('markup') . ' images');
    }

    /** The error for a bad `images` attribute on a markup tag. */
    private static function invalidMarkupImages(mixed $value): InvalidArgument
    {
        return new InvalidArgument('Invalid ' . Tag::of('markup') . ' images: ' . (is_scalar($value) ? var_export($value, true) : get_debug_type($value)) . '; expected an invokable class name implementing ' . Markup\ImageResolver::class . " or 'none'");
    }

    /** @return \Closure(string): ?string */
    private function sharedImageResolver(string $class, string $key, ?string $what = null): \Closure
    {
        $class = ltrim($class, '\\');
        if (!isset($this->imageResolvers[$class])) {
            /** @var Markup\ImageResolver $instance */
            $instance = self::build($key, $class, $what);
            $this->imageResolvers[$class] = $instance(...);
        }

        return $this->imageResolvers[$class];
    }

    private function buildMarkupOptions(): MarkupOptions
    {
        $styles = config('quoin.markup.styles', 'theme');
        $blank = config('quoin.markup.blank_paragraphs', 'drop');
        $mode = is_string($styles) ? StyleMode::tryFrom($styles) : null;
        if ($mode === null) {
            throw new InvalidArgument('Invalid quoin.markup.styles: ' . (is_scalar($styles) ? var_export($styles, true) : get_debug_type($styles)) . "; expected 'theme' or 'original'");
        }
        $paragraphs = is_string($blank) ? BlankParagraphs::tryFrom($blank) : null;
        if ($paragraphs === null) {
            throw new InvalidArgument('Invalid quoin.markup.blank_paragraphs: ' . (is_scalar($blank) ? var_export($blank, true) : get_debug_type($blank)) . "; expected 'drop' or 'keep'");
        }

        $images = self::configuredClass('markup.images', Markup\ImageResolver::class);

        $toc = config('quoin.markup.toc', true);
        if (!is_bool($toc)) {
            throw new InvalidArgument('Invalid quoin.markup.toc: ' . self::shown($toc) . '; expected true or false');
        }

        return new MarkupOptions(styles: $mode, images: $images === null ? null : $this->sharedImageResolver($images, 'markup.images'), blankParagraphs: $paragraphs, code: $this->markupCode(), toc: $toc);
    }

    /**
     * What markup gets for code: the configured highlighting, or false when `quoin.markup.highlight` is off.
     *
     * @internal
     */
    public function markupCode(): CodeHighlighting|false
    {
        $highlight = config('quoin.markup.highlight', true);
        if (!is_bool($highlight)) {
            throw new InvalidArgument('Invalid quoin.markup.highlight: ' . self::shown($highlight) . '; expected true or false');
        }

        return $highlight ? $this->codeHighlighting() : false;
    }

    private function buildCodeHighlighting(): CodeHighlighting
    {
        $theme = config('quoin.code.theme');
        if ($theme !== null && (!is_string($theme) || $theme === '')) {
            throw new InvalidArgument('Invalid quoin.code.theme: ' . self::shown($theme) . '; expected a theme name or null');
        }
        $variant = config('quoin.code.variant');
        if ($variant !== null && !in_array($variant, ['strip', 'caption'], true)) {
            throw new InvalidArgument('Invalid quoin.code.variant: ' . self::shown($variant) . "; expected 'strip', 'caption' or null");
        }
        $maps = [];
        foreach (['grammars', 'themes', 'aliases'] as $key) {
            $map = config("quoin.code.$key", []);
            if (!is_array($map) || ($map !== [] && array_is_list($map))) {
                throw new InvalidArgument("Invalid quoin.code.$key: " . self::shown($map) . '; expected a map of name => ' . ($key === 'aliases' ? 'language' : 'file path'));
            }
            foreach ($map as $name => $value) {
                if (!is_string($value) || $value === '') {
                    throw new InvalidArgument("Invalid quoin.code.$key.$name: " . self::shown($value) . '; expected a ' . ($key === 'aliases' ? 'language name' : 'file path'));
                }
            }
            $maps[$key] = $map;
        }
        $injections = config('quoin.code.injections', []);
        if (!is_array($injections) || !array_is_list($injections)) {
            throw new InvalidArgument('Invalid quoin.code.injections: ' . self::shown($injections) . "; expected a list of ['path' => …, 'into' => [scope, …]]");
        }
        foreach ($injections as $i => $entry) {
            $into = is_array($entry) ? ($entry['into'] ?? null) : null;
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_array($into) || !array_is_list($into) || $into === [] || array_filter($into, 'is_string') !== $into) {
                throw new InvalidArgument("Invalid quoin.code.injections.$i: " . self::shown($entry) . "; expected ['path' => file path, 'into' => [scope, …]]");
            }
        }

        $custom = $maps['grammars'] !== [] || $maps['themes'] !== [] || $maps['aliases'] !== [] || $injections !== [];
        $highlighter = null;
        if ($custom && $this->phikiInstalled()) {
            // Registration order matters: grammars before the injections that name them.
            $highlighter = new PhikiHighlighter();
            foreach ($maps['grammars'] as $name => $path) {
                $highlighter = self::registering("grammars.$name", static fn () => $highlighter->grammar((string) $name, $path));
            }
            foreach ($maps['themes'] as $name => $path) {
                $highlighter = self::registering("themes.$name", static fn () => $highlighter->theme((string) $name, $path));
            }
            foreach ($maps['aliases'] as $alias => $language) {
                $highlighter = self::registering("aliases.$alias", static fn () => $highlighter->alias((string) $alias, $language));
            }
            foreach ($injections as $i => $entry) {
                $highlighter = self::registering("injections.$i", static fn () => $highlighter->injection($entry['path'], $entry['into']));
            }
        }

        $theme ??= CodeTheme::DEFAULT;

        return $this->phikiInstalled() ? new CodeHighlighting($highlighter, $theme, $variant) : CodeHighlighting::none($theme, $variant);
    }

    /** Whether phiki/phiki is installed; without it custom code config is validated but not registered. */
    private function phikiInstalled(): bool
    {
        return $this->phikiAvailable ?? PhikiHighlighter::available();
    }

    /** @param \Closure(): PhikiHighlighter $register */
    private static function registering(string $key, \Closure $register): PhikiHighlighter
    {
        try {
            return $register();
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgument("Invalid quoin.code.$key: " . $e->getMessage(), 0, $e);
        }
    }

    private static function shown(mixed $v): string
    {
        return is_scalar($v) ? var_export($v, true) : get_debug_type($v);
    }

    private function buildExportOptions(): ExportOptions
    {
        $fonts = (new FontSet(array_map(
            static fn (array $face): FontFace => new FontFace($face['family'], $face['path'], $face['weight'], $face['style']),
            FontConfig::faces(),
        )))->withFallbacks(...FontConfig::fallbacks());
        $mathFont = FontConfig::mathFont();
        if ($mathFont !== null) {
            $fonts = $fonts->withMathFont($mathFont);
        }
        $families = array_map(static fn (FontFace $face): string => $face->family, $fonts->effectiveFaces());
        foreach (FontConfig::wordNames($families) as $family => $wordName) {
            $fonts = $fonts->withWordName($family, $wordName);
        }

        $cfg = (array) config('quoin.theme', []);
        $theme = Theme::default()->withOverride(ThemeConfig::override(
            $cfg,
            ThemeConfig::CONFIG,
            $families,
        ));
        /** @var array<string, array<string, mixed>> $styles */
        $styles = (array) config('quoin.styles', []);
        foreach ($styles as $name => $attrs) {
            try {
                $theme = $theme->withStyle((string) $name, Style::fromAttributes($attrs));
            } catch (InvalidValue|UnknownAttribute $e) {
                throw $e->within("in config quoin.styles.$name");
            }
        }

        return new ExportOptions(
            fonts: $fonts,
            theme: $theme,
            onWarning: static function (string $msg, ?FidelityReport $report = null): void {
                if ($report?->level === FidelityLevel::Approximated) {
                    logger()->debug('[quoin] ' . $msg);
                } else {
                    logger()->warning('[quoin] ' . $msg);
                }
            },
            strict: self::strict(),
        );
    }

    /** What `quoin.overflow` says, for the formats laid out in pages. */
    private static function overflow(): OverflowMode
    {
        $overflow = config('quoin.overflow');
        $key = is_string($overflow) ? strtolower($overflow) : $overflow;
        if ($key !== null && $key !== 'throw' && $key !== 'clip') {
            throw new InvalidArgument('Invalid quoin.overflow: ' . (is_scalar($overflow) ? var_export($overflow, true) : get_debug_type($overflow)) . '; expected throw, clip or null');
        }

        return match ($key) {
            'throw' => OverflowMode::Throw,
            'clip' => OverflowMode::Clip,
            default => app()->environment('local', 'testing') ? OverflowMode::Throw : OverflowMode::Clip,
        };
    }

    private function buildPdfOptions(): PdfOptions
    {
        $bookmarks = config('quoin.bookmarks', true);
        if (!is_bool($bookmarks)) {
            throw new InvalidArgument('Invalid quoin.bookmarks: ' . (is_scalar($bookmarks) ? var_export($bookmarks, true) : get_debug_type($bookmarks)) . '; expected true or false');
        }

        $tagged = config('quoin.tagged', false);
        if (!is_bool($tagged)) {
            throw new InvalidArgument('Invalid quoin.tagged: ' . (is_scalar($tagged) ? var_export($tagged, true) : get_debug_type($tagged)) . '; expected true or false');
        }

        $pdfA = config('quoin.pdfa');
        if ($pdfA !== null) {
            $level = is_string($pdfA) ? PdfA::tryFrom($pdfA) : null;
            if ($level === null) {
                throw new InvalidArgument('Invalid quoin.pdfa: ' . (is_scalar($pdfA) ? var_export($pdfA, true) : get_debug_type($pdfA)) . '; expected null, ' . implode(', ', array_slice(array_map(static fn (PdfA $l): string => $l->value, PdfA::cases()), 0, -1)) . ' or ' . PdfA::cases()[count(PdfA::cases()) - 1]->value);
            }
            $pdfA = $level;
        }

        $base = $this->exportOptions();

        return new PdfOptions(
            theme: $base->theme(),
            fonts: $base->fonts(),
            onWarning: $base->onWarning(),
            strict: $base->strict(),
            overflow: self::overflow(),
            cacheDir: self::cacheDir(),
            bookmarks: $bookmarks,
            tagged: $tagged,
            pdfA: $pdfA,
        );
    }

    private function buildHtmlOptions(): HtmlOptions
    {
        $fonts = config('quoin.html.fonts', 'none');
        $mode = match (is_string($fonts) ? strtolower($fonts) : null) {
            'none' => FontMode::None,
            'embed' => FontMode::Embed,
            'link' => FontMode::Link,
            'sources' => FontMode::Sources,
            default => throw new InvalidArgument('Invalid quoin.html.fonts: ' . (is_scalar($fonts) ? var_export($fonts, true) : get_debug_type($fonts)) . '; expected none, embed, link or sources'),
        };

        $imageUrl = self::resolver('html.image_url', Html\ImageUrlResolver::class);
        $fontUrl = self::fontUrlResolver();
        if ($mode === FontMode::Link && $fontUrl === null) {
            throw new InvalidArgument('quoin.html.fonts is link, which needs quoin.html.font_url');
        }

        $sources = $mode === FontMode::Sources ? self::fontSources() : [];

        $base = $this->exportOptions();

        return new HtmlOptions(
            theme: $base->theme(),
            fonts: $base->fonts(),
            onWarning: $base->onWarning(),
            strict: $base->strict(),
            fontMode: $mode,
            imageUrl: $imageUrl,
            fontUrl: $fontUrl,
            fontSources: $sources,
            inlineSvgs: (bool) config('quoin.html.inline_svgs', false),
        );
    }

    /**
     * The `html.font_url` resolver, or null when unset. Also used by the LocalFonts binding.
     *
     * @internal
     */
    public static function fontUrlResolver(): ?\Closure
    {
        return self::resolver('html.font_url', Html\FontUrlResolver::class);
    }

    /** @return list<FontSource> */
    private static function fontSources(): array
    {
        $classes = config('quoin.html.font_sources', [\Quoin\Html\GoogleFonts::class]);
        if (!is_array($classes) || !array_is_list($classes)) {
            throw new InvalidArgument('Invalid quoin.html.font_sources: ' . (is_scalar($classes) ? var_export($classes, true) : get_debug_type($classes)) . '; expected a list of class names implementing ' . FontSource::class);
        }
        if ($classes === []) {
            throw new InvalidArgument('quoin.html.fonts is sources, which needs at least one class in quoin.html.font_sources');
        }
        $sources = [];
        foreach ($classes as $i => $class) {
            $key = "html.font_sources.$i";
            if (!is_string($class) || !is_subclass_of($class, FontSource::class)) {
                throw new InvalidArgument("Invalid quoin.$key: " . (is_scalar($class) ? var_export($class, true) : get_debug_type($class)) . '; expected an invokable class name implementing ' . FontSource::class);
            }
            /** @var FontSource $instance */
            $instance = self::build($key, $class);
            $sources[] = $instance;
        }

        return $sources;
    }

    /** Builds a class through the container; a factory's own InvalidArgumentException passes through unchanged. */
    private static function build(string $key, string $class, ?string $what = null): object
    {
        try {
            return app($class);
        } catch (\Illuminate\Contracts\Container\BindingResolutionException $e) {
            $inner = $e->getPrevious();
            if ($inner instanceof \InvalidArgumentException) {
                throw $inner;
            }
            throw new InvalidArgument('Cannot build ' . ($what ?? "quoin.$key") . ' resolver ' . var_export($class, true) . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param string $key config path under `quoin.`, e.g. `html.image_url`
     * @param class-string<Html\ImageUrlResolver|Html\FontUrlResolver|Markup\ImageResolver> $interface
     */
    private static function resolver(string $key, string $interface): ?\Closure
    {
        $class = self::configuredClass($key, $interface);
        if ($class === null) {
            return null;
        }
        /** @var Html\ImageUrlResolver|Html\FontUrlResolver|Markup\ImageResolver $instance */
        $instance = self::build($key, $class);

        return $instance(...);
    }

    /**
     * The class name set at `quoin.$key`, or null when unset.
     *
     * @param class-string $interface the interface the class must implement
     * @return class-string|null
     */
    private static function configuredClass(string $key, string $interface): ?string
    {
        $class = config('quoin.' . $key);
        if ($class === null) {
            return null;
        }
        if (!is_string($class) || !is_subclass_of($class, $interface)) {
            throw new InvalidArgument("Invalid quoin.$key: " . (is_scalar($class) ? var_export($class, true) : get_debug_type($class)) . "; expected an invokable class name implementing $interface or null");
        }

        return $class;
    }

    private static function strict(): bool
    {
        $strict = config('quoin.strict', false);
        if (!is_bool($strict)) {
            throw new InvalidArgument('Invalid quoin.strict: ' . (is_scalar($strict) ? var_export($strict, true) : get_debug_type($strict)) . '; expected true or false');
        }

        return $strict;
    }

    private static function cacheDir(): string|false
    {
        $dir = config('quoin.cache_dir');
        if ($dir === null) {
            // not the temp dir: PHP-FPM and the CLI can each see a different one
            return storage_path('framework/cache/quoin');
        }
        if ($dir === false || (is_string($dir) && $dir !== '')) {
            return $dir;
        }
        throw new InvalidArgument('Invalid quoin.cache_dir: ' . (is_scalar($dir) ? var_export($dir, true) : get_debug_type($dir)) . '; expected a directory path, false or null');
    }

    /** @param list<object|string> $segments */
    private function describe(array $segments): string
    {
        if ($segments === []) {
            return 'nothing';
        }
        if (count($segments) > 1) {
            return count($segments) . ' nodes';
        }
        $only = $segments[0];
        if (is_string($only)) {
            return 'text';
        }
        $short = substr((string) strrchr('\\' . $only::class, '\\'), 1);

        return 'a <' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $short)) . '>';
    }
}
