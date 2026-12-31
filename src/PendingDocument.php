<?php

declare(strict_types=1);

namespace Quoin\Laravel;

use Illuminate\Support\Traits\Macroable;
use Quoin\Document;
use Quoin\Exception\InvalidArgument;
use Quoin\Export\Encryption;
use Quoin\Export\PdfA;

/** A resolved document waiting to be exported; each format method returns a {@see PendingOutput}, or a group of them for `html()` and `svg()`. */
final class PendingDocument
{
    use Macroable;

    private ?PendingOutput $pdf = null;
    private ?PendingHtml $html = null;
    private ?PendingOutput $docx = null;
    private ?PendingOutput $pptx = null;
    private ?PendingSvg $svg = null;

    /** @internal Built by the manager's `view()` and `make()`. */
    public function __construct(
        private readonly Document $document,
        private readonly QuoinManager $manager,
        private readonly ?Encryption $encryption = null,
        private readonly ?bool $tagged = null,
        /** false = not set (use `quoin.pdfa`), null = explicitly not PDF/A */
        private readonly PdfA|false|null $pdfA = false,
    ) {
    }

    /**
     * A copy whose PDF opens only with $password (printing and copying allowed, editing not),
     * or with the permissions of an {@see Encryption} you build yourself. HTML is never encrypted.
     */
    public function encrypt(#[\SensitiveParameter] string|Encryption $password): self
    {
        return new self($this->document, $this->manager, is_string($password) ? Encryption::password($password) : $password, $this->tagged, $this->pdfA);
    }

    /**
     * A copy whose document has these theme values merged on top of the view's own (the keys the `quoin.theme` config takes).
     * It runs after the view rendered: it can change values and restyle existing style names, but a new style
     * name a view uses must come from config or the view's `:theme`.
     *
     * @param array<mixed> $values
     */
    public function theme(array $values): self
    {
        $override = ThemeConfig::override($values, 'in ->theme()', $this->manager->fontFamilies());

        return new self($this->document->theme($override), $this->manager, $this->encryption, $this->tagged, $this->pdfA);
    }

    /**
     * A copy whose PDF is tagged (accessible, PDF/UA-1) or not, whatever `quoin.tagged` says.
     * A tagged PDF needs a document title and language.
     */
    public function tagged(bool $on = true): self
    {
        return new self($this->document, $this->manager, $this->encryption, $on, $this->pdfA);
    }

    /**
     * A copy whose PDF is an archival PDF/A at this level (a {@see PdfA} or its string, such as '2u'),
     * or a regular PDF for null, whatever `quoin.pdfa` says.
     */
    public function pdfA(PdfA|string|null $level): self
    {
        if (is_string($level)) {
            $level = PdfA::tryFrom($level) ?? throw new InvalidArgument('Invalid PDF/A level ' . var_export($level, true) . '; expected ' . implode(', ', array_map(static fn (PdfA $l): string => $l->value, PdfA::cases())));
        }

        return new self($this->document, $this->manager, $this->encryption, $this->tagged, $level);
    }

    public function document(): Document
    {
        return $this->document;
    }

    public function pdf(): PendingOutput
    {
        return $this->pdf ??= new PendingOutput(
            function (): \Quoin\Export\Output {
                $options = $this->manager->pdfOptions();

                // PDF/A first: ->pdfA(null) must clear the config's level before encryption is applied.
                if ($this->pdfA !== false) {
                    $options = $options->withPdfA($this->pdfA);
                }
                $options = $options->withEncryption($this->encryption);
                if ($this->tagged !== null) {
                    $options = $options->withTagged($this->tagged);
                }

                return $this->document->toPdf($options);
            },
            'document',
            'pdf',
            'application/pdf',
        );
    }

    /** Word export; needs quoin/docx, and throws MissingExporter on output without it. */
    public function docx(): PendingOutput
    {
        return $this->docx ??= new PendingOutput(
            fn (): \Quoin\Export\Output => $this->document->export($this->manager->docxExporter(), $this->manager->docxOptions()),
            'document',
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );
    }

    /**
     * PowerPoint export, a slide per page; needs quoin/pptx, and throws MissingExporter on output without it.
     *
     * @param ?string $template the path of a .pptx, .potx or .thmx file to use in place of `quoin.pptx.template`
     */
    public function pptx(?string $template = null): PendingOutput
    {
        if ($template !== null) {
            return $this->pptxOutput($template);
        }

        return $this->pptx ??= $this->pptxOutput(null);
    }

    private function pptxOutput(?string $template): PendingOutput
    {
        return new PendingOutput(
            fn (): \Quoin\Export\Output => $this->document->export($this->manager->pptxExporter(), $this->manager->pptxOptions($template)),
            'document',
            'pptx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        );
    }

    public function html(): PendingHtml
    {
        return $this->html ??= new PendingHtml(
            fn (): \Quoin\Export\Output => $this->document->toHtml($this->manager->htmlOptions()),
            fn (): \Quoin\Export\Output => $this->document->toHtml($this->manager->htmlOptions()->withFullPage(true)),
        );
    }

    /** The pages as SVG images that look like the PDF, one per page, for previews in a browser. */
    public function svg(): PendingSvg
    {
        return $this->svg ??= new PendingSvg(fn (): \Quoin\Export\SvgPages => $this->document->toSvg($this->manager->svgOptions()));
    }
}
