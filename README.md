<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/One-Learning-Community/quoin/main/art/quoin-logo-dark.svg">
  <img alt="Quoin" src="https://raw.githubusercontent.com/One-Learning-Community/quoin/main/art/quoin-logo.svg" width="177">
</picture>

# quoin/laravel

With this package you write a document as a Blade view and return it from a route as a PDF. The layout is done in PHP, so you don't need Chrome, Node or any other binary on the server. The same view can also be exported as a Word file, as PowerPoint slides, or as HTML.

You build the view from `<x-doc::*>` tags, not from HTML and CSS. This isn't an HTML-to-PDF converter. The tags describe a page layout directly, which is why a long table can repeat its header on every page and never cut a row in half.

**Documentation:** [one-learning-community.github.io/quoin/laravel](https://one-learning-community.github.io/quoin/laravel/)

> **Status: 1.1.** The public API won't break before 2.0. Minor versions add features and patch versions fix bugs.

## Install

```
composer require quoin/laravel
```

You need PHP 8.4 or newer, with `ext-zlib`, `ext-mbstring` and `ext-dom`, and Laravel 12 or 13. There's nothing to register or configure. Laravel finds the service provider and the `Quoin` facade on its own, and the package comes with its own fonts.

## A view

A document is an ordinary Blade view. You can use loops, conditionals, slots and your own components just as you would in any other view. Here's a small invoice:

```blade
{{-- resources/views/pdf/invoice.blade.php --}}
<x-doc::document title="Invoice {{ $invoice->number }}">
  <x-doc::page size="letter" margin="0.75in">
    <x-doc::column gap="14pt">
      <x-doc::h1>Invoice {{ $invoice->number }}</x-doc::h1>
      <x-doc::text color="slate-500">Due {{ $invoice->due }}</x-doc::text>

      <x-doc::table columns="1fr 0.8in 1in">
        <x-doc::thead>
          <x-doc::tr background="slate-100">
            <x-doc::th>Item</x-doc::th>
            <x-doc::th align="right">Qty</x-doc::th>
            <x-doc::th align="right">Amount</x-doc::th>
          </x-doc::tr>
        </x-doc::thead>
        @foreach ($invoice->lines as $line)
          <x-doc::tr border-width="0 0 0.5pt 0" border-color="slate-200">
            <x-doc::td>{{ $line->description }}</x-doc::td>
            <x-doc::td align="right">{{ $line->quantity }}</x-doc::td>
            <x-doc::td align="right">{{ $line->amount }}</x-doc::td>
          </x-doc::tr>
        @endforeach
      </x-doc::table>

      <x-doc::totals width="2.5in">
        <x-doc::kv label="Total" total>{{ $invoice->total }}</x-doc::kv>
      </x-doc::totals>
    </x-doc::column>

    <x-slot:footer>
      <x-doc::page-number format="Page {page} of {total}"
                          size="8pt" align="right" />
    </x-slot:footer>
  </x-doc::page>
</x-doc::document>
```

<p align="center">
  <a href="https://one-learning-community.github.io/quoin/examples/quick-start-invoice.pdf"><img src="https://one-learning-community.github.io/quoin/examples/quick-start-invoice.png" alt="The invoice PDF this view makes: a heading, a due date, a four-row table, a total and a page number" width="380"></a>
</p>

This invoice has four lines. If it had four hundred, you wouldn't change the view. The table would carry on to the next page and repeat its header row there, no row would be cut in half at a page break, and the footer would show the right page numbers.

## A route

```php
use Quoin\Laravel\Facades\Quoin;

Route::get('/invoices/{invoice}/pdf', function (Invoice $invoice) {
    return Quoin::view('pdf.invoice', ['invoice' => $invoice])
        ->pdf()
        ->download("invoice-{$invoice->number}.pdf");
});
```

`Quoin::view()` takes a view name and its data, like `view()` does. `pdf()` then gives you the PDF, and the last call says what to do with it. `download()` is one option. These are the others:

| Call | What it does |
|---|---|
| `->download($name)` | Returns a response that downloads the file. |
| `->inline($name)` | Returns a response that opens the PDF in the browser tab. |
| `->streamDownload($name)` | Returns a streamed download. Use this one from Livewire and Filament. |
| `->save($path)` | Writes the file to a path on the server. |
| `->store($path, 's3')` | Writes the file to one of your filesystem disks. |
| `->toString()` | Returns the PDF as a string. |

## Word, PowerPoint, and HTML

If people need to edit the document, you can give them a Word file made from the same view. Install the Word package:

```
composer require quoin/docx
```

Then call `docx()` where you called `pdf()`:

```php
return Quoin::view('pdf.invoice', ['invoice' => $invoice])
    ->docx()
    ->download('invoice.docx');
```

The headings, lists, tables and page numbers in the Word file are real Word features, so it behaves like a document someone typed. Word lays out the pages itself, so a page break can land a line or two away from where it is in the PDF.

For PowerPoint, run `composer require quoin/pptx` and call `pptx()`. Each page becomes a slide.

There's also `html()`, which gives you the document as a full web page or as a fragment to put inside one of your own pages.

## Mail

You can attach a document to a mailable or a notification without saving it to disk first. Return it from the mailable's `attachments()` method:

```php
public function attachments(): array
{
    return [
        Quoin::view('pdf.invoice', ['invoice' => $this->invoice])
            ->pdf()
            ->attachment('invoice.pdf'),
    ];
}
```

The PDF is generated once, when Laravel builds the mail.

## Preview while you write

While you're working on a view, it helps to see the PDF in the browser and refresh it after each change. Preview routes do that. Register the view with some sample data in a service provider:

```php
Quoin::preview('pdf.invoice', fn () => [
    'invoice' => Invoice::factory()->make(),
]);
```

Then set `QUOIN_PREVIEW=true` in your `.env` file and open `/_quoin` in the browser. The routes only work in the `local` environment.

## The rest is in the docs

This README is the quick start. Everything else is on the docs site:

| If you want to | Read |
|---|---|
| Lay out rows and columns, long tables, headers and footers | [Layout](https://one-learning-community.github.io/quoin/guide/layout.html), [Tables](https://one-learning-community.github.io/quoin/guide/tables.html), [Pages](https://one-learning-community.github.io/quoin/guide/pages.html) |
| Look up a tag or an attribute | [Blade tags](https://one-learning-community.github.io/quoin/reference/blade-tags.html), [Style attributes](https://one-learning-community.github.io/quoin/reference/style-attributes.html) |
| Use the ready-made cards, callouts, fields and badges | [Decorators](https://one-learning-community.github.io/quoin/guide/decorators.html) |
| Turn HTML from a rich text editor into document content | [Rich text](https://one-learning-community.github.io/quoin/guide/rich-text.html) |
| Use your own fonts | [Fonts](https://one-learning-community.github.io/quoin/guide/fonts.html) |
| Change the config: paper size, theme, fonts, PDF/A | [Configuration](https://one-learning-community.github.io/quoin/laravel/configuration.html) |
| Queue a render, store on S3, send mail, download from Livewire or Filament | [Recipes](https://one-learning-community.github.io/quoin/laravel/recipes.html) |
| Write your own components, set a theme per document, add macros, handle errors | [Going further](https://one-learning-community.github.io/quoin/laravel/going-further.html) |
| Keep a certificate, a slide, or a handout on one page | [Fitting content on one page](https://one-learning-community.github.io/quoin/guide/pages.html#fitting-content-on-one-page) |
| Export to Word, PowerPoint, or HTML | [Word export](https://one-learning-community.github.io/quoin/guide/word-export.html), [PowerPoint export](https://one-learning-community.github.io/quoin/guide/powerpoint-export.html), [HTML export](https://one-learning-community.github.io/quoin/guide/html-export.html) |
| See complete documents with their source | [Examples](https://one-learning-community.github.io/quoin/examples.html) |

## Credits

The Blade tags compile to [`quoin/core`](../core). Every PDF is written by [`dskripchenko/php-pdf`](https://github.com/dskripchenko/php-pdf), by Denis Skripchenko, and Word output uses his [`dskripchenko/php-docx`](https://github.com/dskripchenko/php-docx). Thank you to both projects.
