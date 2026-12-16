<?php

declare(strict_types=1);

namespace Quoin\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Quoin\Laravel\Facades\Quoin;
use Quoin\Laravel\Tests\TestCase;

final class FontsTest extends TestCase
{
    private const string INTER = __DIR__ . '/../../../core/resources/fonts/Inter';

    /**
     * @param array<string, mixed> $fonts
     * @param list<string> $fallback
     */
    private function configure(array $fonts, array $fallback = []): void
    {
        config(['quoin.fonts' => $fonts, 'quoin.fallback_fonts' => $fallback]);
    }

    public function testCommandListsInterAndConfiguredFamilies(): void
    {
        $this->configure(['Brand' => [400 => ['normal' => self::INTER . '/Inter-Regular.ttf', 'italic' => self::INTER . '/Inter-Italic.ttf'], 700 => ['normal' => self::INTER . '/Inter-Bold.ttf']]]);

        $code = Artisan::call('quoin:fonts');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertSame(4, substr_count($out, 'Inter '), $out);
        $this->assertSame(3, substr_count($out, 'Brand'), $out);
        $this->assertStringNotContainsString('missing', $out);
        $this->assertStringNotContainsString('invalid', $out);
        $this->assertStringContainsString('ok', $out);
    }

    public function testMissingPathFailsWithExitOne(): void
    {
        $this->configure(['Brand' => [400 => ['normal' => '/nope/Brand.ttf']]]);

        $code = Artisan::call('quoin:fonts');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('missing', Artisan::output());
    }

    public function testInvalidFontFileFailsWithExitOne(): void
    {
        $bad = tempnam(sys_get_temp_dir(), 'pcfont');
        $this->assertIsString($bad);
        file_put_contents($bad, 'not a font');
        $this->configure(['Brand' => [400 => ['normal' => $bad]]]);

        $code = Artisan::call('quoin:fonts');
        unlink($bad);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('invalid', Artisan::output());
    }

    public function testRelativePathsResolveAgainstBasePath(): void
    {
        $name = 'pc-relative-' . getmypid() . '.ttf'; // per process, so parallel workers don't collide
        copy(self::INTER . '/Inter-Regular.ttf', base_path($name));
        $this->configure(['Brand' => [400 => ['normal' => $name]]]);

        try {
            $this->assertSame(0, Artisan::call('quoin:fonts'), Artisan::output());
        } finally {
            unlink(base_path($name));
        }
    }

    public function testOptionsRegisterConfiguredFonts(): void
    {
        $this->configure(['Brand' => [400 => ['normal' => self::INTER . '/Inter-Regular.ttf']]]);

        $options = app(\Quoin\Laravel\QuoinManager::class)->pdfOptions();

        $this->assertTrue(\Quoin\Text\FontRegistry::fromSet($options->fonts(), $options->backend())->has('Brand'));
    }

    public function testOptionsForwardFallbackFonts(): void
    {
        $this->configure([], ['Brand']);

        $this->assertSame(['Brand'], app(\Quoin\Laravel\QuoinManager::class)->pdfOptions()->fonts()->fallbacks);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function badFonts(): iterable
    {
        $p = '/p.ttf';
        yield 'non-numeric weight' => [['Brand' => ['bold' => ['normal' => $p]]], 'quoin.fonts.Brand.bold: weight'];
        yield 'weight out of range' => [['Brand' => [0 => ['normal' => $p]]], 'quoin.fonts.Brand.0: weight'];
        yield 'bad style key' => [['Brand' => [700 => ['bold' => $p]]], 'quoin.fonts.Brand.700.bold: style must be "normal" or "italic"'];
        yield 'flat path' => [['Brand' => [400 => $p]], 'quoin.fonts.Brand.400: expected'];
        yield 'non-string path' => [['Brand' => [400 => ['normal' => 12]]], 'quoin.fonts.Brand.400.normal: path'];
        yield 'empty path' => [['Brand' => [400 => ['normal' => '']]], 'quoin.fonts.Brand.400.normal: path'];
        yield 'family not array' => [['Brand' => $p], 'quoin.fonts.Brand: expected'];
    }

    /** @param array<mixed> $fonts */
    #[\PHPUnit\Framework\Attributes\DataProvider('badFonts')]
    public function testMalformedFontConfigThrows(array $fonts, string $message): void
    {
        $this->configure($fonts);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid font config ' . $message);

        app(\Quoin\Laravel\QuoinManager::class)->pdfOptions();
    }

    public function testBadFallbackEntryThrows(): void
    {
        config(['quoin.fallback_fonts' => ['Brand', '']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('quoin.fallback_fonts.1');

        app(\Quoin\Laravel\QuoinManager::class)->pdfOptions();
    }

    public function testCommandWarnsAboutUnregisteredFallback(): void
    {
        $this->configure([], ['Ghost']);

        Artisan::call('quoin:fonts');

        $out = Artisan::output();
        $this->assertStringContainsString('Ghost', $out);
        $this->assertStringContainsString('not registered', $out);
    }

    public function testWordNamesApplyToBundledAndRegisteredFamilies(): void
    {
        $this->configure(['Brand' => [400 => ['normal' => __DIR__ . '/../../../core/resources/fonts/Inter/Inter-Regular.ttf']]]);
        config(['quoin.font_word_names' => ['brand' => 'Arial', 'Cousine' => 'Consolas']]);

        $fonts = app(\Quoin\Laravel\QuoinManager::class)->pdfOptions()->fonts();

        $this->assertSame('Arial', $fonts->wordName('Brand'));
        $this->assertSame('Consolas', $fonts->wordName('Cousine'));
        $this->assertSame('Inter', $fonts->wordName('Inter'));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badWordNames(): iterable
    {
        yield 'unknown family' => [['Nope' => 'Arial'], 'quoin.font_word_names.Nope'];
        yield 'non-string name' => [['Inter' => 12], 'quoin.font_word_names.Inter'];
        yield 'empty name' => [['Inter' => ''], 'quoin.font_word_names.Inter'];
        yield 'not a map' => ['Arial', 'quoin.font_word_names'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badWordNames')]
    public function testBadWordNamesThrow(mixed $names, string $message): void
    {
        config(['quoin.font_word_names' => $names]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid font config ' . $message);

        app(\Quoin\Laravel\QuoinManager::class)->pdfOptions();
    }
}
