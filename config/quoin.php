<?php

return [
    // Blade tag prefix: <x-doc::page>, <x-doc::table>... Lowercase letters, digits and dashes.
    // Read at boot; templates written with another prefix fail with Blade's "Unable to locate a class or view".
    'prefix' => 'doc',
    // `paper` is the default page size used by <x-doc::page> when no size is given: a0-a6, b4, b5, letter, legal,
    // tabloid, executive, or a width and height such as '8.5in 11in'
    'paper' => 'a4',
    'margin' => '20mm',
    // `fonts` (here, top level) registers font families for every format; `html.fonts` below only picks how HTML output carries them.
    // Font families: name => [weight => ['normal' => path, 'italic' => path]]. Inter is always available.
    'fonts' => [],
    // Font for equations: path of an OpenType math font with a MATH table (TrueType or CFF/.otf; not a collection, CFF2 or CID-keyed font). null = bundled
    // STIX Two Math. Affects PDF and HTML only; Word equations always use Cambria Math.
    'math_font' => null,
    // Font families tried, in order, for a character the text's own font lacks. Names must be registered in `fonts` or be bundled.
    'fallback_fonts' => [],
    // The name Word uses for a family: family => name. Meant for metric-compatible pairs (Cousine => Courier New, the default for Cousine).
    'font_word_names' => [],
    // Theme overrides, the same keys as ->theme(): font_family, mono_family (what the `monospace` font keyword means; default Cousine),
    // font_size (pt float), color, line_height, code_theme (a code theme name; quoin.code.theme sets the highlighter's default) and
    // styles (name => attribute array). These merge onto the built-in styles; the `styles` key below is applied after
    // them and wins when both define the same name.
    'theme' => [],
    // `styles` (here, top level) are named styles for document tags; `markup.styles` below is a different setting:
    // whether converted HTML keeps its own inline style="".
    // Named styles usable as style="card": name => attribute array (same keys as tag attributes)
    'styles' => [],
    // throw | clip | null (null = throw in local/testing, clip elsewhere); for PDF and PowerPoint
    'overflow' => null,
    // Turn headings (and anything with bookmark="…") into the PDF's bookmarks panel
    'bookmarks' => true,
    // Write accessible (tagged, PDF/UA-1) PDFs. Needs a document title and language; ->tagged() on a document overrides this
    'tagged' => false,
    // Archival PDF/A: null (a regular PDF) or a level: '1b', '2b', '2u' (recommended), '2a', '3b', '3u', '3a'. ->pdfA() on a document overrides this
    'pdfa' => null,
    // Strict export: throw instead of dropping content a format cannot render. Consider true in tests.
    'strict' => false,
    // Base directory for relative <x-doc::image src>
    'image_path' => null, // null = public_path()
    // Parsed-font cache directory: null = storage_path('framework/cache/quoin'), false = disabled, string = path
    'cache_dir' => null,
    'docx' => [
        // Fill in a table of contents' page numbers by laying out the pages, which costs about as much as a PDF export.
        // false skips that: entries show without numbers until the reader updates the field in Word.
        'toc_page_numbers' => true,
        // Absolute path to librsvg's rsvg-convert (e.g. /usr/bin/rsvg-convert) to draw SVG pictures with it rather than Imagick,
        // whose SVG quality depends on how it was built. null = Imagick only.
        'rsvg_convert' => env('QUOIN_RSVG_CONVERT'),
    ],
    'pptx' => [
        // The path of a .pptx, .potx or .thmx file whose masters and theme the slides use; ->pptx($path) sets it for one.
        'template' => null,
        // As docx.rsvg_convert, for the picture beside each SVG in a PowerPoint file.
        'rsvg_convert' => env('QUOIN_RSVG_CONVERT'),
    ],
    'html' => [
        // Not the registry above: how HTML output carries fonts: none (system-ui fallback stack) | embed (base64 @font-face, large)
        // | link (@font-face with URLs from font_url; needs font_url)
        // | sources (each family goes to the first class in font_sources that accepts it; works as is, via Google)
        'fonts' => 'none',
        // Class name implementing Quoin\Laravel\Html\ImageUrlResolver, built by the container.
        // null embeds images as data URIs. Use a class, not a closure: class names survive `php artisan config:cache`.
        'image_url' => null,
        // Class name implementing Quoin\Laravel\Html\FontUrlResolver, built by the container. Needed when fonts is link.
        'font_url' => null,
        // Write SVGs as inline markup so their text uses the page's fonts; false keeps them as img. Use only for trusted SVG.
        'inline_svgs' => false,
        // Used when fonts is sources: an ordered list of classes implementing Quoin\Html\FontSource, built by the container.
        // Each font family goes to the first source that accepts it: list specific sources first, catch-all hosts such as Google last.
        // PRIVACY: with GoogleFonts the visitor's browser fetches the CSS and fonts from the host and sends it their IP address
        // (see core's "Fonts in HTML"). Bunny Fonts (fonts.bunny.net) is a host that states it does not log IP addresses, but the
        // request still reaches a third party. Only local_fonts (your own files, embedded or linked), or fonts = embed or link,
        // keeps it all on your side.
        // Check your CSP: style-src, font-src and, for embedded fonts, font-src data:.
        // Class names only (they survive `php artisan config:cache`). Read only when fonts is sources.
        'font_sources' => [\Quoin\Html\GoogleFonts::class],
        // Settings for the GoogleFonts source. Checked only when GoogleFonts is in font_sources.
        'google_fonts' => [
            'host' => 'https://fonts.googleapis.com', // or https://fonts.bunny.net
            'display' => 'swap', // auto|block|swap|fallback|optional
            'families' => null, // null = every family; or a list of names (allowlist)
        ],
        // Settings for the LocalFonts source (families registered in quoin.fonts). Checked only when LocalFonts is in font_sources.
        'local_fonts' => [
            'mode' => 'embed', // embed | link (link uses font_url)
            'families' => null, // null = every registered family; or a list of names
        ],
    ],
    // <x-doc::markup>: HTML or plain text in, document nodes out.
    'markup' => [
        // Invokable class implementing Quoin\Laravel\Markup\ImageResolver: turns an <img src> into bytes, or null when missing.
        'images' => null,
        // Not the named styles above: 'theme' (HTML gives structure; the theme styles it) or 'original' (inline style="" applied on top).
        'styles' => 'theme',
        // 'drop' or 'keep' paragraphs that hold only &nbsp; or <br>.
        'blank_paragraphs' => 'drop',
        // true turns <pre><code class="language-x"> into a highlighted code block; false keeps a plain pre.
        'highlight' => true,
        // false keeps converted h1–h4 headings out of tables of contents (they keep their look and bookmarks).
        'toc' => true,
    ],
    // Code blocks (<x-doc::pre language>, markup): highlighting needs phiki/phiki.
    'code' => [
        'theme' => null, // null = quoin-light
        'variant' => null, // null, 'strip' or 'caption'
        'grammars' => [], // name => path to a TextMate grammar JSON
        'themes' => [], // name => path to a TextMate theme JSON
        'aliases' => [], // alias => language
        'injections' => [], // list of ['path' => …, 'into' => ['source.x', …]]
    ],
    'preview' => [
        'enabled' => env('QUOIN_PREVIEW', false),
        'path' => '_quoin',
    ],
];
